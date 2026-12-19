<?php

namespace App\Support;

/**
 * A title as an Arabic page shows it (step 14.738, backlog item 138): the Persian «ک» and «ی» of an Arabic title
 * typed on a Persian keyboard become «ك» and «ي», so «الکافی» reads «الكافي». It is a change of letters, not a
 * translation, and only of what is shown: the title itself, addresses, index fields and exports keep their letters.
 *
 * A title with a Persian letter or a half-space is a Persian title and stays as it is. A last «ی» becomes «ى» in the
 * words Arabic writes with it («موسى», «الكبرى», «إلى»), and in «علی», which is «علي» or «على» by its place in the
 * sentence: the dotless letter reads as both.
 */
class ArabicSpelling
{
    /** Words whose last letter is the alif maqsura, without the article or a joined particle */
    private const MAQSURA = [
        'الی', 'علی', 'حتی', 'متی', 'بلی', 'لدی', 'سوی', 'موسی', 'عیسی', 'یحیی', 'مصطفی', 'مرتضی', 'مجتبی', 'مرتجی',
        'کبری', 'صغری', 'وسطی', 'عظمی', 'حسنی', 'مثلی', 'فضلی', 'وثقی', 'اولی', 'اخری', 'فتوی', 'تقوی', 'دعوی', 'شکوی',
        'نجوی', 'بلوی', 'هدی', 'معنی', 'مبنی', 'مثنی', 'مقتضی', 'منتهی', 'مستقصی', 'ملتقی', 'منتقی', 'مصفی', 'مزکی',
        'مسمی', 'معلی', 'اعلی', 'ادنی', 'اقصی', 'اسمی', 'اوفی', 'ابهی', 'اسنی', 'ازکی', 'اقوی', 'ذکری', 'بشری', 'سلوی',
        'لیلی', 'سلمی', 'قری', 'وری', 'ثری', 'ضحی', 'صدی', 'ندی', 'فتی', 'مدی', 'منی', 'حمی', 'مرعی', 'مسعی', 'مجری',
        'مرمی', 'مأوی', 'مثوی', 'مستوی', 'محتوی', 'مجتنی', 'مستصفی', 'مستشفی', 'متوفی', 'مصلی', 'مولی', 'تعالی',
        'صلی', 'اوصی', 'انتهی', 'اقتضی', 'مضی', 'قضی', 'رمی', 'جری', 'یعلی',
    ];

    public static function shown(?string $text, ?string $locale = null): ?string
    {
        if ($text === null || ($locale ?? app()->getLocale()) !== 'ar' || ! preg_match('/[کی]/u', $text)
            || preg_match('/[پچژگ\x{200C}]/u', $text)) {
            return $text;
        }

        return preg_replace_callback('/[\p{Arabic}\p{M}]+/u', function ($m) {
            $word = str_replace('ک', 'ك', $m[0]);
            if (! preg_match('/ی(\p{M}*)$/u', $word, $end)) {
                return str_replace('ی', 'ي', $word);
            }
            $body = mb_substr($word, 0, mb_strlen($word) - mb_strlen($end[0]));

            return str_replace('ی', 'ي', $body) . (self::maqsura($m[0]) ? 'ى' : 'ي') . $end[1];
        }, $text);
    }

    private static function maqsura(string $word): bool
    {
        $word = preg_replace('/\p{M}+/u', '', strtr($word, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ي' => 'ی', 'ك' => 'ک']));
        for ($i = 0; $i < 4; $i++) {
            if (in_array($word, self::MAQSURA, true)) {
                return true;
            }
            if (preg_match('/^(ال|لل|[وفبلک])(.{3,})$/u', $word, $m)) {
                $word = $m[2];
            } else {
                break;
            }
        }

        return false;
    }
}
