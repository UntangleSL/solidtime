<?php

declare(strict_types=1);

namespace App\Profitability\Reminders;

use App\Profitability\Closing\ClosingCopy;

/**
 * Builds an item from its copy, `profitability.reminders.items.{kind}`.
 */
final class ReminderCopy
{
    /**
     * @param  array<string, string>  $replace
     * @param  int|null  $count  chooses the singular or plural title and fills :n
     */
    public static function make(string $kind, string $url, array $replace = [], ?int $count = null, string $detail = 'detail'): Reminder
    {
        $prefix = 'profitability.reminders.items.'.$kind.'.';

        return new Reminder(
            $kind,
            $count === null
                ? ClosingCopy::text($prefix.'title', $replace)
                : self::counted($prefix, $count, $replace),
            ClosingCopy::text($prefix.$detail, $replace),
            ClosingCopy::text($prefix.'action'),
            $url,
        );
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function counted(string $prefix, int $count, array $replace = []): string
    {
        return ClosingCopy::text($prefix.($count === 1 ? 'title_one' : 'title_many'), [...$replace, 'n' => (string) $count]);
    }
}
