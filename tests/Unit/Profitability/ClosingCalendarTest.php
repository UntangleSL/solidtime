<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\MonthState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The month states by date (D-03, P-07, P-08, P-09, O-07), proven without a database and without a
 * clock: the caller passes "today" as a local date.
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
}
