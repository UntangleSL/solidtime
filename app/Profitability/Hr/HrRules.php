<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

use App\Profitability\Absence\AbsenceResolver;
use DateTimeImmutable;

/**
 * How the data of the HR app becomes working weeks and days off (N-03, N-04, N-06).
 *
 * Pure: no database, no clock.
 */
final class HrRules
{
    /**
     * The working week history of one person from the first date the HR app knows on: its hours, the time
     * without minimum hours, a 0 h week after the last day worked, and our own chargeability target,
     * which the HR app does not have, on the dates it changed.
     *
     * Empty when the HR app gives neither hours nor a time without minimum: then nothing is replaced.
     *
     * @param  string|null  $typeChangedOn  Y-m-d the switch between "with" and "without" minimum was first seen
     * @param  list<array{from: string, target_percent: int|null}>  $current  the stored rows, oldest first
     * @param  string  $today  Y-m-d
     * @return list<array{from: string, weekly_seconds: int, no_minimum: bool, target_percent: int|null}> oldest first
     */
    public static function workWeeks(HrPersonData $person, ?string $typeChangedOn, array $current, string $today): array
    {
        [$noMinimumFrom, $noMinimumUntil] = self::noMinimumSpan($person, $typeChangedOn, $today);
        $dates = array_column($person->hours, 'from');
        if ($noMinimumFrom !== null) {
            $dates[] = $noMinimumFrom;
        }
        if ($dates === []) {
            return [];
        }
        $first = min($dates);
        if ($noMinimumUntil !== null) {
            $dates[] = $noMinimumUntil;
        }
        $gone = $person->exitDate === null ? null : self::dayAfter($person->exitDate);
        if ($gone !== null && $gone > $first) {
            $dates[] = $gone;
        }
        foreach ($current as $row) {
            if ($row['from'] > $first) {
                $dates[] = $row['from'];
            }
        }
        $dates = array_values(array_unique($dates));
        sort($dates);

        $rows = [];
        $previous = null;
        foreach ($dates as $date) {
            if ($gone !== null && $date >= $gone) {
                $values = ['weekly_seconds' => 0, 'no_minimum' => false, 'target_percent' => null];
            } else {
                $hours = null;
                foreach ($person->hours as $step) {
                    $hours = $step['from'] <= $date ? $step['weekly_seconds'] : $hours;
                }
                // Hours not filled in yet after an internship: still no minimum, never a week of 0 h
                $noMinimum = $noMinimumFrom !== null && $date >= $noMinimumFrom
                    && ($noMinimumUntil === null || $date < $noMinimumUntil || $hours === null);
                if (! $noMinimum && $hours === null) {
                    continue;
                }
                $target = null;
                foreach ($noMinimum ? [] : $current as $row) {
                    $target = $row['from'] <= $date ? $row['target_percent'] : $target;
                }
                $values = ['weekly_seconds' => $hours ?? 0, 'no_minimum' => $noMinimum, 'target_percent' => $target];
            }
            if ($values !== $previous) {
                $rows[] = ['from' => $date, ...$values];
                $previous = $values;
            }
        }

        return $rows;
    }

    /**
     * The weekdays of the absences as ranges that do not overlap, oldest first (N-06).
     *
     * @param  list<array{0: string, 1: string}>  $ranges  inclusive Y-m-d ranges
     * @return list<array{0: string, 1: string}>
     */
    public static function mergeRanges(array $ranges): array
    {
        sort($ranges);
        $merged = [];
        foreach ($ranges as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        $result = [];
        foreach ($merged as [$start, $end]) {
            $weekdays = AbsenceResolver::normalizeRange($start, $end);
            if ($weekdays !== null) {
                $result[] = $weekdays;
            }
        }

        return $result;
    }

    /**
     * From (inclusive) and until (exclusive, null while it lasts) of the time without minimum hours; two
     * nulls when there is none.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function noMinimumSpan(HrPersonData $person, ?string $typeChangedOn, string $today): array
    {
        $start = $person->entryDate ?? $person->hours[0]['from'] ?? null;
        if ($person->hasNoMinimum()) {
            return [$typeChangedOn ?? $start ?? substr($today, 0, 4).'-01-01', null];
        }

        $until = $person->contractDate ?? $typeChangedOn;

        return $start !== null && $until !== null && $start < $until && ($typeChangedOn !== null || $person->entryDate !== null)
            ? [$start, $until]
            : [null, null];
    }

    private static function dayAfter(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }
}
