<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Closing\SplitPlan;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which end of an entry is split off (P-06): the tail, else the head, else nothing, so that both pieces
 * stay in the local month of the old start and cover exactly the old time.
 */
#[CoversClass(SplitPlan::class)]
class SplitPlanTest extends TestCase
{
    private const int HOUR = 3600;

    private const string MADRID = 'Europe/Madrid';

    public function test_the_tail_moves(): void
    {
        $this->assertSplit(
            '2027-01-11 09:00',
            '2027-01-11 17:00',
            2 * self::HOUR,
            ['2027-01-11 09:00', '2027-01-11 15:00'],
            ['2027-01-11 15:00', '2027-01-11 17:00'],
        );
    }

    /**
     * Times are Madrid wall-clock times: start, end, seconds that move, the kept piece, the moved piece.
     *
     * @return array<string, array{0: string, 1: string, 2: int, 3: array{0: string, 1: string}, 4: array{0: string, 1: string}}>
     */
    public static function splitsAtTheEndOfAMonth(): array
    {
        return [
            'the tail would start in February: the head moves' => [
                '2027-01-31 20:00', '2027-02-01 04:00', 2 * self::HOUR,
                ['2027-01-31 22:00', '2027-02-01 04:00'], ['2027-01-31 20:00', '2027-01-31 22:00'],
            ],
            'a tail that still starts in January moves' => [
                '2027-01-31 20:00', '2027-02-01 04:00', 6 * self::HOUR,
                ['2027-01-31 20:00', '2027-01-31 22:00'], ['2027-01-31 22:00', '2027-02-01 04:00'],
            ],
            'a tail that would start at midnight is February' => [
                '2027-01-31 22:00', '2027-02-01 01:00', self::HOUR,
                ['2027-01-31 23:00', '2027-02-01 01:00'], ['2027-01-31 22:00', '2027-01-31 23:00'],
            ],
            'summer time, the end of July' => [
                '2027-07-31 22:00', '2027-08-01 03:00', self::HOUR,
                ['2027-07-31 23:00', '2027-08-01 03:00'], ['2027-07-31 22:00', '2027-07-31 23:00'],
            ],
        ];
    }

    /**
     * @param  array{0: string, 1: string}  $kept
     * @param  array{0: string, 1: string}  $moved
     */
    #[DataProvider('splitsAtTheEndOfAMonth')]
    public function test_both_pieces_start_in_the_month_of_the_old_start(string $start, string $end, int $seconds, array $kept, array $moved): void
    {
        $this->assertSplit($start, $end, $seconds, $kept, $moved);
    }

    public function test_no_split_when_both_ends_would_reach_the_next_month(): void
    {
        $this->assertNull(SplitPlan::for(
            self::madrid('2027-01-31 23:00'),
            self::madrid('2027-02-01 04:00'),
            2 * self::HOUR,
            self::MADRID,
        ));
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function notAPart(): array
    {
        return [
            'nothing' => [0],
            'the whole entry' => [8 * self::HOUR],
            'more than the entry' => [9 * self::HOUR],
        ];
    }

    #[DataProvider('notAPart')]
    public function test_only_part_of_an_entry_can_be_split_off(int $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);

        SplitPlan::for(self::madrid('2027-01-11 09:00'), self::madrid('2027-01-11 17:00'), $seconds, self::MADRID);
    }

    private static function madrid(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, self::MADRID)->utc();
    }

    /**
     * @param  array{0: string, 1: string}  $kept
     * @param  array{0: string, 1: string}  $moved
     */
    private function assertSplit(string $start, string $end, int $seconds, array $kept, array $moved): void
    {
        $plan = SplitPlan::for(self::madrid($start), self::madrid($end), $seconds, self::MADRID);
        $this->assertNotNull($plan);
        $wall = static fn (CarbonImmutable $moment): string => $moment->setTimezone(self::MADRID)->format('Y-m-d H:i');

        $this->assertSame($kept, [$wall($plan->keptStart), $wall($plan->keptEnd)]);
        $this->assertSame($moved, [$wall($plan->movedStart), $wall($plan->movedEnd)]);
        $this->assertSame($seconds, $plan->movedEnd->getTimestamp() - $plan->movedStart->getTimestamp());
    }
}
