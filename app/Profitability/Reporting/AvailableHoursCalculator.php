<?php

declare(strict_types=1);

namespace App\Profitability\Reporting;

use Carbon\CarbonImmutable;

/**
 * Available working time of one person over a local date range (D-13, A9, D-08).
 *
 * Every Monday to Friday of the range contributes one fifth of the weekly seconds of the working week in
 * force that day: the row with the greatest effective_from on or before the day. Days before the first
 * row contribute nothing; weekends and absent dates never count. The share is summed exactly and rounded
 * once. workingDays() counts the same days, leaving out those of a working week of 0 h.
 *
 * Holidays of the person's calendar and their marked days off arrive as absent dates from AbsenceResolver
 * and are skipped like weekends (D-07, D-08). Time logged on absence projects is no longer deducted.
 *
 * Pure: no database, no clock.
 */
final class AvailableHoursCalculator
{
    /**
     * @param  list<array{effective_from: CarbonImmutable, weekly_seconds: int}>  $workWeeks  any order
     * @param  CarbonImmutable  $from  first local date (inclusive)
     * @param  CarbonImmutable  $to  last local date (inclusive)
     * @param  array<string, true>  $absentDates  Y-m-d dates the person is absent (AbsenceResolver::absentDates)
     * @return int|null null when no working week is in force on or before $to
     */
    public static function availableSeconds(array $workWeeks, CarbonImmutable $from, CarbonImmutable $to, array $absentDates = []): ?int
    {
        $days = self::weeklySecondsPerDay($workWeeks, $from, $to, $absentDates);
        if ($days === null) {
            return null;
        }

        $total = 0.0;
        foreach ($days as $weeklySeconds) {
            $total += $weeklySeconds / 5;
        }

        return (int) round($total);
    }

    /**
     * The days of the range the person works: Monday to Friday, not absent, with a working week above 0 h
     * in force (D-01).
     *
     * @param  list<array{effective_from: CarbonImmutable, weekly_seconds: int}>  $workWeeks  any order
     * @param  CarbonImmutable  $from  first local date (inclusive)
     * @param  CarbonImmutable  $to  last local date (inclusive)
     * @param  array<string, true>  $absentDates  Y-m-d dates the person is absent (AbsenceResolver::absentDates)
     * @return int|null null when no working week is in force on or before $to
     */
    public static function workingDays(array $workWeeks, CarbonImmutable $from, CarbonImmutable $to, array $absentDates = []): ?int
    {
        $days = self::weeklySecondsPerDay($workWeeks, $from, $to, $absentDates);

        return $days === null ? null : count(array_filter($days, fn (int $weeklySeconds): bool => $weeklySeconds > 0));
    }

    /**
     * The one walk over the range: for every Monday to Friday that is not absent and has a working week in
     * force, the weekly seconds of that week.
     *
     * @param  list<array{effective_from: CarbonImmutable, weekly_seconds: int}>  $workWeeks  any order
     * @param  array<string, true>  $absentDates
     * @return list<int>|null null when no working week is in force on or before $to
     */
    private static function weeklySecondsPerDay(array $workWeeks, CarbonImmutable $from, CarbonImmutable $to, array $absentDates): ?array
    {
        $toDate = $to->format('Y-m-d');

        /** @var list<array{date: string, weekly_seconds: int}> $rows */
        $rows = [];
        foreach ($workWeeks as $workWeek) {
            $date = $workWeek['effective_from']->format('Y-m-d');
            if ($date <= $toDate) {
                $rows[] = ['date' => $date, 'weekly_seconds' => $workWeek['weekly_seconds']];
            }
        }
        if ($rows === []) {
            return null;
        }
        usort($rows, fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        $days = [];
        $index = -1;
        $count = count($rows);
        // Walk the dates as plain calendar days (no timezone arithmetic, DST cannot shift a day)
        for ($day = CarbonImmutable::createFromFormat('!Y-m-d', $from->format('Y-m-d'), 'UTC'); $day !== null && $day->format('Y-m-d') <= $toDate; $day = $day->addDay()) {
            $date = $day->format('Y-m-d');
            while ($index + 1 < $count && $rows[$index + 1]['date'] <= $date) {
                $index++;
            }
            if ($index < 0 || $day->isWeekend() || isset($absentDates[$date])) {
                continue;
            }
            $days[] = $rows[$index]['weekly_seconds'];
        }

        return $days;
    }
}
