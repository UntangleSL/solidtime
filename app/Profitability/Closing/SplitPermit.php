<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Models\TimeEntry;
use Carbon\CarbonInterface;
use WeakMap;

/**
 * The two writes that split a closed entry (P-06): shortening one entry and creating the other, which
 * ClosedMonthGuard would refuse. MoveHoursService allows both, saves and forgets them again; the guard asks.
 *
 * A permit belongs to one model object and to exactly one start and end, so it covers no other entry, not
 * another instance of the same row and no other change of times. Bound `scoped`: each request has its own,
 * and nothing outlives it under Octane.
 */
class SplitPermit
{
    /**
     * @var WeakMap<TimeEntry, array{start: int, end: int}>
     */
    private WeakMap $allowed;

    public function __construct()
    {
        /** @var WeakMap<TimeEntry, array{start: int, end: int}> $allowed */
        $allowed = new WeakMap;
        $this->allowed = $allowed;
    }

    public function allow(TimeEntry $entry, CarbonInterface $start, CarbonInterface $end): void
    {
        $this->allowed[$entry] = ['start' => $start->getTimestamp(), 'end' => $end->getTimestamp()];
    }

    /**
     * Whether this object is about to be written with exactly the start and end it was allowed.
     */
    public function covers(TimeEntry $entry): bool
    {
        $permit = $this->allowed[$entry] ?? null;

        return $permit !== null
            && $entry->end !== null
            && $entry->start->getTimestamp() === $permit['start']
            && $entry->end->getTimestamp() === $permit['end'];
    }

    public function forget(TimeEntry $entry): void
    {
        unset($this->allowed[$entry]);
    }
}
