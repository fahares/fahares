<?php

namespace App\Support;

/**
 * A copy's shelfmark as a page shows it (backlog item 197): the double number of a library in config('shelfmarks.pairs')
 * laid out right to left (Bidi::pair), and the digits of the page's language. Only what a reader sees changes: the
 * stored shelfmark, addresses, index fields, keys and exports keep the value as it is.
 */
class ShownShelfmark
{
    /** With the page's digits, for a template's `{{ }}` */
    public static function of(?string $shelfmark, ?string $library = null, ?string $city = null): ?string
    {
        return $shelfmark === null ? null : Num::digits(self::text($shelfmark, $library, $city));
    }

    /** With its own digits, where the text is processed further (a search result's highlight) */
    public static function text(?string $shelfmark, ?string $library = null, ?string $city = null): ?string
    {
        return self::pairs($library, $city) ? Bidi::pair($shelfmark) : $shelfmark;
    }

    /** Whether the library writes its shelfmarks as a pair of numbers, its own first */
    public static function pairs(?string $library, ?string $city): bool
    {
        if ($library === null || $library === '') {
            return false;
        }
        $norm = fn (?string $s) => trim(strtr((string) $s, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک']));
        foreach (config('shelfmarks.pairs', []) as [$pairCity, $pairName]) {
            if ($norm($library) === $pairName && ($city === null || $norm($city) === $pairCity)) {
                return true;
            }
        }

        return false;
    }
}
