<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The closing rules as pure date arithmetic (D-03, P-07, P-08, P-09): no database, no clock. Built by
 * ClosingSettings from one organization's rows and called by everything that needs a month state.
 *
 * Months are strings YYYY-MM-01 and days strings YYYY-MM-DD, both Europe/Madrid calendar dates. They are
 * compared as strings, so no time zone or daylight-saving change ever enters.
 *
 * A month closes at the end of the day `close_days` after its last day; its review ends at the end of
 * the day `review_days` after that. Each month takes the lengths row with the greatest `from_month` not
 * after it (else 7 and 23), so a later row never changes an earlier month (O-07).
 */
final readonly class ClosingCalendar
{
    public const int DEFAULT_CLOSE_DAYS = 7;

    public const int DEFAULT_REVIEW_DAYS = 23;

    /**
     * @param  list<array{from_month: string, close_days: int, review_days: int}>  $lengths
     */
    public function __construct(
        private ?string $firstLockedMonth,
        private array $lengths,
    ) {}

    public function appliesTo(string $month): bool
    {
        return $this->firstLockedMonth !== null && $month >= $this->firstLockedMonth;
    }

    /**
     * @return array{close_days: int, review_days: int}
     */
    public function lengthsFor(string $month): array
    {
        $lengths = ['close_days' => self::DEFAULT_CLOSE_DAYS, 'review_days' => self::DEFAULT_REVIEW_DAYS];
        $from = '';
        foreach ($this->lengths as $row) {
            if ($row['from_month'] <= $month && $row['from_month'] > $from) {
                $from = $row['from_month'];
                $lengths = ['close_days' => $row['close_days'], 'review_days' => $row['review_days']];
            }
        }

        return $lengths;
    }

    /**
     * The last day on which the person can still change the month.
     */
    public function closesOn(string $month): string
    {
        return self::date($month)->endOfMonth()->addDays($this->lengthsFor($month)['close_days'])->format('Y-m-d');
    }

    /**
     * The last day of the project review; the month is final from the day after.
     */
    public function reviewEndsOn(string $month): string
    {
        return self::date($this->closesOn($month))->addDays($this->lengthsFor($month)['review_days'])->format('Y-m-d');
    }

    /**
     * The ended months a person can still see or act on, newest first: the months before the current one
     * that the calendar applies to and that are not final. The walk back stops at the first month that is
     * not, so it never goes before the first locked month.
     *
     * @return list<string>
     */
    public function endedMonthsInPlay(string $currentMonth, string $today): array
    {
        $months = [];
        $month = self::date($currentMonth)->subMonthNoOverflow()->format('Y-m-d');
        while ($this->appliesTo($month) && $this->state($month, $today) !== MonthState::Final) {
            $months[] = $month;
            $month = self::date($month)->subMonthNoOverflow()->format('Y-m-d');
        }

        return $months;
    }

    /**
     * Null when no lock applies to the month. The person's own closure only matters until the month
     * closes by itself.
     */
    public function state(string $month, string $today, bool $closedByPerson = false): ?MonthState
    {
        if (! $this->appliesTo($month)) {
            return null;
        }
        if ($today <= $this->closesOn($month)) {
            return $closedByPerson ? MonthState::Closed : MonthState::Open;
        }
        if ($today <= $this->reviewEndsOn($month)) {
            return MonthState::Review;
        }

        return MonthState::Final;
    }

    private static function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC')
            ?: throw new InvalidArgumentException('Invalid date.');
    }
}
