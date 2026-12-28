<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Which end of an entry is split off when only part of it moves (P-06): pure arithmetic, no database, no
 * clock. Called by MoveHoursService.
 *
 * The two pieces are consecutive and cover exactly the old time. An entry counts in the month of its start,
 * so both pieces have to start in the local month of the old start, or the person's months would change:
 * the tail moves when it can, else the head, else the entry cannot be split.
 *
 * All four moments are UTC.
 */
final readonly class SplitPlan
{
    private function __construct(
        public CarbonImmutable $keptStart,
        public CarbonImmutable $keptEnd,
        public CarbonImmutable $movedStart,
        public CarbonImmutable $movedEnd,
    ) {}

    /**
     * Null when neither end can be split off inside the month.
     *
     * @param  int  $seconds  how much moves: more than 0 and less than the duration
     * @param  string  $timezone  the time zone that decides the month
     */
    public static function for(CarbonImmutable $start, CarbonImmutable $end, int $seconds, string $timezone): ?self
    {
        if ($seconds <= 0 || $seconds >= $end->getTimestamp() - $start->getTimestamp()) {
            throw new InvalidArgumentException('A split moves part of an entry.');
        }

        $start = $start->utc();
        $end = $end->utc();
        $month = static fn (CarbonImmutable $moment): string => $moment->setTimezone($timezone)->format('Y-m');

        // The tail moves: what stays keeps the old start
        $cut = $end->subSeconds($seconds);
        if ($month($cut) === $month($start)) {
            return new self($start, $cut, $cut, $end);
        }

        // The head moves: what stays starts after it
        $cut = $start->addSeconds($seconds);
        if ($month($cut) === $month($start)) {
            return new self($cut, $end, $start, $cut);
        }

        return null;
    }
}
