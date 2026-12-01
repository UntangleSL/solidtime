<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Absence\AbsenceResolver;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The absent-day rule (D-07, D-11): weekdays only, extra day off beats "works these days", which beats a
 * holiday of the person's calendar or a marked day off. Ranges are inclusive at both ends. Proven without a
 * database. The week used throughout: Monday 1 March 2027 to Sunday 7 March 2027.
 */
#[CoversClass(AbsenceResolver::class)]
class AbsenceResolverTest extends TestCase
{
    private const string WEDNESDAY = '2027-03-03';

    /**
     * Every combination of the four inputs on one weekday, with the expected outcome written out (not
     * derived from the formula under test).
     *
     * @return array<string, array{0: bool, 1: bool, 2: bool, 3: bool, 4: bool}>
     */
    public static function precedence(): array
    {
        // extra, works, holiday, day off => absent
        return [
            'nothing marked: working' => [false, false, false, false, false],
            'day off: absent' => [false, false, false, true, true],
            'holiday: absent' => [false, false, true, false, true],
            'holiday + day off: absent' => [false, false, true, true, true],
            'works alone: working' => [false, true, false, false, false],
            'day off + works: working' => [false, true, false, true, false],
            'holiday + works: working' => [false, true, true, false, false],
            'holiday + day off + works: working' => [false, true, true, true, false],
            'extra alone: absent' => [true, false, false, false, true],
            'extra + day off: absent' => [true, false, false, true, true],
            'extra + holiday: absent' => [true, false, true, false, true],
            'extra + holiday + day off: absent' => [true, false, true, true, true],
            'extra + works: absent' => [true, true, false, false, true],
            'extra + day off + works: absent' => [true, true, false, true, true],
            'extra + holiday + works: absent' => [true, true, true, false, true],
            'everything marked: absent' => [true, true, true, true, true],
        ];
    }

    #[DataProvider('precedence')]
    public function test_precedence_on_one_weekday(bool $extra, bool $works, bool $holiday, bool $dayOff, bool $absent): void
    {
        // Arrange
        $day = [self::WEDNESDAY, self::WEDNESDAY];

        // Act
        $dates = AbsenceResolver::absentDates(
            $holiday ? [self::WEDNESDAY => true] : [],
            $dayOff ? [$day] : [],
            $works ? [$day] : [],
            $extra ? [$day] : [],
            '2027-03-01',
            '2027-03-07',
        );

        // Assert
        $this->assertSame($absent ? [self::WEDNESDAY => true] : [], $dates);
    }

    public function test_holiday_and_day_off_range_give_four_absent_weekdays(): void
    {
        // Act: holiday on Friday, days off Monday to Wednesday
        $dates = AbsenceResolver::absentDates(
            ['2027-03-05' => true],
            [['2027-03-01', '2027-03-03']],
            [],
            [],
            '2027-03-01',
            '2027-03-07',
        );

        // Assert
        $this->assertSame([
            '2027-03-01' => true,
            '2027-03-02' => true,
            '2027-03-03' => true,
            '2027-03-05' => true,
        ], $dates);
    }

    public function test_weekends_are_never_absent(): void
    {
        // Act: a holiday on Saturday and Sunday, an extra day off on Saturday
        $dates = AbsenceResolver::absentDates(
            ['2027-03-06' => true, '2027-03-07' => true],
            [],
            [],
            [['2027-03-06', '2027-03-06']],
            '2027-03-01',
            '2027-03-07',
        );

        // Assert
        $this->assertSame([], $dates);
    }

    public function test_day_off_from_friday_to_monday_counts_two_weekdays(): void
    {
        // Act
        $dates = AbsenceResolver::absentDates([], [['2027-03-05', '2027-03-08']], [], [], '2027-03-01', '2027-03-14');

        // Assert
        $this->assertSame(['2027-03-05' => true, '2027-03-08' => true], $dates);
    }

    public function test_works_override_on_a_weekend_changes_nothing(): void
    {
        // Act: "works these days" Saturday to Monday over a day off on Monday
        $dates = AbsenceResolver::absentDates(
            [],
            [['2027-03-08', '2027-03-08'], ['2027-03-05', '2027-03-05']],
            [['2027-03-06', '2027-03-08']],
            [],
            '2027-03-01',
            '2027-03-14',
        );

        // Assert: Monday is covered by the override, Friday is not
        $this->assertSame(['2027-03-05' => true], $dates);
    }

    public function test_ranges_are_inclusive_and_clipped_to_the_window(): void
    {
        // Act: a day-off range from February into the window, another ending after it, holidays outside it
        $dates = AbsenceResolver::absentDates(
            ['2027-02-26' => true, '2027-03-09' => true, '2027-03-04' => true],
            [['2027-02-22', '2027-03-02'], ['2027-03-05', '2027-03-31']],
            [],
            [],
            '2027-03-01',
            '2027-03-05',
        );

        // Assert
        $this->assertSame([
            '2027-03-01' => true,
            '2027-03-02' => true,
            '2027-03-04' => true,
            '2027-03-05' => true,
        ], $dates);
    }

    public function test_a_window_ending_before_it_starts_is_empty(): void
    {
        // Act
        $dates = AbsenceResolver::absentDates(['2027-03-03' => true], [], [], [], '2027-03-05', '2027-03-01');

        // Assert
        $this->assertSame([], $dates);
    }

    public function test_a_walk_longer_than_ten_years_is_rejected(): void
    {
        // Assert
        $this->expectException(InvalidArgumentException::class);

        // Act
        AbsenceResolver::absentDates([], [], [], [], '2020-01-01', '2031-01-01');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array{0: string, 1: string}|null}>
     */
    public static function ranges(): array
    {
        return [
            'Saturday to Sunday a week later' => ['2027-03-06', '2027-03-14', ['2027-03-08', '2027-03-12']],
            'weekdays already' => ['2027-03-02', '2027-03-04', ['2027-03-02', '2027-03-04']],
            'one weekday' => ['2027-03-03', '2027-03-03', ['2027-03-03', '2027-03-03']],
            'weekend only' => ['2027-03-06', '2027-03-07', null],
            'Saturday only' => ['2027-03-06', '2027-03-06', null],
            'end before start' => ['2027-03-05', '2027-03-01', null],
        ];
    }

    /**
     * @param  array{0: string, 1: string}|null  $expected
     */
    #[DataProvider('ranges')]
    public function test_normalize_range_trims_weekends(string $from, string $to, ?array $expected): void
    {
        // Act
        $range = AbsenceResolver::normalizeRange($from, $to);

        // Assert
        $this->assertSame($expected, $range);
    }

    public function test_count_weekdays_excludes_the_given_dates(): void
    {
        // Act
        $all = AbsenceResolver::countWeekdays('2027-03-01', '2027-03-14');
        $without = AbsenceResolver::countWeekdays('2027-03-01', '2027-03-14', [
            '2027-03-03' => true,
            '2027-03-06' => true,
            '2027-03-20' => true,
        ]);

        // Assert: a weekend date or a date outside the range in the set changes nothing
        $this->assertSame(10, $all);
        $this->assertSame(9, $without);
        $this->assertSame(0, AbsenceResolver::countWeekdays('2027-03-06', '2027-03-07'));
    }
}
