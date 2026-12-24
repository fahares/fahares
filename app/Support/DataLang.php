<?php

namespace App\Support;

/**
 * The language of a piece of data on a page of another language (step 14.604, backlog item 138). Data is never
 * translated: a cataloguer's Persian text stays Persian on the Arabic page, and says so with `lang`, so that the font,
 * a screen reader and a search engine take it for what it is. The language is the source's (`sources.language`), not
 * a guess from the text. On a page of the text's own language nothing is printed.
 */
final class DataLang
{
    /** The languages a source may be in, for the panel's form. */
    public const LANGUAGES = ['fa' => 'فارسی', 'ar' => 'عربی', 'en' => 'انگلیسی', 'de' => 'آلمانی', 'tr' => 'ترکی', 'ur' => 'اردو', 'fr' => 'فرانسوی', 'ru' => 'روسی', 'bs' => 'بوسنیایی'];

    // @i18n
    private const LABELS = ['fa' => 'متن به فارسی', 'ar' => 'متن به عربی', 'en' => 'متن به انگلیسی', 'de' => 'متن به آلمانی',
        'tr' => 'متن به ترکی', 'ur' => 'متن به اردو', 'fr' => 'متن به فرانسوی', 'ru' => 'متن به روسی', 'bs' => 'متن به بوسنیایی'];

    public static function differs(?string $language): bool
    {
        return filled($language) && $language !== app()->getLocale();
    }

    /** The attribute for the element that holds the text, with its leading space; empty on a page of that language. */
    public static function attr(?string $language): string
    {
        return self::differs($language) ? ' lang="' . e($language) . '"' : '';
    }

    /** The languages written left to right */
    private const LTR = ['en', 'de', 'tr', 'fr', 'ru'];

    /**
     * The attributes for a piece of data that may be in a language of the other direction: `lang`, and `dir` for one
     * written left to right (a note of vHMML or Fihrist in English, step 14.655), with its leading space.
     */
    public static function attrs(?string $language): string
    {
        return self::attr($language) . (self::ltr($language) ? ' dir="ltr"' : '');
    }

    /** Whether the language is written left to right: its text keeps its own digits */
    public static function ltr(?string $language): bool
    {
        return in_array($language, self::LTR, true);
    }

    /**
     * The note beside a section's heading, «النص بالفارسية»: for a language the page's readers are not taken to read
     * (`reads` in config/locales.php), so that the page does not look half translated.
     */
    public static function label(?string $language): ?string
    {
        if (! self::differs($language) || in_array($language, Locales::get()['reads'] ?? [], true)) {
            return null;
        }

        return isset(self::LABELS[$language]) ? __(self::LABELS[$language]) : null;
    }
}
