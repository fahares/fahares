<?php

namespace App\Support;

/**
 * The short fields of a copy in the page's language (step 14.883): its binding, paper, quality of script, size,
 * extent, count of lines, and the date and place of copying as the cataloguer wrote them. These are phrases of a
 * small vocabulary («تیماج قهوه‌ای با عطف مشکی», «اوایل قرن 11»), so they are read word by word against a list of
 * terms, `lang/<language>/copy-terms.php`, and not sent to a translator: about a thousand words cover nearly every
 * record, and a reviewer reads one list instead of tens of thousands of phrases.
 *
 * A phrase is shown in the other language only when every word of it is in the list; one unknown word (a name, a
 * rare term) leaves the whole phrase as the cataloguer wrote it. Only what is shown changes: the stored value, the
 * search index, exports and the suggestion forms keep the cataloguer's words.
 */
class CopyTerms
{
    /** The fields, and the part of the list each reads before the words common to all */
    public const FIELDS = ['binding', 'paper', 'script_style', 'copy_date', 'dimensions', 'extent', 'lines'];

    /** Common words beside a place's name, in Arabic */
    private const PLACE_WORDS = [
        'مدرسه' => 'مدرسة', 'قریه' => 'قرية', 'قريه' => 'قرية', 'بلده' => 'بلدة', 'قصبه' => 'قصبة', 'قلعه' => 'قلعة',
        'محله' => 'محلة', 'شهر' => 'مدينة', 'روستای' => 'قرية', 'بندر' => 'ميناء', 'در' => 'في', 'از' => 'من', 'و' => 'و',
        'مسجد' => 'مسجد', 'جامع' => 'جامع', 'خانقاه' => 'خانقاه', 'ناحیه' => 'ناحية', 'ولایت' => 'ولاية', 'توابع' => 'توابع',
        'دارالسلطنه' => 'دار السلطنة', 'دارالخلافه' => 'دار الخلافة', 'دارالعلم' => 'دار العلم', 'دارالعباده' => 'دار العبادة',
        'دارالمؤمنین' => 'دار المؤمنين', 'دارالسلام' => 'دار السلام', 'دارالایمان' => 'دار الإيمان', 'نزدیک' => 'قرب',
    ];

    private const LETTERS = '\p{L}\p{M}\x{200C}';

    /** @var array<string, array<string, array<string, string>>> */
    private static array $lists = [];

    /** The phrase of this field as the page shows it; itself on a Persian page or when a word is not in the list */
    public static function shown(?string $value, string $field, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        if (blank($value) || $locale === config('locales.default')) {
            return $value;
        }

        return self::read($value, $field, $locale) ?? $value;
    }

    /** Whether the phrase is shown in the page's language (false: it stays as the cataloguer wrote it) */
    public static function reads(?string $value, string $field, ?string $locale = null): bool
    {
        $locale ??= app()->getLocale();

        return filled($value) && $locale !== config('locales.default') && self::read($value, $field, $locale) !== null;
    }

    /**
     * The place of copying: «قاهره، مصر (؟)» is read part by part against the site's vocabulary of places. A part
     * the vocabulary does not have keeps its name, in the letters of the page's language where it is an Arabic name.
     */
    public static function place(?string $value, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        if (blank($value) || $locale === config('locales.default')) {
            return $value;
        }
        if (Vocab::has($value, $locale)) {
            return Vocab::term($value, $locale);
        }
        $parts = preg_split('/(\s*[،,]\s*)/u', trim($value), -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $parts[$i] = __('، ', [], $locale);

                continue;
            }
            preg_match('/^(.*?)(\s*\(\s*؟\s*\))?$/us', $part, $m);
            $name = trim($m[1]);
            $parts[$i] = (Vocab::has($name, $locale) ? Vocab::term($name, $locale) : self::placeWords($name, $locale)) . ($m[2] ?? '');
        }

        return implode('', $parts);
    }

    /** A leaf with its side, «۳۴پ»: the side in the page's letters, «٣٤ب» (recto «أ», verso «ب»; step 14.862) */
    public static function folio(?string $leaf, ?string $locale = null): ?string
    {
        if (blank($leaf) || ($locale ?? app()->getLocale()) !== 'ar') {
            return $leaf;
        }

        return preg_replace_callback('/(?<=[0-9۰-۹٠-٩])\s*([رپ])(?![\p{L}])/u', fn ($m) => $m[1] === 'ر' ? 'أ' : 'ب', $leaf);
    }

    /** «یزد مدرسه شفیعیه»: the city by the vocabulary, the common words by PLACE_WORDS, a name in the page's letters */
    private static function placeWords(string $name, string $locale): string
    {
        $words = preg_split('/\s+/u', $name);
        if ($locale !== 'ar' || preg_match('/[پچژگ\x{200C}]/u', $name)) {
            return $name;
        }
        foreach ($words as $i => $word) {
            $words[$i] = self::PLACE_WORDS[$word] ?? (Vocab::has($word, $locale) ? Vocab::term($word, $locale) : ArabicSpelling::shown($word, $locale));
        }

        return implode(' ', $words);
    }

    private static function read(string $value, string $field, string $locale): ?string
    {
        $list = self::words($locale);
        $own = $list[$field] ?? [];
        $common = $list['common'] ?? [];
        if ($own === [] && $common === []) {
            return null;
        }
        // a whole value with its own wording («نوعی ترمه», «محتملاً قرن 12») stands above its words (step 14.922)
        if (isset($own[trim($value)])) {
            return $own[trim($value)];
        }
        // words and what stands between them, in turn: [gap, word, gap, word, …, gap]
        $tokens = preg_split('/([' . self::LETTERS . ']+)/u', trim($value), -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            if ($i % 2 === 0) {
                $out .= $tokens[$i];

                continue;
            }
            // a fixed expression of two or three words first («دولت آبادی»), then the word alone
            foreach ([2, 1, 0] as $more) {
                $last = $i + 2 * $more;
                if ($last >= $n) {
                    continue;
                }
                $phrase = implode('', array_slice($tokens, $i, 2 * $more + 1));
                if ($more > 0 && preg_match('/[^' . self::LETTERS . ' ]/u', $phrase)) {
                    continue;
                }
                // «قهوه ای» is «قهوه‌ای» written with a space
                $joined = $more === 1 ? str_replace(' ', "\u{200C}", $phrase) : $phrase;
                $term = $own[$phrase] ?? $common[$phrase] ?? $own[$joined] ?? $common[$joined]
                    ?? ($more === 0 && ! preg_match('/[\p{Arabic}]/u', $phrase) ? $phrase : null);
                if ($term !== null) {
                    $out .= $term;
                    $i = $last;

                    continue 2;
                }
            }

            return null;
        }

        // Arabic writes «و» joined to the word after it: «أسود و أحمر» is «أسود وأحمر»
        return $locale === 'ar' ? preg_replace('/(?<![\p{L}\p{M}])و\s+(?=\p{L})/u', 'و', $out) : $out;
    }

    /** @return array<string, array<string, string>> */
    private static function words(string $locale): array
    {
        if (! isset(self::$lists[$locale])) {
            $file = lang_path($locale . '/copy-terms.php');
            self::$lists[$locale] = is_file($file) ? require $file : [];
        }

        return self::$lists[$locale];
    }
}
