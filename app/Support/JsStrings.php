<?php

namespace App\Support;

/**
 * The interface text of the scripts (resources/js) in the page's language (step 14.622, backlog item 138). The scripts
 * ask with t('متن فارسی') (resources/js/i18n.js); the layout prints the translations of those keys as
 * window.faharesI18n on a page of another language, and nothing on a Persian page, where the key is the text.
 */
final class JsStrings
{
    /** @return array<int, string> the keys the scripts ask for */
    public static function keys(): array
    {
        $keys = [];
        foreach (glob(resource_path('js/*.js')) ?: [] as $file) {
            preg_match_all("/\bt\(\s*'((?:[^'\\\\]|\\\\.)*)'/u", file_get_contents($file), $m);
            foreach ($m[1] as $key) {
                $keys[] = str_replace("\\'", "'", $key);
            }
        }

        return array_values(array_unique($keys));
    }

    /** The locale whose digits the scripts show, for toLocaleString. */
    public static function locale(?string $locale = null): string
    {
        return ['persian' => 'fa-IR', 'arabic-indic' => 'ar-EG', 'latin' => 'en-US'][Locales::get($locale)['digits'] ?? 'persian'];
    }

    /** What the layout hands the scripts, or null on a page of the default language. */
    public static function table(): ?array
    {
        if (app()->getLocale() === config('locales.default')) {
            return null;
        }
        $table = [];
        foreach (self::keys() as $key) {
            $text = __($key);
            if ($text !== $key) {
                $table[$key] = $text;
            }
        }

        return ['locale' => self::locale(), 't' => $table];
    }
}
