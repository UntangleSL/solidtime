<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberMonthClosure;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Reads the closing configuration and closures and answers month states, for the guard and for the
 * closing endpoints. It only reads, and reads fresh on every call (no memo, so nothing outlives a change
 * or an Octane request). Callers pass ids they have already scoped to the organization.
 *
 * An organization without a settings row has no locks at all (P-09).
 */
class ClosingSettings
{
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

    private function timezone(): string
    {
        $timezone = config('profitability.timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'Europe/Madrid';
    }
}
