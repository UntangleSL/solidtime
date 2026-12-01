<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Allocation\PlannedHoursResolver;
use App\Profitability\Enums\ContractSchedule;
use App\Profitability\Periods\PeriodBounds;
use App\Profitability\Periods\PeriodCalendar;
use App\Profitability\Periods\PlanDistributor;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/**
 * The read-only projection of the periods the materializer has not created yet (D-02, D-14/A9): the next
 * periods of a renewing contract from its terms, each split evenly over its months, never past the end
 * date and bounded. Proven without a database; the stored-plan path of forProject is proven by
 * ProjectAllocationsTest (09-08).
 */
#[CoversClass(PlannedHoursResolver::class)]
class PlannedHoursResolverTest extends TestCase
{
    private const int HOUR = 3600;

    private function resolver(): PlannedHoursResolver
    {
        return new PlannedHoursResolver(new PeriodCalendar, new PlanDistributor);
    }

    private static function bounds(string $startsOn, string $endsOn): PeriodBounds
    {
        return new PeriodBounds(self::date($startsOn), self::date($endsOn), false);
    }

    private static function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC');
    }

    public function test_monthly_contract_projects_every_later_month(): void
    {
        // Act
        $months = $this->resolver()->projectMonths(
            ContractSchedule::Monthly,
            self::bounds('2027-03-01', '2027-03-31'),
            null,
            null,
            40 * self::HOUR,
            '2027-08-01',
        );

        // Assert
        $this->assertSame([
            '2027-04-01' => 40 * self::HOUR,
            '2027-05-01' => 40 * self::HOUR,
            '2027-06-01' => 40 * self::HOUR,
            '2027-07-01' => 40 * self::HOUR,
            '2027-08-01' => 40 * self::HOUR,
        ], $months);
    }

    public function test_quarterly_contract_splits_each_quarter_evenly(): void
    {
        // Act: the quarter starting in July starts before the last requested month, so all of it is projected
        $months = $this->resolver()->projectMonths(
            ContractSchedule::Quarterly,
            self::bounds('2027-01-01', '2027-03-31'),
            null,
            null,
            120 * self::HOUR,
            '2027-07-01',
        );

        // Assert
        $this->assertSame([
            '2027-04-01' => 40 * self::HOUR,
            '2027-05-01' => 40 * self::HOUR,
            '2027-06-01' => 40 * self::HOUR,
            '2027-07-01' => 40 * self::HOUR,
            '2027-08-01' => 40 * self::HOUR,
            '2027-09-01' => 40 * self::HOUR,
        ], $months);
    }

    public function test_uneven_quarter_uses_the_plan_distributor(): void
    {
        // Act: 100 h over three months = 33.5 h, 33.5 h, 33 h (extra half hours to the earlier months)
        $months = $this->resolver()->projectMonths(
            ContractSchedule::Quarterly,
            self::bounds('2027-01-01', '2027-03-31'),
            null,
            null,
            100 * self::HOUR,
            '2027-04-01',
        );

        // Assert
        $this->assertSame([
            '2027-04-01' => 120600,
            '2027-05-01' => 120600,
            '2027-06-01' => 118800,
        ], $months);
    }

    public function test_nothing_is_projected_past_the_end_date(): void
    {
        // Act
        $months = $this->resolver()->projectMonths(
            ContractSchedule::Monthly,
            self::bounds('2027-03-01', '2027-03-31'),
            self::date('2027-05-31'),
            null,
            40 * self::HOUR,
            '2027-08-01',
        );

        // Assert
        $this->assertSame(['2027-04-01' => 40 * self::HOUR, '2027-05-01' => 40 * self::HOUR], $months);
    }

    public function test_one_off_contract_projects_nothing(): void
    {
        // Act
        $months = $this->resolver()->projectMonths(
            ContractSchedule::OneOff,
            self::bounds('2027-01-01', '2027-06-30'),
            self::date('2027-06-30'),
            null,
            100 * self::HOUR,
            '2027-12-01',
        );

        // Assert
        $this->assertSame([], $months);
    }

    public function test_resume_date_skips_the_paused_months_and_prorates_the_stub(): void
    {
        // Act: resumed on Tuesday 15 June 2027 after a pause; the stub runs 16 of 30 days
        $months = $this->resolver()->projectMonths(
            ContractSchedule::Monthly,
            self::bounds('2027-03-01', '2027-03-31'),
            null,
            self::date('2027-06-15'),
            40 * self::HOUR,
            '2027-07-01',
        );

        // Assert: 40 h x 16 / 30 = 21.33 h, to the nearest half hour 21.5 h
        $this->assertSame(['2027-06-01' => 77400, '2027-07-01' => 40 * self::HOUR], $months);
    }

    public function test_months_before_the_next_period_give_nothing(): void
    {
        // Act
        $months = $this->resolver()->projectMonths(
            ContractSchedule::Monthly,
            self::bounds('2027-03-01', '2027-03-31'),
            null,
            null,
            40 * self::HOUR,
            '2027-03-01',
        );

        // Assert
        $this->assertSame([], $months);
    }

    public function test_projection_is_bounded(): void
    {
        // Act
        $months = $this->resolver()->projectMonths(
            ContractSchedule::Monthly,
            self::bounds('2027-01-01', '2027-01-31'),
            null,
            null,
            40 * self::HOUR,
            '2099-12-01',
        );

        // Assert: 120 periods, February 2027 to January 2037
        $this->assertCount(PlannedHoursResolver::MAX_PROJECTED_PERIODS, $months);
        $this->assertSame(120, PlannedHoursResolver::MAX_PROJECTED_PERIODS);
        $this->assertSame('2037-01-01', array_key_last($months));
    }
}
