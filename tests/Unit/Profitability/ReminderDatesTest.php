<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\MonthState;
use App\Profitability\Reminders\ReminderDates;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCase;

#[CoversClass(ReminderDates::class)]
#[UsesClass(ClosingCalendar::class)]
#[UsesClass(MonthState::class)]
class ReminderDatesTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function weeks(): array
    {
        return [
            'monday' => ['2027-03-08', '2027-03-01', '2027-03-07'],
            'sunday' => ['2027-03-14', '2027-03-01', '2027-03-07'],
            'over a year' => ['2027-01-06', '2026-12-28', '2027-01-03'],
            'over the change of hour' => ['2027-03-31', '2027-03-22', '2027-03-28'],
        ];
    }

    #[DataProvider('weeks')]
    public function test_last_week_is_the_monday_to_sunday_before_this_week(string $today, string $from, string $to): void
    {
        [$monday, $sunday] = ReminderDates::lastWeek($today);

        $this->assertSame([$from, $to], [$monday->format('Y-m-d'), $sunday->format('Y-m-d')]);
    }

    public function test_the_closing_notice_goes_out_only_two_days_before_the_last_day(): void
    {
        $calendar = new ClosingCalendar('2027-01-01', []);

        // February closes on 7 March
        $this->assertNull(ReminderDates::monthClosingSoon($calendar, '2027-03-04'));
        $this->assertSame('2027-02-01', ReminderDates::monthClosingSoon($calendar, '2027-03-05'));
        $this->assertNull(ReminderDates::monthClosingSoon($calendar, '2027-03-06'));
    }

    public function test_days_until_counts_calendar_days(): void
    {
        $this->assertSame(3, ReminderDates::daysUntil('2027-03-27', '2027-03-30'));
        $this->assertSame(0, ReminderDates::daysUntil('2027-03-27', '2027-03-27'));
        $this->assertSame(-1, ReminderDates::daysUntil('2027-03-27', '2027-03-26'));
    }
}
