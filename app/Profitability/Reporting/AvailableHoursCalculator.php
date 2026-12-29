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
 * Days under a row without minimum hours contribute nothing, whatever weekly seconds the row carries. When
 * every weekday with a row in force is one of them the result is null, never 0 (O-02); a range that mixes
 * both kinds counts its ordinary days (O-03). Absent dates play no part in that decision.
 *
 * Holidays of the person's calendar and their marked days off arrive as absent dates from AbsenceResolver
 * and are skipped like weekends (D-07, D-08). Time logged on absence projects is no longer deducted.
 *
 * Pure: no database, no clock.
 */
final class AvailableHoursCalculator
{
    /**
     * @param  list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>  $workWeeks  any order
     * @param  CarbonImmutable  $from  first local date (inclusive)
     * @param  CarbonImmutable  $to  last local date (inclusive)
     * @param  array<string, true>  $absentDates  Y-m-d dates the person is absent (AbsenceResolver::absentDates)
     * @return int|null null when no working week is in force on or before $to, or there is only no minimum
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
     * @param  list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>  $workWeeks  any order
     * @param  CarbonImmutable  $from  first local date (inclusive)
     * @param  CarbonImmutable  $to  last local date (inclusive)
     * @param  array<string, true>  $absentDates  Y-m-d dates the person is absent (AbsenceResolver::absentDates)
     * @return int|null null when no working week is in force on or before $to, or there is only no minimum
     */
    public static function workingDays(array $workWeeks, CarbonImmutable $from, CarbonImmutable $to, array $absentDates = []): ?int
    {
        $days = self::weeklySecondsPerDay($workWeeks, $from, $to, $absentDates);

        return $days === null ? null : count(array_filter($days, fn (int $weeklySeconds): bool => $weeklySeconds > 0));
    }

    /**
     * Whether any calendar day of the range is under a row without minimum hours (O-03).
     *
     * @param  list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>  $workWeeks  any order
     * @param  CarbonImmutable  $from  first local date (inclusive)
     * @param  CarbonImmutable  $to  last local date (inclusive)
     */
    public static function hasNoMinimum(array $workWeeks, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        $fromDate = $from->format('Y-m-d');
        $rows = self::rowsUntil($workWeeks, $to->format('Y-m-d'));
        foreach ($rows as $index => $row) {
            // In force until the day before the next row
            $next = $rows[$index + 1]['date'] ?? null;
            if ($row['no_minimum'] && ($next === null || $next > $fromDate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rows that start on or before a date, oldest first.
     *
     * @param  list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>  $workWeeks  any order
     * @return list<array{date: string, weekly_seconds: int, no_minimum: bool}>
     */
    private static function rowsUntil(array $workWeeks, string $toDate): array
    {
        $rows = [];
        foreach ($workWeeks as $workWeek) {
            $date = $workWeek['effective_from']->format('Y-m-d');
            if ($date <= $toDate) {
                $rows[] = ['date' => $date, 'weekly_seconds' => $workWeek['weekly_seconds'], 'no_minimum' => $workWeek['no_minimum']];
            }
        }
        usort($rows, fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $rows;
    }

    /**
     * The one walk over the range: for every Monday to Friday that is not absent and has an ordinary
     * working week in force, the weekly seconds of that week.
     *
     * @param  list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>  $workWeeks  any order
     * @param  array<string, true>  $absentDates
     * @return list<int>|null null when no working week is in force on or before $to, or there is only no minimum
     */
    private static function weeklySecondsPerDay(array $workWeeks, CarbonImmutable $from, CarbonImmutable $to, array $absentDates): ?array
    {
        $toDate = $to->format('Y-m-d');
        $rows = self::rowsUntil($workWeeks, $toDate);
        if ($rows === []) {
            return null;
        }

        $days = [];
        $hasWeekday = false;
        $hasOrdinaryWeekday = false;
        $index = -1;
        $count = count($rows);
        // Walk the dates as plain calendar days (no timezone arithmetic, DST cannot shift a day)
        for ($day = CarbonImmutable::createFromFormat('!Y-m-d', $from->format('Y-m-d'), 'UTC'); $day !== null && $day->format('Y-m-d') <= $toDate; $day = $day->addDay()) {
            $date = $day->format('Y-m-d');
            while ($index + 1 < $count && $rows[$index + 1]['date'] <= $date) {
                $index++;
            }
            if ($index < 0 || $day->isWeekend()) {
                continue;
            }
            $hasWeekday = true;
            if ($rows[$index]['no_minimum']) {
                continue;
            }
            $hasOrdinaryWeekday = true;
            if (! isset($absentDates[$date])) {
                $days[] = $rows[$index]['weekly_seconds'];
            }
        }

        // Without a weekday under any row, the row in force at the end decides
        $onlyNoMinimum = $hasWeekday ? ! $hasOrdinaryWeekday : $rows[$count - 1]['no_minimum'];

        return $onlyNoMinimum ? null : $days;
    }
}
