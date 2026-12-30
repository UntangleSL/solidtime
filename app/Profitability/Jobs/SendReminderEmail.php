<?php

declare(strict_types=1);

namespace App\Profitability\Jobs;

use App\Microsoft365\Graph\OutlookMeetingSyncService;
use App\Models\Member;
use App\Models\Organization;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Mail\ReminderMail;
use App\Profitability\Models\ReminderPreference;
use App\Profitability\Reminders\PersonalReminders;
use App\Profitability\Reminders\Reminder;
use App\Profitability\Reminders\ReminderDates;
use App\Profitability\Reminders\ReminderService;
use App\Profitability\Reporting\ConsumptionQuery;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * One reminder email of one person on one day (R-05, R-08), queued by profitability:send-reminders. The
 * row in reminder_emails is written first, also when there is nothing to send, so no other run handles the
 * same person again; it is taken back when sending fails, so the retry can send it.
 *
 * Before the Monday summary the last week is read from Outlook, because the meetings of someone who did not
 * open the calendar are not in the cache yet. A failed read never stops the email.
 */
final class SendReminderEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 300;

    public int $timeout = 120;

    public function __construct(
        public readonly string $memberId,
        public readonly string $kind,
        public readonly string $day,
    ) {}

    public function handle(
        ReminderService $reminders,
        PersonalReminders $personal,
        ClosingSettings $closing,
        ConsumptionQuery $consumption,
        OutlookMeetingSyncService $outlook,
    ): void {
        $member = Member::query()->with(['user', 'organization'])->find($this->memberId);
        // A late retry would talk about another day
        if ($member === null || $member->user->is_placeholder || $closing->today() !== $this->day) {
            return;
        }
        $preference = ReminderPreference::of($member->user_id);
        if (! ($this->kind === ReminderMail::WEEKLY ? $preference->weekly_email : $preference->closing_email)) {
            return;
        }
        if ($this->claim() === 0) {
            return;
        }

        try {
            $items = $this->kind === ReminderMail::WEEKLY
                ? $this->weekly($member, $reminders, $consumption, $outlook)
                : $this->closing($member, $personal, $closing);
            if ($items !== []) {
                Mail::to($member->user->email)->send(new ReminderMail($this->kind, $items));
            }
        } catch (Throwable $exception) {
            DB::table('reminder_emails')
                ->where('member_id', '=', $this->memberId)
                ->where('kind', '=', $this->kind)
                ->where('day', '=', $this->day)
                ->delete();

            throw $exception;
        }
    }

    private function claim(): int
    {
        return DB::table('reminder_emails')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'member_id' => $this->memberId,
            'kind' => $this->kind,
            'day' => $this->day,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return list<Reminder>
     */
    private function weekly(Member $member, ReminderService $reminders, ConsumptionQuery $consumption, OutlookMeetingSyncService $outlook): array
    {
        [$monday] = ReminderDates::lastWeek($this->day);
        $start = CarbonImmutable::parse($monday->format('Y-m-d'), $consumption->timezone());
        try {
            $outlook->sync($member->user, $start->utc(), $start->addWeek()->utc());
        } catch (Throwable $exception) {
            // The class only: a message could hold a meeting or an address
            Log::warning('Outlook read before the reminder email failed', ['exception' => $exception::class]);
        }

        return $reminders->for($member->organization, $member);
    }

    /**
     * @return list<Reminder>
     */
    private function closing(Member $member, PersonalReminders $personal, ClosingSettings $closing): array
    {
        /** @var Organization $organization */
        $organization = $member->organization;
        $month = ReminderDates::monthClosingSoon($closing->calendarFor($organization->getKey()), $this->day);
        $item = $month === null ? null : $personal->closingMonth($organization, $member, $month);

        return $item === null ? [] : [$item];
    }
}
