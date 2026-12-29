<?php

declare(strict_types=1);

namespace App\Profitability\Absence;

use App\Models\Organization;
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Reporting\AvailabilityService;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The months a person is over-allocated after their availability changed (D-04): a new day off or an
 * absence override never touches assignments; the write answers with the months, from the current month
 * on, where the hours assigned to the person across all projects now exceed their available hours. A month
 * with days without minimum hours has no ceiling and is never reported (O-02, O-03).
 *
 * Read-only: one grouped allocation sum and one AvailabilityService call for the months the range touches
 * (at most 13 for a range of up to 366 days). Hours only, never money.
 */
class OverAllocationNotice
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly AllocationTotalsQuery $totals,
    ) {}

    /**
     * @param  string  $from  first Y-m-d of the changed range
     * @param  string  $to  last Y-m-d of the changed range
     * @param  string  $currentMonth  any Y-m-d of the current local month; earlier months are history and are not reported
     * @return list<array{month: string, assigned_seconds: int, available_seconds: int}> ascending by month
     */
    public function forRange(Organization $organization, string $memberId, string $from, string $to, string $currentMonth): array
    {
        $first = $this->month($from);
        $current = $this->month($currentMonth);
        if ($first->lessThan($current)) {
            $first = $current;
        }
        $last = $this->month($to);
        if ($last->lessThan($first)) {
            return [];
        }

        $months = [];
        for ($month = $first; $month->lessThanOrEqualTo($last); $month = $month->addMonth()) {
            $months[] = $month->format('Y-m-d');
        }

        $assigned = $this->totals->assignedByMemberMonth($organization->getKey(), $months, [$memberId])[$memberId] ?? [];
        if ($assigned === []) {
            return [];
        }
        $workWeeks = $this->availability->workWeeks($organization, [$memberId]);
        $available = $this->availability->monthsFor($organization, [$memberId], $months, $workWeeks)[$memberId] ?? [];
        $noMinimum = $this->availability->noMinimumMonths($organization, [$memberId], $months, $workWeeks)[$memberId] ?? [];

        $result = [];
        foreach ($months as $month) {
            if ($noMinimum[$month] ?? false) {
                continue;
            }
            $assignedSeconds = $assigned[$month] ?? 0;
            // No working week in force that month means nothing is available (D-12)
            $availableSeconds = $available[$month] ?? 0;
            if ($assignedSeconds > 0 && $assignedSeconds > $availableSeconds) {
                $result[] = [
                    'month' => $month,
                    'assigned_seconds' => $assignedSeconds,
                    'available_seconds' => $availableSeconds,
                ];
            }
        }

        return $result;
    }

    /**
     * The first day of the month of a Y-m-d string, as midnight UTC (a plain calendar date).
     */
    private function month(string $value): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), 'UTC')
            ?? throw new InvalidArgumentException('Invalid date: '.$value);

        return $date->startOfMonth();
    }
}
