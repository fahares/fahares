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
}
