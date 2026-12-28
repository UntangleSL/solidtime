<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use Carbon\CarbonImmutable;

/**
 * How months, dates and hours read inside the closing copy, in the app locale. Pure formatters, called
 * by whatever fills a closing message on the server (the refused-save exception and the closing
 * endpoints).
 */
final class ClosingCopy
{
    /**
     * "Jan 2027" for 2027-01-01.
     */
    public static function month(string $month): string
    {
        return self::formatted($month, 'M Y');
    }

    /**
     * "7 Feb 2027" for 2027-02-07.
     */
    public static function date(string $date): string
    {
        return self::formatted($date, 'j M Y');
    }

    /**
     * Hours as the other profitability copy shows them: "8 h", "12.5 h".
     */
    public static function hours(int $seconds): string
    {
        $formatted = number_format($seconds / 3600, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.').' h';
    }

    /**
     * A translated string by its full key (for example profitability.closing.errors.closed); the key
     * itself when it does not resolve to a string.
     *
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        $value = __($key, $replace);

        return is_string($value) ? $value : $key;
    }

    private static function formatted(string $value, string $format): string
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
        if ($date === null) {
            return $value;
        }

        $localized = $date->locale(app()->getLocale());

        return $localized instanceof CarbonImmutable ? $localized->translatedFormat($format) : $date->format($format);
    }
}
