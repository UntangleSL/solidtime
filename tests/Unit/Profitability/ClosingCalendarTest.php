<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\MonthState;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

/**
 * The month states by date (D-03, P-07, P-08, P-09, O-07), and what a save of the closing rules changes,
 * proven without a database and without a clock: the caller passes "today" as a local date.
 */
#[CoversClass(ClosingCalendar::class)]
#[CoversClass(MonthState::class)]
class ClosingCalendarTest extends TestCase
{
    private const string JANUARY = '2027-01-01';

    /**
     * @param  list<array{from_month: string, close_days: int, review_days: int}>  $lengths
     */
    private function calendar(?string $firstLockedMonth = self::JANUARY, array $lengths = []): ClosingCalendar
    {
        return new ClosingCalendar($firstLockedMonth, $lengths);
    }

    public function test_default_lengths_are_seven_and_twenty_three_days(): void
    {
        $this->assertSame(7, ClosingCalendar::DEFAULT_CLOSE_DAYS);
        $this->assertSame(23, ClosingCalendar::DEFAULT_REVIEW_DAYS);
        $this->assertSame(['close_days' => 7, 'review_days' => 23], $this->calendar()->lengthsFor(self::JANUARY));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function limits(): array
    {
        return [
            'January 2027' => [self::JANUARY, '2027-02-07', '2027-03-02'],
            'December closes in the next year' => ['2027-12-01', '2028-01-07', '2028-01-30'],
            'February 2027' => ['2027-02-01', '2027-03-07', '2027-03-30'],
            'February 2028 is a leap month' => ['2028-02-01', '2028-03-07', '2028-03-30'],
        ];
    }

    #[DataProvider('limits')]
    public function test_a_month_closes_and_ends_its_review_on_fixed_days(string $month, string $closesOn, string $reviewEndsOn): void
    {
        $calendar = $this->calendar();

        $this->assertSame($closesOn, $calendar->closesOn($month));
        $this->assertSame($reviewEndsOn, $calendar->reviewEndsOn($month));
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: MonthState}>
     */
    public static function januaryStates(): array
    {
        return [
            'during the month' => ['2027-01-15', false, MonthState::Open],
            'during the month, closed early' => ['2027-01-15', true, MonthState::Closed],
            'last day to close' => ['2027-02-07', false, MonthState::Open],
            'last day to close, closed by the person' => ['2027-02-07', true, MonthState::Closed],
            'first day of the review' => ['2027-02-08', false, MonthState::Review],
            'the review ignores the closure' => ['2027-02-08', true, MonthState::Review],
            'last day of the review' => ['2027-03-02', false, MonthState::Review],
            'first final day' => ['2027-03-03', false, MonthState::Final],
            'final ignores the closure' => ['2027-03-03', true, MonthState::Final],
        ];
    }

    #[DataProvider('januaryStates')]
    public function test_the_state_of_january_follows_the_date(string $today, bool $closedByPerson, MonthState $expected): void
    {
        $this->assertSame($expected, $this->calendar()->state(self::JANUARY, $today, $closedByPerson));
    }

    public function test_a_review_of_zero_days_makes_the_day_after_the_close_final(): void
    {
        $calendar = $this->calendar(self::JANUARY, [
            ['from_month' => self::JANUARY, 'close_days' => 7, 'review_days' => 0],
        ]);

        $this->assertSame(MonthState::Open, $calendar->state(self::JANUARY, '2027-02-07'));
        $this->assertSame(MonthState::Final, $calendar->state(self::JANUARY, '2027-02-08'));
    }

    public function test_a_month_before_the_first_locked_month_has_no_state(): void
    {
        $calendar = $this->calendar();

        $this->assertFalse($calendar->appliesTo('2026-12-01'));
        $this->assertNull($calendar->state('2026-12-01', '2027-06-01'));
        $this->assertNull($calendar->state('2026-12-01', '2026-12-15', true));
        $this->assertTrue($calendar->appliesTo(self::JANUARY));
    }

    public function test_without_a_first_locked_month_nothing_has_a_state(): void
    {
        $calendar = $this->calendar(null);

        $this->assertFalse($calendar->appliesTo(self::JANUARY));
        $this->assertNull($calendar->state(self::JANUARY, '2027-06-01'));
        $this->assertNull($calendar->state(self::JANUARY, '2027-01-15', true));
    }

    public function test_a_month_uses_the_latest_lengths_row_not_after_it(): void
    {
        // Rows in no particular order
        $calendar = $this->calendar(self::JANUARY, [
            ['from_month' => '2027-06-01', 'close_days' => 3, 'review_days' => 5],
            ['from_month' => '2027-03-01', 'close_days' => 10, 'review_days' => 10],
        ]);

        $this->assertSame(['close_days' => 7, 'review_days' => 23], $calendar->lengthsFor('2027-02-01'));
        $this->assertSame(['close_days' => 10, 'review_days' => 10], $calendar->lengthsFor('2027-03-01'));
        $this->assertSame(['close_days' => 10, 'review_days' => 10], $calendar->lengthsFor('2027-05-01'));
        $this->assertSame(['close_days' => 3, 'review_days' => 5], $calendar->lengthsFor('2027-06-01'));
        $this->assertSame(['close_days' => 3, 'review_days' => 5], $calendar->lengthsFor('2028-01-01'));
        $this->assertSame('2027-04-10', $calendar->closesOn('2027-03-01'));
        $this->assertSame('2027-04-20', $calendar->reviewEndsOn('2027-03-01'));
    }

    public function test_a_later_lengths_row_never_changes_an_earlier_month(): void
    {
        $before = $this->calendar();
        $after = $this->calendar(self::JANUARY, [
            ['from_month' => '2027-04-01', 'close_days' => 40, 'review_days' => 40],
        ]);

        foreach (['2027-02-07', '2027-02-08', '2027-03-02', '2027-03-03', '2027-05-01'] as $today) {
            $this->assertSame(
                $before->state(self::JANUARY, $today),
                $after->state(self::JANUARY, $today),
                $today,
            );
        }
    }

    public function test_ended_months_in_play_are_the_ones_before_the_current_month_that_are_not_final(): void
    {
        $calendar = $this->calendar();

        // 1 March: February is open until the 7th, January is in review until the 2nd
        $this->assertSame(['2027-02-01', self::JANUARY], $calendar->endedMonthsInPlay('2027-03-01', '2027-03-01'));
        $this->assertSame(['2027-02-01', self::JANUARY], $calendar->endedMonthsInPlay('2027-03-01', '2027-03-02'));
        $this->assertSame(['2027-02-01'], $calendar->endedMonthsInPlay('2027-03-01', '2027-03-03'));
    }

    public function test_ended_months_in_play_never_reach_before_the_first_locked_month(): void
    {
        $this->assertSame([self::JANUARY], $this->calendar()->endedMonthsInPlay('2027-02-01', '2027-02-02'));
        $this->assertSame([], $this->calendar()->endedMonthsInPlay(self::JANUARY, '2027-01-15'));
        $this->assertSame([], $this->calendar(null)->endedMonthsInPlay('2027-03-01', '2027-03-01'));
    }

    public function test_ended_months_in_play_cross_the_year_newest_first(): void
    {
        $calendar = $this->calendar(self::JANUARY, [
            ['from_month' => self::JANUARY, 'close_days' => 28, 'review_days' => 90],
        ]);

        $this->assertSame(
            ['2027-12-01', '2027-11-01', '2027-10-01', '2027-09-01'],
            $calendar->endedMonthsInPlay('2028-01-01', '2028-01-15'),
        );
    }

    public function test_the_oldest_month_not_final_ignores_the_first_locked_month(): void
    {
        // 10 March 2027: January ended its review on the 2nd
        foreach ([self::JANUARY, '2027-06-01', null] as $firstLockedMonth) {
            $this->assertSame('2027-02-01', $this->calendar($firstLockedMonth)->oldestMonthNotFinal('2027-03-01', '2027-03-10'));
        }
        $this->assertSame(self::JANUARY, $this->calendar()->oldestMonthNotFinal('2027-03-01', '2027-03-02'));
        $this->assertSame('2026-12-01', $this->calendar()->oldestMonthNotFinal(self::JANUARY, '2027-01-15'));
    }

    public function test_the_oldest_month_not_final_never_looks_back_more_than_twelve_months(): void
    {
        $calendar = $this->calendar(self::JANUARY, [
            ['from_month' => '2020-01-01', 'close_days' => 28, 'review_days' => 5000],
        ]);

        $this->assertSame('2026-03-01', $calendar->oldestMonthNotFinal('2027-03-01', '2027-03-10'));
    }

    public function test_the_first_month_is_chosen_from_the_months_not_final_up_to_twelve_months_ahead(): void
    {
        $calendar = $this->calendar('2027-03-01');

        $months = $calendar->selectableFirstMonths('2027-03-01', '2027-03-10');

        $this->assertCount(14, $months);
        $this->assertSame(['2027-02-01', '2027-03-01', '2027-04-01'], array_slice($months, 0, 3));
        $this->assertSame('2028-03-01', $months[13]);
        $this->assertFalse($calendar->isFirstMonthFixed('2027-03-10'));
        $this->assertTrue($calendar->acceptsFirstMonth('2027-02-01', '2027-03-01', '2027-03-10'));
        $this->assertTrue($calendar->acceptsFirstMonth('2028-03-01', '2027-03-01', '2027-03-10'));
        $this->assertFalse($calendar->acceptsFirstMonth(self::JANUARY, '2027-03-01', '2027-03-10'));
        $this->assertFalse($calendar->acceptsFirstMonth('2028-04-01', '2027-03-01', '2027-03-10'));
    }

    public function test_the_first_month_is_fixed_once_it_is_final(): void
    {
        $calendar = $this->calendar();

        // The last day of its review, then the first final day
        $this->assertFalse($calendar->isFirstMonthFixed('2027-03-02'));
        $this->assertTrue($calendar->isFirstMonthFixed('2027-03-03'));
        $this->assertTrue($calendar->acceptsFirstMonth(self::JANUARY, '2027-03-01', '2027-03-10'));
        $this->assertFalse($calendar->acceptsFirstMonth('2027-02-01', '2027-03-01', '2027-03-10'));
        $this->assertFalse($calendar->acceptsFirstMonth('2027-04-01', '2027-03-01', '2027-03-10'));
        $this->assertFalse($this->calendar(null)->isFirstMonthFixed('2027-03-10'));
        $this->assertNull($this->calendar(null)->firstLockedMonth());
    }

    public function test_new_lengths_apply_from_the_oldest_month_not_final(): void
    {
        $saved = $this->calendar()->withSettings(self::JANUARY, 7, 90, '2027-03-01', '2027-03-10');

        $this->assertSame('2027-03-02', $saved->reviewEndsOn(self::JANUARY));
        $this->assertSame(MonthState::Final, $saved->state(self::JANUARY, '2027-03-10'));
        $this->assertSame('2027-06-05', $saved->reviewEndsOn('2027-02-01'));
        $this->assertSame(['close_days' => 7, 'review_days' => 90], $saved->lengthsFor('2028-01-01'));
    }

    public function test_shorter_lengths_can_end_a_month_at_once_and_longer_ones_never_reopen_it(): void
    {
        $shorter = $this->calendar()->withSettings(self::JANUARY, 1, 0, '2027-03-01', '2027-03-10');

        $this->assertSame(MonthState::Final, $shorter->state('2027-02-01', '2027-03-10'));

        $longer = $shorter->withSettings(self::JANUARY, 28, 90, '2027-03-01', '2027-03-11');

        $this->assertSame(MonthState::Final, $longer->state('2027-02-01', '2027-03-11'));
        $this->assertSame('2027-03-01', $longer->closesOn('2027-02-01'));
        $this->assertSame('2027-03-02', $longer->reviewEndsOn(self::JANUARY));
        $this->assertSame('2027-04-28', $longer->closesOn('2027-03-01'));
        $this->assertSame('2027-07-27', $longer->reviewEndsOn('2027-03-01'));
    }

    public function test_a_first_month_moved_in_the_same_save_as_the_lengths_keeps_the_rules(): void
    {
        // Nothing is final yet: the first month moves later and the lengths change from February on
        $later = $this->calendar('2027-02-01')->withSettings('2027-04-01', 3, 5, '2027-03-01', '2027-03-10');

        $this->assertNull($later->state('2027-02-01', '2027-03-10'));
        $this->assertNull($later->state('2027-03-01', '2027-03-10'));
        $this->assertSame(['close_days' => 3, 'review_days' => 5], $later->lengthsFor('2027-02-01'));

        // Back again with no review: February is final as soon as it is saved
        $earlier = $later->withSettings('2027-02-01', 7, 0, '2027-03-01', '2027-03-10');

        $this->assertSame(MonthState::Final, $earlier->state('2027-02-01', '2027-03-10'));
        $this->assertTrue($earlier->isFirstMonthFixed('2027-03-10'));
    }

    /**
     * Many sequences of saves, on the same rules ClosingSettings::save applies under its lock, each with
     * new lengths, a new first month or both, on days that move forward. After every accepted one:
     *  - every month that was final is still final, with the same dates;
     *  - every month from the oldest one not final has the same lengths;
     *  - on that day and later, no month is final after one that is not, and endedMonthsInPlay lists
     *    every ended locked month that is not final.
     */
    public function test_no_sequence_of_saves_reopens_or_moves_a_final_month(): void
    {
        $random = new Randomizer(new Mt19937(20261228));
        $choices = [[1, 0], [1, 90], [28, 0], [28, 90], [7, 23]];
        $covered = ['accepted' => 0, 'fixed' => 0, 'final_at_once' => 0, 'first_later' => 0, 'first_earlier' => 0];

        for ($run = 0; $run < 150; $run++) {
            $calendar = $this->calendar($run % 2 === 0 ? null : self::JANUARY);
            $today = CarbonImmutable::parse('2027-01-01', 'UTC')->addDays($random->getInt(0, 120));

            for ($step = 0; $step < 15; $step++) {
                $today = $today->addDays($random->getInt(0, 50));
                $day = $today->format('Y-m-d');
                $currentMonth = $today->format('Y-m-01');
                [$closeDays, $reviewDays] = $random->getInt(0, 1) === 0
                    ? $choices[$random->getInt(0, 4)]
                    : [$random->getInt(1, 28), $random->getInt(0, 90)];
                $selectable = $calendar->selectableFirstMonths($currentMonth, $day);
                $previousFirst = $calendar->firstLockedMonth();
                $firstMonth = $previousFirst !== null && $random->getInt(0, 1) === 0
                    ? $previousFirst
                    : $selectable[$random->getInt(0, min(5, count($selectable) - 1))];

                if (! $calendar->acceptsFirstMonth($firstMonth, $currentMonth, $day)) {
                    $this->assertTrue($calendar->isFirstMonthFixed($day), 'Only a fixed first month refuses a selectable one');
                    $covered['fixed']++;
                    $firstMonth = (string) $previousFirst;
                }

                $months = $this->monthsBetween('2025-10-01', $today->addMonthsNoOverflow(8)->format('Y-m-01'));
                $next = $calendar->withSettings($firstMonth, $closeDays, $reviewDays, $currentMonth, $day);
                $from = $calendar->oldestMonthNotFinal($currentMonth, $day);
                $context = 'run '.$run.', step '.$step.', '.$day;

                $this->assertSame($this->finalMonths($calendar, $months, $day), array_intersect_key(
                    $this->finalMonths($next, $months, $day),
                    $this->finalMonths($calendar, $months, $day),
                ), 'A final month reopened or moved: '.$context);

                foreach ($this->monthsBetween($from, $today->addMonthsNoOverflow(14)->format('Y-m-01')) as $month) {
                    $this->assertSame($next->lengthsFor($from), $next->lengthsFor($month), 'Two lengths in play: '.$context);
                }

                foreach ([0, 1, 29, 61, 125] as $later) {
                    $this->assertMonthsInPlayAreComplete($next, $today->addDays($later), $context.' + '.$later);
                }

                $covered['accepted']++;
                $covered['final_at_once'] += count($this->finalMonths($next, $months, $day)) > count($this->finalMonths($calendar, $months, $day)) ? 1 : 0;
                $covered['first_later'] += $previousFirst !== null && $firstMonth > $previousFirst ? 1 : 0;
                $covered['first_earlier'] += $previousFirst !== null && $firstMonth < $previousFirst ? 1 : 0;
                $calendar = $next;
            }
        }

        // The sequences reached every kind of change, so none of the checks above passed for lack of cases
        foreach ($covered as $kind => $count) {
            $this->assertGreaterThan(20, $count, $kind);
        }
    }

    /**
     * @return list<string>
     */
    private function monthsBetween(string $first, string $last): array
    {
        $months = [];
        for ($month = CarbonImmutable::parse($first, 'UTC'); $month->format('Y-m-d') <= $last; $month = $month->addMonthNoOverflow()) {
            $months[] = $month->format('Y-m-d');
        }

        return $months;
    }

    /**
     * The final months with their two dates, keyed by month.
     *
     * @param  list<string>  $months
     * @return array<string, array{0: string, 1: string}>
     */
    private function finalMonths(ClosingCalendar $calendar, array $months, string $today): array
    {
        $final = [];
        foreach ($months as $month) {
            if ($calendar->state($month, $today) === MonthState::Final) {
                $final[$month] = [$calendar->closesOn($month), $calendar->reviewEndsOn($month)];
            }
        }

        return $final;
    }

    /**
     * endedMonthsInPlay stops at the first final month it meets: check it against every ended month, and
     * that no locked month is final after one that is not.
     */
    private function assertMonthsInPlayAreComplete(ClosingCalendar $calendar, CarbonImmutable $today, string $context): void
    {
        $day = $today->format('Y-m-d');
        $currentMonth = $today->format('Y-m-01');
        $expected = [];
        $open = false;
        foreach ($this->monthsBetween('2025-10-01', $currentMonth) as $month) {
            $state = $calendar->state($month, $day);
            if ($state === null) {
                continue;
            }
            if ($state === MonthState::Final) {
                $this->assertFalse($open, 'A month is final after one that is not: '.$context.', '.$month);

                continue;
            }
            $open = true;
            if ($month < $currentMonth) {
                array_unshift($expected, $month);
            }
        }

        $this->assertSame($expected, $calendar->endedMonthsInPlay($currentMonth, $day), $context);
    }
}
