<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Closing\MissingHours;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Missing hours are available minus logged, never below zero, and unknown (never zero) without a working
 * week (D-06, P-01).
 */
#[CoversClass(MissingHours::class)]
class MissingHoursTest extends TestCase
{
    private const int HOUR = 3600;

    /**
     * @return array<string, array{0: int|null, 1: int, 2: int|null}>
     */
    public static function figures(): array
    {
        return [
            'no working week' => [null, 5 * self::HOUR, null],
            'no working week and nothing logged' => [null, 0, null],
            'less than available' => [160 * self::HOUR, 152 * self::HOUR, 8 * self::HOUR],
            'more than available' => [160 * self::HOUR, 170 * self::HOUR, 0],
            'exactly available' => [160 * self::HOUR, 160 * self::HOUR, 0],
            'nothing available, nothing logged' => [0, 0, 0],
        ];
    }

    #[DataProvider('figures')]
    public function test_missing_hours_are_available_minus_logged_never_below_zero(?int $available, int $logged, ?int $expected): void
    {
        $this->assertSame($expected, MissingHours::seconds($available, $logged));
    }
}
