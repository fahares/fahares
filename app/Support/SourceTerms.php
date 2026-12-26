<?php

namespace App\Support;

use App\Models\Source;

/**
 * What a source's page says of the book besides its title, in the page's language (step 14.778, backlog item 138):
 * the compiler, the publisher, the printing's label, and a volume's title. The drafts are in
 * lang/<language>/source-terms.php by the Persian value; only what is shown changes, and a value with no draft is
 * shown as it is. Citations to copy, exports, addresses and comparisons keep the stored value.
 */
final class SourceTerms
{
    /** What a volume's title counts, and its Arabic. */
    private const NOUNS = ['جلد' => 'المجلد', 'مجلد' => 'المجلد', 'دفتر' => 'الدفتر', 'بخش' => 'القسم'];

    private const ORDINALS = [
        'اول' => 'الأول', 'نخست' => 'الأول', 'یکم' => 'الأول', 'دوم' => 'الثاني', 'سوم' => 'الثالث', 'چهارم' => 'الرابع',
        'پنجم' => 'الخامس', 'ششم' => 'السادس', 'هفتم' => 'السابع', 'هشتم' => 'الثامن', 'نهم' => 'التاسع', 'دهم' => 'العاشر',
        'یازدهم' => 'الحادي عشر', 'دوازدهم' => 'الثاني عشر', 'سیزدهم' => 'الثالث عشر', 'چهاردهم' => 'الرابع عشر',
        'پانزدهم' => 'الخامس عشر', 'شانزدهم' => 'السادس عشر', 'هفدهم' => 'السابع عشر', 'هجدهم' => 'الثامن عشر',
        'هیجدهم' => 'الثامن عشر', 'هژدهم' => 'الثامن عشر', 'نوزدهم' => 'التاسع عشر', 'بیستم' => 'العشرون',
        'سی‌ام' => 'الثلاثون', 'سی ام' => 'الثلاثون', 'چهلم' => 'الأربعون', 'پنجاهم' => 'الخمسون',
        'شصتم' => 'الستون', 'هفتادم' => 'السبعون', 'هشتادم' => 'الثمانون', 'نودم' => 'التسعون', 'صدم' => 'المئة',
    ];

    /** «بیست و هشتم» is «الثامن والعشرون». */
    private const TENS = [
        'بیست' => 'العشرون', 'سی' => 'الثلاثون', 'چهل' => 'الأربعون', 'پنجاه' => 'الخمسون', 'شصت' => 'الستون', 'هفتاد' => 'السبعون',
        'هشتاد' => 'الثمانون', 'نود' => 'التسعون',
    ];

    /** @var array<string, array<string, array<string, string>>> */
    private static array $terms = [];

    /** The draft of a value in a group (`compiler`, `publisher`, `edition_label`, `volume`, `volume_head`, `part`), or null. */
    public static function of(string $group, ?string $value, ?string $locale = null): ?string
    {
        return blank($value) ? null : (self::terms($locale ?? app()->getLocale())[$group][trim($value)] ?? null);
    }

    /**
     * A volume's title as the page shows it: the book's title in the page's language (its translation, or its own
     * letters) and what follows it, «فهرس … - المجلد الثامن: الكتب العربية». A title the rules cannot read stays
     * as it is, whole.
     */
    public static function volumeTitle(?string $title, ?Source $source, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        if (blank($title) || $locale === config('locales.default') || ! isset(self::terms($locale)['volume'])) {
            return $title;
        }
        $bookTitle = $source ? ($source->title_translation ?? $source->shown_title) : null;
        if ($source && self::fold($title) === self::fold($source->title)) {
            return $bookTitle;
        }
        // «… - جلد اول: آ - ج», «… - دفتر 2», «… - 12», «… - الجزء الأول», «… - السنة 2، العدد 4 (9)»
        if (! preg_match('/^(.*?)\s*-\s*((?:جلد|دفتر|الجزء|السنة)\s.+|[0-9۰-۹]+(?:\/[0-9۰-۹]+)?)$/u', trim($title), $m)) {
            // the same book under a longer name, «… (قم - ایران)» of a source whose title stops at the dash
            return $source && $source->title_translation && str_starts_with(self::fold($title), self::fold($source->title)) ? $bookTitle : $title;
        }
        $head = $source && self::fold($m[1]) === self::fold($source->title) ? $bookTitle : self::of('volume_head', $m[1], $locale);
        $tail = self::tail($m[2], $locale);

        return $head === null || $tail === null ? $title : $head . ' - ' . $tail;
    }

    /**
     * The year of a printing as the page shows it: «۱۴۰۳ ق» as «۱۴۰۳ هـ», «پاییز ۱۳۸۸» as «خريف ۱۳۸۸», «بی‌تا» as
     * «د.ت». The digits are the caller's (Num::digits).
     */
    public static function year(?string $year, ?string $locale = null): ?string
    {
        if (blank($year) || ($locale ?? app()->getLocale()) !== 'ar') {
            return $year;
        }

        return strtr(preg_replace('/(?<=[0-9۰-۹])\s*ق$/u', ' هـ', trim($year)), [
            'بهار' => 'ربيع', 'تابستان' => 'صيف', 'پاییز' => 'خريف', 'زمستان' => 'شتاء', 'بی‌تا' => 'د.ت', Source::UNPUBLISHED => 'غير مطبوع',
        ]);
    }

    /** «جلد سوم - بخش دوم (مجلد پنجم): اخبار، اصول، فقه» in the page's language; null when a part of it has no draft. */
    private static function tail(string $tail, string $locale): ?string
    {
        if (preg_match('/^(?:الجزء|السنة)\s/u', $tail)) {
            return ArabicSpelling::shown($tail, $locale);
        }
        [$label, $about] = array_pad(array_map('trim', explode(':', $tail, 2)), 2, null);
        $label = self::counted($label);
        if ($about === null || $label === null) {
            return $label;
        }
        // «اخبار، بخش ۱»: the contents, then the part
        $part = preg_match('/^(.*?)،\s*(بخش\s+\S+)$/u', $about, $p) ? self::counted($p[2]) : null;
        $about = self::of('volume', $part !== null ? $p[1] : $about, $locale)
            // letters alone, «آ - ج»
            ?? (preg_match('/^\p{Arabic}\s*-\s*\p{Arabic}$/u', $about) ? strtr($about, ['ی' => 'ي', 'ک' => 'ك']) : null);

        return $about === null ? null : $label . ': ' . $about . ($part !== null ? '، ' . $part : '');
    }

    /** «جلد بیست و هشتم» as «المجلد الثامن والعشرون», a number as it is; null when a word of it is not known. */
    private static function counted(string $label): ?string
    {
        $ordinals = implode('|', array_map('preg_quote', array_keys(self::ORDINALS)));
        $pattern = '/(' . implode('|', array_keys(self::NOUNS)) . ')\s+((?:' . implode('|', array_keys(self::TENS)) . ')\s+و\s+(?:' . $ordinals . ')|'
            . $ordinals . '|[0-9۰-۹]+(?:\/[0-9۰-۹]+)?)(?![\p{L}\p{M}\x{200C}])/u';
        // a word left over, «جلد سوم مکرر»: the rules did not read it all
        if (preg_match('/\p{L}/u', str_replace('(قدیم)', '', preg_replace($pattern, '', $label)))) {
            return null;
        }

        return strtr(preg_replace_callback($pattern, function ($m) {
            if (preg_match('/^(\S+)\s+و\s+(.+)$/u', $m[2], $c)) {
                $number = (in_array($c[2], ['یکم', 'اول'], true) ? 'الحادي' : self::ORDINALS[$c[2]]) . ' و' . self::TENS[$c[1]];
            } else {
                $number = self::ORDINALS[$m[2]] ?? $m[2];
            }

            return self::NOUNS[$m[1]] . ' ' . $number;
        }, $label), ['(قدیم)' => '(القديم)']);
    }

    /** A title without what two spellings of it differ in: spaces, half-spaces, the two forms of «ی» and «ک». */
    private static function fold(?string $title): string
    {
        return preg_replace('/[\s\x{200C}]+/u', '', strtr((string) $title, ['ي' => 'ی', 'ك' => 'ک']));
    }

    /** @return array<string, array<string, string>> */
    private static function terms(string $locale): array
    {
        return self::$terms[$locale] ??= is_file($path = lang_path($locale . '/source-terms.php')) ? require $path : [];
    }
}
