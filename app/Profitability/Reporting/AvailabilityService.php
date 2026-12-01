<?php

declare(strict_types=1);

namespace App\Profitability\Reporting;

use App\Models\Organization;
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Models\MemberWorkWeek;
use Carbon\CarbonImmutable;

/**
 * The one availability pipeline of the profitability module (D-07, D-08, D-12): every figure of available
 * hours (People view chargeability, Occupancy, the allocation check, the dashboard) comes from here, so
 * the tabs can never disagree.
 *
 *   gross     = AvailableHoursCalculator over the range (dated working week, Monday to Friday)
 *   available = the same with the absent dates of AbsenceResolver skipped (holidays of the person's
 *               calendar plus days off, corrected by the Admin overrides)
 *
 * A member without a working week in force has null for both (D-12). Time logged on absence projects is
 * never read here: the calendar is the single source of absence (D-08).
 *
 * Set-based: one member_work_weeks query and one AbsenceLoader call (three queries) for all the members,
 * never one query per member or per month. Hours only, no cost is read. The caller gates access.
 */
class AvailabilityService
{
    public function __construct(private readonly AbsenceLoader $loader) {}

    /**
     * Gross and available seconds per member over an inclusive local date range.
     *
     * @param  list<string>  $memberIds
     * @return array<string, array{gross_seconds: int|null, available_seconds: int|null}> every requested member is present
     */
    public function rangeFor(Organization $organization, array $memberIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($memberIds === []) {
            return [];
        }

        $workWeeks = $this->workWeeks($organization, $memberIds);
        $absence = $this->loader->forMembers($organization->getKey(), $memberIds, $from, $to);
        $fromDate = $from->format('Y-m-d');
        $toDate = $to->format('Y-m-d');

        $result = [];
        foreach ($memberIds as $memberId) {
            $weeks = $workWeeks[$memberId] ?? [];
            $gross = AvailableHoursCalculator::availableSeconds($weeks, $from, $to);
            $available = null;
            if ($gross !== null) {
                $inputs = $absence[$memberId] ?? ['holidays' => [], 'days_off' => [], 'works' => [], 'extra' => []];
                $absent = AbsenceResolver::absentDates($inputs['holidays'], $inputs['days_off'], $inputs['works'], $inputs['extra'], $fromDate, $toDate);
                $available = AvailableHoursCalculator::availableSeconds($weeks, $from, $to, $absent);
            }

            $result[$memberId] = ['gross_seconds' => $gross, 'available_seconds' => $available];
        }

        return $result;
    }

    /**
     * The dated working weeks of the members, oldest first, in one query.
     *
     * @param  list<string>  $memberIds
     * @return array<string, list<array{effective_from: CarbonImmutable, weekly_seconds: int}>>
     */
    private function workWeeks(Organization $organization, array $memberIds): array
    {
        /** @var array<string, list<array{effective_from: CarbonImmutable, weekly_seconds: int}>> $workWeeks */
        $workWeeks = [];
        MemberWorkWeek::query()
            ->where('organization_id', '=', $organization->getKey())
            ->whereIn('member_id', $memberIds)
            ->orderBy('effective_from')
            ->get(['member_id', 'effective_from', 'weekly_seconds'])
            ->each(function (MemberWorkWeek $week) use (&$workWeeks): void {
                $workWeeks[$week->member_id][] = [
                    'effective_from' => $week->effective_from,
                    'weekly_seconds' => $week->weekly_seconds,
                ];
            });

        return $workWeeks;
    }
}
