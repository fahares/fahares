<?php

namespace App\Helpers;

class TextNormalizer
{
    /**
     * Normalize Arabic/Persian text for unified search and indexing.
     *
     * @param string|null $text
     * @return string
     */
    public static function normalize(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        // 0. Invisible direction marks (LRM, RLM, ALM, embeddings, overrides, isolates) and the BOM: a text pasted
        // from a right-to-left editor often starts with one, and the engine then finds nothing («‫دیوان»)
        $text = preg_replace('/[\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text);

        // 1. Unified character replacements
        $text = str_replace(
            [
                'ك', // Arabic Kaf -> Persian Keheh
                'ي', // Arabic Yeh with two dots -> Persian Yeh
                'ى', // Alef Maqsura -> Persian Yeh
                'ئ', // Yeh with Hamza -> Persian Yeh
                'أ', // Alef with Hamza Above -> Plain Alef
                'إ', // Alef with Hamza Below -> Plain Alef
                'آ', // Alef with Madda -> Plain Alef
                'ٱ', // Alef Wasla -> Plain Alef
                'ؤ', // Waw with Hamza -> Plain Waw
                'ة', // Teh Marbuta -> Heh
                'ۃ', // Teh Marbuta Goal (Urdu and Ottoman prints, «غایۃ») -> Heh (step 14.534)
                'ہ', // Heh Goal (Urdu) -> Heh
                'ۂ', // Heh Goal with Hamza -> Heh
                'ھ', // Heh Doachashmee (Urdu) -> Heh
                'ٰ', // Superscript Alef -> Plain Alef
                'ۥ', // Small Waw
                'ۦ', // Small Yeh
                'ـ', // Kashida / Tatweel -> Remove
                "\u{200c}", // ZWNJ -> Space
                "\u{200d}", // ZWJ -> Remove
                "\u{00a0}", // NBSP -> Space
                "\u{fe8e}", // Arabic Letter Alef Isolated
                "\u{fe8d}", // Arabic Letter Alef Final
            ],
            [
                'ک',
                'ی',
                'ی',
                'ی',
                'ا',
                'ا',
                'ا',
                'ا',
                'و',
                'ه',
                'ه',
                'ه',
                'ه',
                'ه',
                'ا',
                '',
                '',
                '',
                ' ',
                '',
                ' ',
                'ا',
                'ا',
            ],
            $text
        );

        // 2. Remove Arabic diacritics / tashkeel & tanwin (َ ِ ُ ً ٍ ٌ ّ ْ ٔ ٓ) and standalone hamza (ء)
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0621}]/u', '', $text);

        // 3. Persian and Arabic digits to Latin: shelfmarks and dates are stored with Latin digits, and a
        // Persian keyboard types Persian ones (backlog item 83)
        $text = strtr($text, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        // 4. Collapse multiple whitespace and trim
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Expand text for indexing to include variants for words originally with ة (Teh Marbuta)
     * e.g. "بهجة" produces "بهجه" and also attaches "بهجت"; and each word with the Arabic article
     * once more without it, so «کافی» finds «الکافی» (backlog item 83).
     *
     * @param string|null $text
     * @return string
     */
    public static function expandVariants(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $normalized = self::normalize($text);
        if ($normalized === '') {
            return '';
        }

        // Detect words in original text ending with ة, and generate their "ت" counterpart
        $words = preg_split('/\s+/u', $text);
        $tVariants = [];

        foreach ($words as $word) {
            $cleanWord = preg_replace('/[^\p{Arabic}\p{L}]/u', '', $word);
            if ($cleanWord === '') {
                continue;
            }

            if (mb_substr($cleanWord, -1) === 'ة') {
                $base = mb_substr($cleanWord, 0, -1);
                $normBase = self::normalize($base);
                if (mb_strlen($normBase) >= 2) {
                    $tVariants[] = $normBase . 'ت';
                }
            }
        }

        // A word with the article gets its bare form just before it, not at the end, so the search ranks «کافی»
        // in «الکافی» like a title's first word. At least three letters after the article: «الشفا» gives «شفا»,
        // «الله» and «الی» stay as they are.
        $normalized = preg_replace_callback('/(?<![\p{L}])ال(\p{L}{3,})/u', fn ($m) => $m[1] . ' ' . $m[0], $normalized);

        if (!empty($tVariants)) {
            $tVariants = array_unique($tVariants);
            return $normalized . ' ' . implode(' ', $tVariants);
        }

        return $normalized;
    }

    /**
     * A title for the index: normalized as written, then whole again without the Arabic article and with «ة» as «ت»,
     * each form a value of its own. «نهج البلاغة» gives «نهج البلاغه», «نهج بلاغه», «نهج البلاغت» and «نهج بلاغت»:
     * «کافی» still finds «الکافی», and the words of every form stay side by side (backlog item 93; expandVariants
     * put the bare word between them, so «نهج» was no longer beside «البلاغه»).
     *
     * @param string|null $text
     * @return string[]
     */
    public static function titleForms(?string $text): array
    {
        $normalized = self::normalize($text);
        if ($normalized === '') {
            return [];
        }

        // «ة» at the end of a word, kept apart from «ه» by normalizing it as «ت»
        $withT = self::normalize(preg_replace('/(?<=\p{L}{2})ة(?!\p{L})/u', 'ت', $text));
        // At least three letters after the article: «الشفا» gives «شفا», «الله» and «الی» stay as they are
        $bare = fn (string $s) => preg_replace('/(?<![\p{L}])ال(\p{L}{3,})/u', '$1', $s);

        return array_values(array_unique([$normalized, $bare($normalized), $withT, $bare($withT)]));
    }
}
