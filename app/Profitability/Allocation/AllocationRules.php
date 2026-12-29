<?php

declare(strict_types=1);

namespace App\Profitability\Allocation;

use App\Profitability\Periods\PeriodCalendar;

/**
 * Whether one allocation cell (a person's planned hours on a project for a month) may take a new value
 * (D-04, D-12).
 *
 * - Keeping or lowering a cell is always allowed, even when the person's month is already over-allocated:
 *   existing assignments are kept when availability drops (D-04).
 * - A new or raised value must fit: the person's allocations on other projects plus the new value may not
 *   exceed their available hours for the month, compared in exact seconds.
 * - A person without a working week in force has null availability, which counts as 0 here, so raises are
 *   blocked (D-12).
 * - A month with days without minimum hours has no ceiling: anything is allowed (O-02, O-03).
 * - The ceiling offered in the "Assign :free or less" message is the free time floored to the 30-minute
 *   input step, so the value it names can always be typed.
 *
 * The server is the authority: the browser mirrors this rule in assignmentsMath (09-11) only to warn early.
 *
 * Pure: no database, no clock.
 */
final class AllocationRules
{
    /**
     * @param  int  $existingSeconds  the cell's current value on this project (0 when there is none)
     * @param  int  $newSeconds  the submitted value
     * @param  int|null  $availableSeconds  the person's available seconds for the month, null without a working week
     * @param  int  $elsewhereSeconds  the person's allocations for the month on every other project
     * @param  bool  $unlimited  the person has no minimum hours on some day of the month
     * @return array{allowed: bool, ceiling_seconds: int}
     */
    public static function decide(int $existingSeconds, int $newSeconds, ?int $availableSeconds, int $elsewhereSeconds, bool $unlimited = false): array
    {
        $allowed = $unlimited
            || $newSeconds <= $existingSeconds
            || $elsewhereSeconds + $newSeconds <= ($availableSeconds ?? 0);

        return [
            'allowed' => $allowed,
            'ceiling_seconds' => self::ceiling($availableSeconds, $elsewhereSeconds),
        ];
    }

    /**
     * The free time of the month, never negative, floored to PeriodCalendar::HOUR_STEP_SECONDS.
     */
    public static function ceiling(?int $availableSeconds, int $elsewhereSeconds): int
    {
        $free = max(0, ($availableSeconds ?? 0) - $elsewhereSeconds);

        return intdiv($free, PeriodCalendar::HOUR_STEP_SECONDS) * PeriodCalendar::HOUR_STEP_SECONDS;
    }
}
