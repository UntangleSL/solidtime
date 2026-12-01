<?php

declare(strict_types=1);

namespace App\Profitability\Absence;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Which weekdays a person is absent (D-07, D-11): the single rule every Phase 9 consumer (chargeability,
 * occupancy, the allocation check, the dashboard) goes through, so the numbers agree between tabs.
 *
 * Rules, in the order they are evaluated for one local calendar date:
 *
 * 1. Saturdays and Sundays are never absent: the working week runs Monday to Friday (D-08).
 * 2. An Admin "extra day off" override covering the date makes it absent, whatever else applies (D-11).
 * 3. A "works these days" override covering the date makes it a working day (D-07, D-11).
 * 4. Otherwise the date is absent when it is a holiday of the person's calendar or inside one of their
 *    marked days off (D-07).
 *
 * absent(d) = weekday(d) AND (extra(d) OR (NOT works(d) AND (holiday(d) OR dayOff(d))))
 *
 * Every range is inclusive at both ends and is clipped to the requested window. Dates are walked as
 * plain calendar days (no timezone arithmetic, a daylight-saving change cannot shift a day), exactly like
 * AvailableHoursCalculator. A walk longer than MAX_DAYS throws, so no input can loop without bound.
 *
 * Pure: no database, no clock.
 */
final class AbsenceResolver
{
    /** Upper bound of one walk, in days (ten years and change). */
    public const int MAX_DAYS = 3660;

    /**
     * @param  array<string, true>  $holidays  Y-m-d holidays of the person's calendar
     * @param  list<array{0: string, 1: string}>  $daysOff  inclusive Y-m-d ranges marked as days off
     * @param  list<array{0: string, 1: string}>  $works  inclusive Y-m-d "works these days" overrides
     * @param  list<array{0: string, 1: string}>  $extra  inclusive Y-m-d "extra day off" overrides
     * @param  string  $from  first Y-m-d of the window (inclusive)
     * @param  string  $to  last Y-m-d of the window (inclusive)
     * @return array<string, true> absent weekdays inside the window, in date order
     */
    public static function absentDates(array $holidays, array $daysOff, array $works, array $extra, string $from, string $to): array
    {
        $absent = [];
        foreach (self::weekdays($from, $to) as $date) {
            if (self::covers($extra, $date)) {
                $absent[$date] = true;

                continue;
            }
            if (self::covers($works, $date)) {
                continue;
            }
            if (isset($holidays[$date]) || self::covers($daysOff, $date)) {
                $absent[$date] = true;
            }
        }

        return $absent;
    }

    /**
     * The first and last weekday inside an inclusive range, or null when the range holds no weekday.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function normalizeRange(string $from, string $to): ?array
    {
        $weekdays = self::weekdays($from, $to);
        if ($weekdays === []) {
            return null;
        }

        return [$weekdays[0], $weekdays[count($weekdays) - 1]];
    }

    /**
     * The weekdays of an inclusive range that are not in $excluded.
     *
     * @param  array<string, true>  $excluded  Y-m-d dates to leave out (weekends and dates outside the range are ignored)
     */
    public static function countWeekdays(string $from, string $to, array $excluded = []): int
    {
        $count = 0;
        foreach (self::weekdays($from, $to) as $date) {
            if (! isset($excluded[$date])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Every Monday to Friday of an inclusive range as Y-m-d, in order; empty when $to is before $from.
     *
     * @return list<string>
     */
    private static function weekdays(string $from, string $to): array
    {
        $start = self::date($from);
        $end = self::date($to);
        if ($end->lessThan($start)) {
            return [];
        }
        if ($start->diffInDays($end) + 1 > self::MAX_DAYS) {
            throw new InvalidArgumentException('A date range may span at most '.self::MAX_DAYS.' days.');
        }

        $toDate = $end->format('Y-m-d');
        $dates = [];
        for ($day = $start; $day->format('Y-m-d') <= $toDate; $day = $day->addDay()) {
            if (! $day->isWeekend()) {
                $dates[] = $day->format('Y-m-d');
            }
        }

        return $dates;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $ranges  inclusive Y-m-d ranges
     */
    private static function covers(array $ranges, string $date): bool
    {
        foreach ($ranges as [$start, $end]) {
            if ($start <= $date && $date <= $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * The calendar date of a Y-m-d string as midnight UTC.
     */
    private static function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC')
            ?: throw new InvalidArgumentException('Invalid date: '.$value);
    }
}
