<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

/**
 * The missing hours of one person's month (D-06, P-01): the time they did not report. It is a calculated
 * figure, never a time entry. Pure; called by whatever shows missing hours.
 */
final class MissingHours
{
    /**
     * Available minus logged, never below zero; null (never 0) when the available hours are unknown
     * because the person has no working week.
     */
    public static function seconds(?int $availableSeconds, int $loggedSeconds): ?int
    {
        return $availableSeconds === null ? null : max(0, $availableSeconds - $loggedSeconds);
    }
}
