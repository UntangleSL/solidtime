<?php

declare(strict_types=1);

namespace App\Profitability\Console;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Jobs\SendReminderEmail;
use App\Profitability\Mail\ReminderMail;
use App\Profitability\Models\ReminderPreference;
use App\Profitability\Models\ReminderSetting;
use App\Profitability\Reminders\ReminderDates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Queues the reminder emails of today (R-05): the summary on Mondays, and the closing notice two days before
 * a month closes for whoever gets no summary that day. Only organizations that turned the emails on (R-07),
 * and only people not handled yet today (R-08). Output holds counts only.
 */
class SendRemindersCommand extends Command
{
    /** Spreads the Outlook reads and the emails. */
    private const int STAGGER_SECONDS = 5;

    /**
     * @var string
     */
    protected $signature = 'profitability:send-reminders {--dry-run : Count the people without queuing anything}';

    /**
     * @var string
     */
    protected $description = 'Queue the reminder emails of today';

    public function handle(ClosingSettings $closing): int
    {
        $today = $closing->today();
        $weekly = ReminderDates::isMonday($today);
        $dryRun = (bool) $this->option('dry-run');
        $queued = 0;

        $organizations = Organization::query()
            ->whereIn('id', ReminderSetting::query()->select('organization_id')->whereNotNull('emails_enabled_at'))
            ->orderBy('id')
            ->get();
        foreach ($organizations as $organization) {
            $isClosing = ReminderDates::monthClosingSoon($closing->calendarFor($organization->getKey()), $today) !== null;
            if (! $weekly && ! $isClosing) {
                continue;
            }

            $members = Member::query()
                ->whereBelongsTo($organization, 'organization')
                ->where('role', '!=', Role::Placeholder->value)
                ->orderBy('id')
                ->get();
            $preferences = ReminderPreference::query()->whereIn('user_id', $members->pluck('user_id'))->get()->keyBy('user_id');
            $handled = array_fill_keys(DB::table('reminder_emails')
                ->where('day', '=', $today)
                ->whereIn('member_id', $members->modelKeys())
                ->pluck('member_id')
                ->all(), true);

            foreach ($members as $member) {
                $preference = $preferences->get($member->user_id) ?? new ReminderPreference;
                $kind = match (true) {
                    $weekly && $preference->weekly_email => ReminderMail::WEEKLY,
                    $isClosing && $preference->closing_email => ReminderMail::CLOSING,
                    default => null,
                };
                if ($kind === null || isset($handled[$member->getKey()])) {
                    continue;
                }
                if (! $dryRun) {
                    SendReminderEmail::dispatch($member->getKey(), $kind, $today)
                        ->delay(now()->addSeconds($queued * self::STAGGER_SECONDS));
                }
                $queued++;
            }
        }
        $this->line('queued: '.$queued.($dryRun ? ' (dry run)' : ''));

        return self::SUCCESS;
    }
}
