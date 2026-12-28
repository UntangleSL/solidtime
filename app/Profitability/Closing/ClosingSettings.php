<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Models\Organization;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberMonthClosure;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reads the closing configuration and closures and answers month states, for the guard and for the
 * closing endpoints, and saves the configuration of Owner and Admin. It reads fresh on every call (no memo,
 * so nothing outlives a change or an Octane request). Callers pass ids they have already scoped to the
 * organization.
 *
 * An organization without a settings row has no locks at all (P-09).
 */
class ClosingSettings
{
    private const string LOCK_PREFIX = 'closing-settings:';

    public function calendarFor(string $organizationId): ClosingCalendar
    {
        $setting = ClosingSetting::query()->where('organization_id', '=', $organizationId)->first();
        if ($setting === null) {
            return new ClosingCalendar(null, []);
        }

        $lengths = ClosingLength::query()
            ->where('organization_id', '=', $organizationId)
            ->orderBy('from_month')
            ->get()
            ->map(static fn (ClosingLength $row): array => [
                'from_month' => $row->from_month->format('Y-m-d'),
                'close_days' => $row->close_days,
                'review_days' => $row->review_days,
            ])
            ->all();

        return new ClosingCalendar($setting->first_locked_month->format('Y-m-d'), array_values($lengths));
    }

    /**
     * Saves the two lengths and the first month that closes (P-07, O-07). The lengths apply from the oldest
     * month that is not final; the rows of earlier months are not touched, so a final month never reopens.
     * The first month is fixed once it is final; before that it is any month from that oldest one to 12
     * months after the current one. One transaction under a lock of the organization, so two saves can not
     * interleave: the second one reads what the first one wrote.
     *
     * @param  string  $firstMonth  YYYY-MM-01
     *
     * @throws ValidationException
     */
    public function save(Organization $organization, int $closeDays, int $reviewDays, string $firstMonth): void
    {
        DB::transaction(function () use ($organization, $closeDays, $reviewDays, $firstMonth): void {
            $organizationId = (string) $organization->getKey();
            DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::LOCK_PREFIX.$organizationId]);

            $calendar = $this->calendarFor($organizationId);
            $today = $this->today();
            $currentMonth = substr($today, 0, 7).'-01';
            if (! $calendar->acceptsFirstMonth($firstMonth, $currentMonth, $today)) {
                throw $this->refusedFirstMonth($calendar, $today);
            }

            $from = $calendar->oldestMonthNotFinal($currentMonth, $today);
            $next = $calendar->withSettings($firstMonth, $closeDays, $reviewDays, $currentMonth, $today);

            ClosingLength::query()
                ->where('organization_id', '=', $organizationId)
                ->where('from_month', '>=', $from)
                ->delete();
            (new ClosingLength(['from_month' => $from, ...$next->lengthsFor($from)]))
                ->forceFill(['organization_id' => $organizationId])
                ->save();

            $setting = ClosingSetting::query()->where('organization_id', '=', $organizationId)->first()
                ?? (new ClosingSetting)->forceFill(['organization_id' => $organizationId]);
            $setting->fill(['first_locked_month' => $firstMonth])->save();
        });
    }

    public function isClosedByPerson(string $memberId, string $month): bool
    {
        return MemberMonthClosure::query()
            ->where('member_id', '=', $memberId)
            ->where('month', '=', $month)
            ->exists();
    }

    /**
     * The state of one member's month today, or null when no lock applies to it.
     */
    public function stateFor(string $organizationId, string $memberId, string $month): ?MonthState
    {
        $calendar = $this->calendarFor($organizationId);
        if (! $calendar->appliesTo($month)) {
            return null;
        }
        $today = $this->today();
        // A closure only matters until the month closes by itself: after that it is not read
        $closedByPerson = $today <= $calendar->closesOn($month) && $this->isClosedByPerson($memberId, $month);

        return $calendar->state($month, $today, $closedByPerson);
    }

    /**
     * Today as a local calendar date (YYYY-MM-DD).
     */
    public function today(): string
    {
        return CarbonImmutable::now($this->timezone())->format('Y-m-d');
    }

    /**
     * The local month (YYYY-MM-01) a moment falls in; the month of a time entry is that of its start.
     */
    public function monthOf(CarbonInterface $moment): string
    {
        return $moment->toImmutable()->setTimezone($this->timezone())->format('Y-m-01');
    }

    private function refusedFirstMonth(ClosingCalendar $calendar, string $today): ValidationException
    {
        $fixed = $calendar->firstLockedMonth();
        $message = $fixed !== null && $calendar->isFirstMonthFixed($today)
            ? ClosingCopy::text('profitability.admin.closing.first_month_fixed', ['month' => ClosingCopy::month($fixed)])
            : ClosingCopy::text('profitability.admin.closing.errors.first_month');

        return ValidationException::withMessages(['first_month' => [$message]]);
    }

    private function timezone(): string
    {
        $timezone = config('profitability.timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'Europe/Madrid';
    }
}
