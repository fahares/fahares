<?php

namespace App\Support;

use Carbon\CarbonInterface;
use DateTimeInterface;
use IntlDateFormatter;

/**
 * The site's own dates (a post's day, when a note was written) as the page's language shows them: solar Hijri in
 * Persian (Jalali), Gregorian in Arabic, each with its language's digits and month names (config/locales.php,
 * backlog item 138). Used in Blade as @jdate($date) / @jdate($date, 'long') and @jago($date). The dates of the records
 * (a copy's date, a death year) are data and do not pass through here.
 */
class LocalDate
{
    /** The zone the site shows its own times in */
    public const TIMEZONE = Jalali::TIMEZONE;

    /** @var array<string, IntlDateFormatter> */
    private static array $formatters = [];

    /** A date in one of Jalali::FORMATS (or a raw ICU pattern); empty string for null */
    public static function format(?DateTimeInterface $date, string $format = 'date', ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        if ((Locales::get($locale)['calendar'] ?? 'persian') === 'persian') {
            return Jalali::format($date, $format);
        }
        if ($date === null) {
            return '';
        }
        $pattern = Jalali::FORMATS[$format] ?? $format;
        $formatter = self::$formatters[$locale . '|' . $pattern] ??= new IntlDateFormatter(
            $locale,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            Jalali::TIMEZONE,
            IntlDateFormatter::GREGORIAN,
            $pattern,
        );

        return Num::digits($formatter->format($date), $locale);
    }

    /** Relative time: «۳ ساعت پیش», «منذ ٣ ساعات» */
    public static function ago(?DateTimeInterface $date, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        if ((Locales::get($locale)['calendar'] ?? 'persian') === 'persian') {
            return Jalali::ago($date);
        }
        if ($date === null) {
            return '';
        }
        $carbon = $date instanceof CarbonInterface ? $date->copy() : \Illuminate\Support\Carbon::instance($date);

        return Num::digits($carbon->locale($locale)->diffForHumans(), $locale);
    }
}
