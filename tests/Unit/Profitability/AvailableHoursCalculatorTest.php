<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Reporting\AvailableHoursCalculator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Available hours from dated working weeks (D-13, A9): weekly / 5 per Monday to Friday, the row in force
 * that day, rounded once; and the count of the days worked (D-01). Proven without a database.
 */
#[CoversClass(AvailableHoursCalculator::class)]
class AvailableHoursCalculatorTest extends TestCase
{
    private const int HOUR = 3600;

    /**
     * @param  list<array{0: string, 1: int, 2?: bool}>  $rows  date, weekly seconds, no minimum hours
     * @return list<array{effective_from: CarbonImmutable, weekly_seconds: int, no_minimum: bool}>
     */
    private static function weeks(array $rows): array
    {
        return array_map(fn (array $row): array => [
            'effective_from' => CarbonImmutable::parse($row[0], 'Europe/Madrid'),
            'weekly_seconds' => $row[1],
            'no_minimum' => $row[2] ?? false,
        ], $rows);
    }

    /**
     * @return array<string, array{0: list<array{0: string, 1: int}>, 1: string, 2: string, 3: int|null}>
     */
    public static function cases(): array
    {
        return [
            'full month, 21 weekdays x 8 h' => [[['2026-01-01', 40 * self::HOUR]], '2026-11-01', '2026-11-30', 604800],
            'mid-month change 40 h to 32 h' => [
                [['2026-01-01', 40 * self::HOUR], ['2026-11-16', 32 * self::HOUR]],
                '2026-11-01', '2026-11-30',
                // 10 x 8 h + 11 x 6.4 h = 150.4 h
                541440,
            ],
            'rows in any order' => [
                [['2026-11-16', 32 * self::HOUR], ['2026-01-01', 40 * self::HOUR]],
                '2026-11-01', '2026-11-30',
                541440,
            ],
            'first week mid-month: earlier days count nothing' => [
                [['2026-11-16', 40 * self::HOUR]], '2026-11-01', '2026-11-30', 88 * self::HOUR,
            ],
            'no row on or before the range end' => [[['2026-12-01', 40 * self::HOUR]], '2026-11-01', '2026-11-30', null],
            'no rows at all' => [[], '2026-11-01', '2026-11-30', null],
            'weekend only' => [[['2026-01-01', 40 * self::HOUR]], '2026-11-07', '2026-11-08', 0],
            'capped at today (Wednesday 18 Nov)' => [[['2026-01-01', 40 * self::HOUR]], '2026-11-01', '2026-11-18', 13 * 8 * self::HOUR],
            'row starting on the range end' => [[['2026-11-30', 40 * self::HOUR]], '2026-11-01', '2026-11-30', 8 * self::HOUR],
            'odd week rounded once' => [[['2026-01-01', 37 * self::HOUR + 1]], '2026-11-02', '2026-11-04', (int) round(3 * (37 * self::HOUR + 1) / 5)],
        ];
    }

    /**
     * @param  list<array{0: string, 1: int}>  $rows
     */
    #[DataProvider('cases')]
    public function test_available_seconds(array $rows, string $from, string $to, ?int $expected): void
    {
        // Act
        $seconds = AvailableHoursCalculator::availableSeconds(
            self::weeks($rows),
            CarbonImmutable::parse($from, 'Europe/Madrid'),
            CarbonImmutable::parse($to, 'Europe/Madrid'),
        );

        // Assert
        $this->assertSame($expected, $seconds);
    }

    public function test_daylight_saving_change_does_not_shift_days(): void
    {
        // Arrange: Europe/Madrid leaves summer time on Sunday 25 October 2026
        $weeks = self::weeks([['2026-01-01', 40 * self::HOUR]]);

        // Act
        $seconds = AvailableHoursCalculator::availableSeconds(
            $weeks,
            CarbonImmutable::parse('2026-10-01', 'Europe/Madrid'),
            CarbonImmutable::parse('2026-10-31', 'Europe/Madrid'),
        );

        // Assert: 22 weekdays x 8 h
        $this->assertSame(176 * self::HOUR, $seconds);
    }

    public function test_absent_dates_are_skipped_like_weekends(): void
    {
        // Arrange: Monday 1 to Sunday 7 March 2027; days off Monday to Wednesday, a holiday on Friday and
        // a holiday on Saturday (never counted twice)
        $weeks = self::weeks([['2027-01-01', 40 * self::HOUR]]);
        $absent = ['2027-03-01' => true, '2027-03-02' => true, '2027-03-03' => true, '2027-03-05' => true, '2027-03-06' => true];

        // Act
        $seconds = AvailableHoursCalculator::availableSeconds(
            $weeks,
            CarbonImmutable::parse('2027-03-01', 'Europe/Madrid'),
            CarbonImmutable::parse('2027-03-07', 'Europe/Madrid'),
            $absent,
        );

        // Assert: only Thursday is available
        $this->assertSame(8 * self::HOUR, $seconds);
    }

    public function test_absent_dates_keep_the_working_week_of_each_day(): void
    {
        // Arrange: 40 h until Wednesday 3 March 2027, 20 h from Thursday; Thursday is absent
        $weeks = self::weeks([['2027-01-01', 40 * self::HOUR], ['2027-03-04', 20 * self::HOUR]]);

        // Act
        $seconds = AvailableHoursCalculator::availableSeconds(
            $weeks,
            CarbonImmutable::parse('2027-03-01', 'Europe/Madrid'),
            CarbonImmutable::parse('2027-03-05', 'Europe/Madrid'),
            ['2027-03-04' => true],
        );

        // Assert: 3 x 8 h + Friday 4 h
        $this->assertSame(28 * self::HOUR, $seconds);
    }

    public function test_absent_dates_do_not_change_weeks_without_them(): void
    {
        // Arrange: absent dates of the week before the range
        $absent = ['2027-03-01' => true, '2027-03-05' => true];

        // Act
        $seconds = AvailableHoursCalculator::availableSeconds(
            self::weeks([['2027-01-01', 40 * self::HOUR]]),
            CarbonImmutable::parse('2027-03-08', 'Europe/Madrid'),
            CarbonImmutable::parse('2027-03-14', 'Europe/Madrid'),
            $absent,
        );
        $withoutWeek = AvailableHoursCalculator::availableSeconds(
            [],
            CarbonImmutable::parse('2027-03-01', 'Europe/Madrid'),
            CarbonImmutable::parse('2027-03-07', 'Europe/Madrid'),
            $absent,
        );

        // Assert
        $this->assertSame(40 * self::HOUR, $seconds);
        $this->assertNull($withoutWeek);
    }

    /**
     * @return array<string, array{0: list<array{0: string, 1: int}>, 1: string, 2: string, 3: list<string>, 4: int|null}>
     */
    public static function workingDayCases(): array
    {
        $fullTime = [['2027-03-01', 40 * self::HOUR]];

        return [
            'March 2027' => [$fullTime, '2027-03-01', '2027-03-31', [], 23],
            'minus the holiday on the 19th' => [$fullTime, '2027-03-01', '2027-03-31', ['2027-03-19'], 22],
            'an absent weekend day is not taken off twice' => [$fullTime, '2027-03-01', '2027-03-07', ['2027-03-06'], 5],
            'first week mid-month' => [[['2027-03-15', 40 * self::HOUR]], '2027-03-01', '2027-03-31', [], 13],
            'a week of 0 h has no working days' => [[['2027-03-01', 0]], '2027-03-01', '2027-03-31', [], 0],
            'days of a 0 h week are left out' => [
                [['2027-03-01', 40 * self::HOUR], ['2027-03-15', 0]], '2027-03-01', '2027-03-31', [], 10,
            ],
            'a part-time week counts every weekday' => [[['2027-03-01', 20 * self::HOUR]], '2027-03-01', '2027-03-07', [], 5],
            'no row on or before the range end' => [[['2027-04-01', 40 * self::HOUR]], '2027-03-01', '2027-03-31', [], null],
            'no rows at all' => [[], '2027-03-01', '2027-03-31', [], null],
        ];
    }

    /**
     * @param  list<array{0: string, 1: int}>  $rows
     * @param  list<string>  $absent
     */
    #[DataProvider('workingDayCases')]
    public function test_working_days(array $rows, string $from, string $to, array $absent, ?int $expected): void
    {
        // Act
        $days = AvailableHoursCalculator::workingDays(
            self::weeks($rows),
            CarbonImmutable::parse($from, 'Europe/Madrid'),
            CarbonImmutable::parse($to, 'Europe/Madrid'),
            array_fill_keys($absent, true),
        );

        // Assert
        $this->assertSame($expected, $days);
    }

    /**
     * No minimum hours (O-01 to O-03, O-05). November 2026 starts on a Sunday and has 21 weekdays, 10 of
     * them before Monday the 16th; 1 and 2 May 2027 are a weekend.
     *
     * @return array<string, array{0: list<array{0: string, 1: int, 2?: bool}>, 1: string, 2: string, 3: list<string>, 4: int|null}>
     */
    public static function noMinimumCases(): array
    {
        $ordinary = ['2026-01-01', 40 * self::HOUR];
        $noMinimum = ['2026-01-01', 0, true];
        $everyDay = array_map(static fn (int $day): string => sprintf('2026-11-%02d', $day), range(1, 30));

        return [
            'no minimum all month' => [[$noMinimum], '2026-11-01', '2026-11-30', [], null],
            'agreed hours are a reference only' => [[['2026-01-01', 20 * self::HOUR, true]], '2026-11-01', '2026-11-30', [], null],
            'ordinary, then no minimum from the 16th' => [[$ordinary, ['2026-11-16', 0, true]], '2026-11-01', '2026-11-30', [], 80 * self::HOUR],
            'no minimum, then ordinary from the 16th' => [[$noMinimum, ['2026-11-16', 40 * self::HOUR]], '2026-11-01', '2026-11-30', [], 88 * self::HOUR],
            'no minimum starts mid-month, nothing before' => [[['2026-11-16', 0, true]], '2026-11-01', '2026-11-30', [], null],
            'an ordinary week of 0 h is not no minimum' => [[['2026-01-01', 0]], '2026-11-01', '2026-11-30', [], 0],
            'an ordinary week of 0 h, then no minimum' => [[['2026-01-01', 0], ['2026-11-16', 0, true]], '2026-11-01', '2026-11-30', [], 0],
            'an ordinary month fully absent' => [[$ordinary], '2026-11-01', '2026-11-30', $everyDay, 0],
            'a mixed month whose ordinary days are all absent' => [[$ordinary, ['2026-11-16', 0, true]], '2026-11-01', '2026-11-30', array_slice($everyDay, 0, 15), 0],
            'a no minimum month fully absent' => [[$noMinimum], '2026-11-01', '2026-11-30', $everyDay, null],
            'no working day in the range, ordinary' => [[$ordinary], '2027-05-01', '2027-05-02', [], 0],
            'no working day in the range, no minimum' => [[$noMinimum], '2027-05-01', '2027-05-02', [], null],
            'an ordinary week that starts on the last weekend' => [[['2027-01-30', 40 * self::HOUR]], '2027-01-01', '2027-01-31', [], 0],
            'a no minimum that starts on the last weekend, nothing before' => [[['2027-01-30', 0, true]], '2027-01-01', '2027-01-31', [], null],
            'no row in force on any day' => [[['2026-12-01', 0, true]], '2026-11-01', '2026-11-30', [], null],
        ];
    }

    /**
     * @param  list<array{0: string, 1: int, 2?: bool}>  $rows
     * @param  list<string>  $absent
     */
    #[DataProvider('noMinimumCases')]
    public function test_no_minimum_days_are_never_available(array $rows, string $from, string $to, array $absent, ?int $expected): void
    {
        // Act
        $seconds = AvailableHoursCalculator::availableSeconds(
            self::weeks($rows),
            CarbonImmutable::parse($from, 'Europe/Madrid'),
            CarbonImmutable::parse($to, 'Europe/Madrid'),
            array_fill_keys($absent, true),
        );

        // Assert
        $this->assertSame($expected, $seconds);
    }

    public function test_working_days_leave_out_no_minimum_days(): void
    {
        // Arrange
        $from = CarbonImmutable::parse('2026-11-01', 'Europe/Madrid');
        $to = CarbonImmutable::parse('2026-11-30', 'Europe/Madrid');

        // Act
        $mixed = AvailableHoursCalculator::workingDays(self::weeks([['2026-01-01', 40 * self::HOUR], ['2026-11-16', 20 * self::HOUR, true]]), $from, $to);
        $whole = AvailableHoursCalculator::workingDays(self::weeks([['2026-01-01', 20 * self::HOUR, true]]), $from, $to);

        // Assert
        $this->assertSame(10, $mixed);
        $this->assertNull($whole);
    }

    /**
     * @return array<string, array{0: list<array{0: string, 1: int, 2?: bool}>, 1: bool}>
     */
    public static function hasNoMinimumCases(): array
    {
        return [
            'no rows' => [[], false],
            'ordinary' => [[['2026-01-01', 40 * self::HOUR]], false],
            'ordinary week of 0 h' => [[['2026-01-01', 0]], false],
            'whole month' => [[['2026-01-01', 0, true]], true],
            'from the 16th' => [[['2026-01-01', 40 * self::HOUR], ['2026-11-16', 0, true]], true],
            'until the 15th, rows in any order' => [[['2026-11-16', 40 * self::HOUR], ['2026-01-01', 0, true]], true],
            'from the last day' => [[['2026-01-01', 40 * self::HOUR], ['2026-11-30', 0, true]], true],
            'from the next month' => [[['2026-01-01', 40 * self::HOUR], ['2026-12-01', 0, true]], false],
            'ended the day before' => [[['2026-01-01', 0, true], ['2026-11-01', 40 * self::HOUR]], false],
        ];
    }

    /**
     * @param  list<array{0: string, 1: int, 2?: bool}>  $rows
     */
    #[DataProvider('hasNoMinimumCases')]
    public function test_has_no_minimum(array $rows, bool $expected): void
    {
        // Act
        $result = AvailableHoursCalculator::hasNoMinimum(
            self::weeks($rows),
            CarbonImmutable::parse('2026-11-01', 'Europe/Madrid'),
            CarbonImmutable::parse('2026-11-30', 'Europe/Madrid'),
        );

        // Assert
        $this->assertSame($expected, $result);
    }
}
