<?php

namespace App\Support;

/**
 * Numbers as the page's language shows them (config/locales.php, backlog item 138): «۱۲٬۳۴۵» in Persian, «١٢٬٣٤٥» in
 * Arabic. Only for what a reader sees. A key, an index field, stored data or a command's output takes Fa, which is
 * Persian whatever the page's language: Fa::digits also makes the keys shelfmarks are looked up by.
 */
class Num
{
    private const SETS = [
        'persian' => ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'],
        'arabic-indic' => ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
        'latin' => ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
    ];

    /** @var array<string, array<string, string>> */
    private static array $maps = [];

    /** Every digit of the text, whichever of the three shapes it has, in the shape of the language */
    public static function digits(string|int|null $text, ?string $locale = null): string
    {
        $set = Locales::get($locale)['digits'] ?? 'persian';
        if (! isset(self::$maps[$set])) {
            $map = [];
            foreach (self::SETS as $name => $digits) {
                if ($name !== $set) {
                    $map += array_combine($digits, self::SETS[$set]);
                }
            }
            self::$maps[$set] = $map;
        }

        return strtr((string) $text, self::$maps[$set]);
    }

    /** Thousands grouped with the language's separator */
    public static function num(int|float|null $n, ?string $locale = null): string
    {
        return self::digits(str_replace(',', Locales::get($locale)['thousands'] ?? '٬', number_format((float) $n)), $locale);
    }

    /** Rounded down for running text: 71516 → «۷۱ هزار». Below 10,000 the exact number is shown. */
    public static function approx(int $n, ?string $locale = null): string
    {
        if ($n < 10000) {
            return self::num($n, $locale);
        }

        return __('num.thousands', ['n' => self::digits((string) intdiv($n, 1000), $locale)], $locale);
    }
}
