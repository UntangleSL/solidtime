<?php

declare(strict_types=1);

namespace App\Profitability\Reminders;

use App\Profitability\Closing\ClosingCalendar;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The dates behind the reminders, as pure arithmetic on local calendar days (Y-m-d): no database, no clock.
 */
final class ReminderDates
{
    /** The closing email goes out this many days before the last day to change the month (R-05). */
    public const int CLOSING_NOTICE_DAYS = 2;

    /**
     * Monday and Sunday of the week before the one of $today.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function lastWeek(string $today): array
    {
        $day = self::date($today);
        $monday = $day->subDays($day->dayOfWeekIso - 1 + 7);

        return [$monday, $monday->addDays(6)];
    }

    public static function isMonday(string $today): bool
    {
        return self::date($today)->isMonday();
    }

    /**
     * The ended month whose closing email goes out today, or null. Never before the month has ended.
     */
    public static function monthClosingSoon(ClosingCalendar $calendar, string $today): ?string
    {
        foreach ($calendar->endedMonthsInPlay(substr($today, 0, 7).'-01', $today) as $month) {
            $notice = max(
                self::date($calendar->closesOn($month))->subDays(self::CLOSING_NOTICE_DAYS)->format('Y-m-d'),
                self::date($month)->addMonthNoOverflow()->format('Y-m-d'),
            );
            if ($notice === $today) {
                return $month;
            }
        }

        return null;
    }

    public static function daysUntil(string $today, string $date): int
    {
        return (int) self::date($today)->diffInDays(self::date($date), false);
    }

    public static function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC')
            ?: throw new InvalidArgumentException('Invalid date.');
    }
}
