<?php

namespace App\Support;

/**
 * The site's vocabulary in another language, by its Persian word (step 14.632, backlog item 138): the names of
 * cities, countries, dynasties and the like, which are strings in the data and not records, and the drafts of the
 * names of records (subjects, languages, scripts, libraries) until someone writes one in the panel. The words are in
 * lang/<language>/vocab.php, the Persian word => its translation; a word that is not there stays as it is.
 * The Persian value goes on in addresses and filters (`?city=قم`): only what is shown is translated.
 */
final class Vocab
{
    /** @var array<string, array<string, string>> */
    private static array $words = [];

    public static function has(?string $word, ?string $locale = null): bool
    {
        return filled($word) && isset(self::words($locale ?? app()->getLocale())[trim($word)]);
    }

    /** The word in the page's language; itself when the language has none, or is the default one. */
    public static function term(?string $word, ?string $locale = null): ?string
    {
        if (blank($word)) {
            return $word;
        }

        return self::words($locale ?? app()->getLocale())[trim($word)] ?? $word;
    }

    /**
     * The Persian word whose translation in $locale is $term, or null (step 14.689): a suggestion written on a page of
     * another language names a city or a country as that page shows it, and the record keeps the Persian word.
     */
    public static function word(?string $term, ?string $locale = null): ?string
    {
        if (blank($term)) {
            return null;
        }
        $found = array_search(trim($term), self::words($locale ?? app()->getLocale()), true);

        return $found === false ? null : (string) $found;
    }

    /** A list written in one string, «نسخ، نستعلیق»: each word of it in the page's language. */
    public static function terms(?string $list, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        if (blank($list) || $locale === config('locales.default')) {
            return $list;
        }

        return implode(__('، '), array_map(fn ($word) => self::term(trim($word), $locale), preg_split('/\s*[،,]\s*/u', trim($list))));
    }

    /** The language of what term() gives, for `lang` on a page of another language (App\Support\DataLang). */
    public static function language(?string $word, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return self::has($word, $locale) ? $locale : config('locales.default');
    }

    /** @return array<string, string> */
    public static function words(string $locale): array
    {
        if ($locale === config('locales.default')) {
            return [];
        }

        return self::$words[$locale] ??= is_file($path = lang_path($locale . '/vocab.php')) ? require $path : [];
    }
}
