<?php

declare(strict_types=1);

namespace App\Profitability\Reporting;

use App\Models\Organization;
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Models\MemberWorkWeek;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The one availability pipeline of the profitability module (D-07, D-08, D-12): every figure of available
 * hours (People view chargeability, Occupancy, the allocation check, the dashboard, "My assignments" and
 * the month closing) comes from here, so the tabs can never disagree.
 *
 *   gross     = AvailableHoursCalculator over the range (dated working week, Monday to Friday)
 *   available = the same with the absent dates of AbsenceResolver skipped (holidays of the person's
 *               calendar plus days off, corrected by the Admin overrides)
 *
 * A member without a working week in force has null for both (D-12), and so has one without minimum hours
 * for the whole range (O-02): noMinimumMonths() tells the two apart. Time logged on absence projects is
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
     * Available seconds per member and calendar month (Occupancy, the allocation check). One work-week
     * query and one loader call over the whole window, then the resolver and calculator per month.
     *
     * @param  list<string>  $memberIds
     * @param  list<string>  $months  any date inside each month (Y-m-d), usually the first
     * @param  array<string, list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>>|null  $workWeeks  workWeeks() of these members when the caller has read them
     * @return array<string, array<string, int|null>> member id => month (Y-m-01) => available seconds, null without a working week that month (D-12) or without minimum hours all month (O-02)
     */
    public function monthsFor(Organization $organization, array $memberIds, array $months, ?array $workWeeks = null): array
    {
        $starts = $this->monthStarts($months);

        $result = [];
        foreach ($memberIds as $memberId) {
            $result[$memberId] = [];
        }
        if ($memberIds === [] || $starts === []) {
            return $result;
        }

        $windowFrom = $starts[array_key_first($starts)];
        $windowTo = $starts[array_key_last($starts)]->endOfMonth()->startOfDay();
        $workWeeks ??= $this->workWeeks($organization, $memberIds);
        $absence = $this->loader->forMembers($organization->getKey(), $memberIds, $windowFrom, $windowTo);

        foreach ($memberIds as $memberId) {
            $weeks = $workWeeks[$memberId] ?? [];
            $inputs = $absence[$memberId] ?? ['holidays' => [], 'days_off' => [], 'works' => [], 'extra' => []];
            foreach ($starts as $key => $from) {
                $to = $from->endOfMonth()->startOfDay();
                $absent = AbsenceResolver::absentDates($inputs['holidays'], $inputs['days_off'], $inputs['works'], $inputs['extra'], $key, $to->format('Y-m-d'));
                $result[$memberId][$key] = AvailableHoursCalculator::availableSeconds($weeks, $from, $to, $absent);
            }
        }

        return $result;
    }

    /**
     * Whether each member has no minimum hours on at least one day of each month (O-02, O-03): such a
     * month has no planning ceiling. False without any working week (O-05).
     *
     * @param  list<string>  $memberIds
     * @param  list<string>  $months  any date inside each month (Y-m-d), usually the first
     * @param  array<string, list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>>|null  $workWeeks  workWeeks() of these members when the caller has read them
     * @return array<string, array<string, bool>> member id => month (Y-m-01), oldest first; every requested member is present
     */
    public function noMinimumMonths(Organization $organization, array $memberIds, array $months, ?array $workWeeks = null): array
    {
        $starts = $this->monthStarts($months);
        if ($memberIds !== [] && $starts !== []) {
            $workWeeks ??= $this->workWeeks($organization, $memberIds);
        }

        $result = [];
        foreach ($memberIds as $memberId) {
            $result[$memberId] = [];
            foreach ($starts as $key => $from) {
                $result[$memberId][$key] = AvailableHoursCalculator::hasNoMinimum($workWeeks[$memberId] ?? [], $from, $from->endOfMonth()->startOfDay());
            }
        }

        return $result;
    }

    /**
     * The working time of today's month per member, whole and so far (D-01, O-06). Elapsed runs from the
     * 1st to yesterday, today never counts; working_days_left are the working days after today. All of it
     * counts the person's own working days: no weekends, holidays or days off, and no days of a working
     * week of 0 h. One work-week query and one absence load for all members.
     *
     * Without a working week in the month, or without minimum hours all of it (O-02), the two seconds are
     * null and the counts 0 (D-12). no_minimum is the month's flag of noMinimumMonths().
     *
     * @param  list<string>  $memberIds
     * @param  CarbonImmutable  $today  the local date
     * @return array<string, array{available_seconds: int|null, elapsed_seconds: int|null, working_days: int, elapsed_working_days: int, working_days_left: int, no_minimum: bool}> every requested member is present
     */
    public function monthProgress(Organization $organization, array $memberIds, CarbonImmutable $today): array
    {
        if ($memberIds === []) {
            return [];
        }

        $day = $this->date($today->format('Y-m-d'));
        $from = $day->startOfMonth();
        $to = $day->endOfMonth()->startOfDay();
        $workWeeks = $this->workWeeks($organization, $memberIds);
        $absence = $this->loader->forMembers($organization->getKey(), $memberIds, $from, $to);

        $result = [];
        foreach ($memberIds as $memberId) {
            $weeks = $workWeeks[$memberId] ?? [];
            $inputs = $absence[$memberId] ?? ['holidays' => [], 'days_off' => [], 'works' => [], 'extra' => []];
            $absent = AbsenceResolver::absentDates($inputs['holidays'], $inputs['days_off'], $inputs['works'], $inputs['extra'], $from->format('Y-m-d'), $to->format('Y-m-d'));
            $available = AvailableHoursCalculator::availableSeconds($weeks, $from, $to, $absent);
            $progress = [
                'available_seconds' => $available,
                'elapsed_seconds' => null,
                'working_days' => 0,
                'elapsed_working_days' => 0,
                'working_days_left' => 0,
                'no_minimum' => AvailableHoursCalculator::hasNoMinimum($weeks, $from, $to),
            ];
            if ($available !== null) {
                $progress['elapsed_seconds'] = 0;
                $progress['working_days'] = AvailableHoursCalculator::workingDays($weeks, $from, $to, $absent) ?? 0;
                // On the 1st nothing has elapsed; on the last day nothing is left
                if ($day->greaterThan($from)) {
                    $yesterday = $day->subDay();
                    // Null while no working week was in force yet, or only no minimum: nothing elapsed
                    $progress['elapsed_seconds'] = AvailableHoursCalculator::availableSeconds($weeks, $from, $yesterday, $absent) ?? 0;
                    $progress['elapsed_working_days'] = AvailableHoursCalculator::workingDays($weeks, $from, $yesterday, $absent) ?? 0;
                }
                if ($day->lessThan($to)) {
                    $progress['working_days_left'] = AvailableHoursCalculator::workingDays($weeks, $day->addDay(), $to, $absent) ?? 0;
                }
            }
            $result[$memberId] = $progress;
        }

        return $result;
    }

    /**
     * The weekdays of an inclusive range a member is absent because of a marked day off or an Admin "extra
     * day off" override, less the days a "works" override makes working. Holidays are not counted
     * (D-14, Assumption A8: "Days off this month").
     */
    public function daysOffCount(Organization $organization, string $memberId, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $inputs = $this->loader->forMembers($organization->getKey(), [$memberId], $from, $to)[$memberId]
            ?? ['holidays' => [], 'days_off' => [], 'works' => [], 'extra' => []];

        return count(AbsenceResolver::absentDates([], $inputs['days_off'], $inputs['works'], $inputs['extra'], $from->format('Y-m-d'), $to->format('Y-m-d')));
    }

    /**
     * A Y-m-d string as midnight UTC; the month keys are plain calendar dates.
     */
    private function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), 'UTC')
            ?: throw new InvalidArgumentException('Invalid month: '.$value);
    }

    /**
     * The first day of each month, once and oldest first.
     *
     * @param  list<string>  $months  any date inside each month (Y-m-d)
     * @return array<string, CarbonImmutable> keyed by month (Y-m-01)
     */
    private function monthStarts(array $months): array
    {
        $starts = [];
        foreach ($months as $month) {
            $start = $this->date($month)->startOfMonth();
            $starts[$start->format('Y-m-d')] = $start;
        }
        ksort($starts);

        return $starts;
    }

    /**
     * The dated working weeks of the members, oldest first, in one query. Public so a caller that needs both
     * monthsFor() and noMinimumMonths() reads them once.
     *
     * @param  list<string>  $memberIds
     * @return array<string, list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>>
     */
    public function workWeeks(Organization $organization, array $memberIds): array
    {
        /** @var array<string, list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>> $workWeeks */
        $workWeeks = [];
        MemberWorkWeek::query()
            ->where('organization_id', '=', $organization->getKey())
            ->whereIn('member_id', $memberIds)
            ->orderBy('effective_from')
            ->get(['member_id', 'effective_from', 'weekly_seconds', 'no_minimum'])
            ->each(function (MemberWorkWeek $week) use (&$workWeeks): void {
                $workWeeks[$week->member_id][] = [
                    'effective_from' => $week->effective_from,
                    'weekly_seconds' => $week->weekly_seconds,
                    'no_minimum' => $week->no_minimum,
                ];
            });

        return $workWeeks;
    }
}
