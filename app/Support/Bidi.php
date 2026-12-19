<?php

namespace App\Support;

/**
 * Keeps a left-to-right code whole inside right-to-left text. A shelfmark such as «437(m)» printed bare in a Persian
 * sentence or a page title shows as «(m)437»: the closing parenthesis takes the sentence's direction. Wrapping it in
 * the Unicode isolates (LRI … PDI) keeps its order, where no element with its own `dir` can be used (a page title, a
 * plain-text note).
 */
class Bidi
{
    private const LRI = "\u{2066}";

    private const PDI = "\u{2069}";

    private const RLI = "\u{2067}";

    /** Two numbers joined by a dash, each starting with a digit and holding no space or dash: «6824/4-35/4», «980ض-6/70» */
    private const PAIR = '~^(\p{Nd}[^\s\-\x{2013}]*)(\s*[-\x{2013}]\s*)(\p{Nd}[^\s\-\x{2013}]*)$~u';

    /** A value with a Latin letter in it, isolated whole (a shelfmark in a page title or a meta description) */
    public static function isolate(?string $value): ?string
    {
        if ($value === null || ! preg_match('/[A-Za-z]/', $value) || str_contains($value, self::LRI)) {
            return $value;
        }

        return self::LRI . $value . self::PDI;
    }

    /**
     * The codes in a free text that end in a parenthesis with a Latin letter («437(m)», «Or. 12(b)», «MS 3/2(a)»)
     * isolated one by one; the rest of the text is left as it is.
     */
    public static function isolateCodes(?string $text): ?string
    {
        if ($text === null || ! preg_match('/[A-Za-z]/', $text)) {
            return $text;
        }

        return preg_replace('~(?<![\p{L}\p{N}\x{2066}])[\p{N}A-Za-z][\p{N}A-Za-z/.\-]*\([\p{N}A-Za-z]+\)~u', self::LRI . '$0' . self::PDI, $text);
    }

    /**
     * A double number laid out right to left, each of its numbers left to right (backlog item 197). Golpayegani's
     * «6824/4-35/4» is its shelfmark «6824/4» and a second number «35/4»: bare, or in a `dir="ltr"` span, the whole
     * string is one left-to-right run of digits and the main number reads last on a right-to-left page. Wrapped as
     * RLI (LRI 6824/4 PDI - LRI 35/4 PDI) PDI, the first number stands on the right in any surrounding direction, as
     * the printed catalogue sets it. Any other value is returned as it is.
     */
    public static function pair(?string $value): ?string
    {
        if ($value === null || str_contains($value, self::RLI) || ! preg_match(self::PAIR, trim($value), $m)) {
            return $value;
        }

        return self::RLI . self::LRI . $m[1] . self::PDI . $m[2] . self::LRI . $m[3] . self::PDI . self::PDI;
    }
}
