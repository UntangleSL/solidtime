<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Allocation\AllocationRules;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The over-allocation decision of one cell (D-04, D-12): keeping or lowering is always allowed, a new or
 * raised value must fit the person's available hours next to their other allocations, null availability
 * counts as 0, and the free-hours ceiling is floored to the 30-minute input step. Proven without a database.
 */
#[CoversClass(AllocationRules::class)]
class AllocationRulesTest extends TestCase
{
    private const int HOUR = 3600;

    /**
     * @return array<string, array{0: int, 1: int, 2: int|null, 3: int, 4: bool, 5: int}>
     */
    public static function cases(): array
    {
        // existing, new, available, elsewhere => allowed, ceiling
        return [
            'new cell that fits' => [0, 40 * self::HOUR, 120 * self::HOUR, 60 * self::HOUR, true, 60 * self::HOUR],
            'new cell that does not fit' => [0, 80 * self::HOUR, 120 * self::HOUR, 60 * self::HOUR, false, 60 * self::HOUR],
            'exact fit' => [0, 60 * self::HOUR, 120 * self::HOUR, 60 * self::HOUR, true, 60 * self::HOUR],
            'one second over' => [0, 60 * self::HOUR + 1, 120 * self::HOUR, 60 * self::HOUR, false, 60 * self::HOUR],
            'raise in a month already over' => [20 * self::HOUR, 30 * self::HOUR, 100 * self::HOUR, 95 * self::HOUR, false, 5 * self::HOUR],
            'lower in a month already over' => [30 * self::HOUR, 20 * self::HOUR, 100 * self::HOUR, 95 * self::HOUR, true, 5 * self::HOUR],
            'unchanged in a month already over' => [30 * self::HOUR, 30 * self::HOUR, 100 * self::HOUR, 95 * self::HOUR, true, 5 * self::HOUR],
            'no working week: new hour rejected' => [0, 1 * self::HOUR, null, 0, false, 0],
            'no working week: lowering allowed' => [10 * self::HOUR, 5 * self::HOUR, null, 0, true, 0],
            'no working week: removing allowed' => [10 * self::HOUR, 0, null, 20 * self::HOUR, true, 0],
            'ceiling floored to the half hour' => [0, 545400, 545904, 0, true, 545400],
            'exact seconds compared, not the floored ceiling' => [0, 545904, 545904, 0, true, 545400],
            'negative free hours give ceiling 0' => [0, 1 * self::HOUR, 100 * self::HOUR, 120 * self::HOUR, false, 0],
        ];
    }

    #[DataProvider('cases')]
    public function test_decide(int $existing, int $new, ?int $available, int $elsewhere, bool $allowed, int $ceiling): void
    {
        // Act
        $decision = AllocationRules::decide($existing, $new, $available, $elsewhere);

        // Assert
        $this->assertSame(['allowed' => $allowed, 'ceiling_seconds' => $ceiling], $decision);
    }

    /**
     * People without minimum hours (O-02, O-03) have no ceiling; without the mark nothing changes.
     */
    public function test_a_month_without_minimum_has_no_ceiling(): void
    {
        // Assert
        $this->assertTrue(AllocationRules::decide(0, 200 * self::HOUR, null, 0, true)['allowed']);
        $this->assertFalse(AllocationRules::decide(0, 200 * self::HOUR, null, 0)['allowed']);
        // A mixed month: 80 h on its ordinary days
        $this->assertTrue(AllocationRules::decide(0, 200 * self::HOUR, 80 * self::HOUR, 0, true)['allowed']);
        $this->assertFalse(AllocationRules::decide(0, 200 * self::HOUR, 80 * self::HOUR, 0, false)['allowed']);
        $this->assertTrue(AllocationRules::decide(10 * self::HOUR, 60 * self::HOUR, null, 300 * self::HOUR, true)['allowed']);
    }

    public function test_ceiling(): void
    {
        // Assert
        $this->assertSame(545400, AllocationRules::ceiling(545904, 0));
        $this->assertSame(60 * self::HOUR, AllocationRules::ceiling(120 * self::HOUR, 60 * self::HOUR));
        $this->assertSame(1800, AllocationRules::ceiling(3599, 0));
        $this->assertSame(0, AllocationRules::ceiling(1799, 0));
        $this->assertSame(0, AllocationRules::ceiling(null, 0));
        $this->assertSame(0, AllocationRules::ceiling(10 * self::HOUR, 11 * self::HOUR));
    }
}
