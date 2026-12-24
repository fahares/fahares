<?php

namespace App\Support;

use App\Models\Manuscript;

/**
 * The verses a copy of the Qur'an holds, as Early Islamic Works lists them (metadata.islamicworks.quran, step 14.811):
 * ranges «2:265-3:4», «9:12», or whole suras «18», «1-2». Shown in the page's language; the record itself stays as it is.
 */
class QuranContents
{
    /** What a list of a kind leaves out, where the record has no note of its own. @i18n */
    private const KINDS = [
        'partial' => 'همۀ آیه‌های نسخه نیست؛ تنها برگ‌های بررسی‌شده را در بر دارد.',
        'bounds' => 'تنها آغاز و پایان متن است؛ افتادگی‌های میان آن ثبت نشده است.',
        'suras' => 'مأخذ تنها سوره‌ها را نام برده است، نه آیه‌ها را.',
        'approximate' => 'بازه‌ها تقریبی است.',
        'conservative' => 'کمینۀ آیه‌هایی است که از نسخه دانسته است.',
    ];

    /** The record's own notes, in the site's words. @i18n */
    private const NOTES = [
        'Contents of the folios as recorded there (upper text).' => 'از متن رویی برگ‌هاست؛ متن زیرین (پاک‌شده) در آن نیامده است.',
        'Only the pages described there are included.' => 'تنها صفحه‌هایی که مأخذ وصف کرده آمده است.',
        'Verses on the folios described in the literature; the manuscript may hold more.' => 'آیه‌های برگ‌هایی است که در پژوهش‌ها وصف شده؛ نسخه شاید آیه‌های بیشتری داشته باشد.',
        'First and last verse only; the gaps inside are not listed.' => 'تنها آیۀ نخست و پایانی است؛ افتادگی‌های میان آنها ثبت نشده است.',
        'Corpus Coranicum lists 3 folios but describes only two pages.' => 'Corpus Coranicum سه برگ برشمرده ولی تنها دو صفحه را وصف کرده است.',
        'Covers the 100 folios recorded there (Paris Arabe 328a–b, Marcel 18/1 and 18/3, Vatican Ar. 1605/1, KFQ 60); the other St Petersburg folios are not included.' => 'آیه‌های ۱۰۰ برگ ثبت‌شده است (پاریس Arabe 328a–b، Marcel 18/1 و 18/3، واتیکان Ar. 1605/1 و KFQ 60)؛ برگ‌های دیگر سن پترزبورگ در آن نیست.',
        'Covers Paris Arabe 330g, Marcel 16, Chester Beatty Is 1615 II and Manama 1611 mkh235; the six leaves sold at Rennes in 2011 are not included.' => 'آیه‌های Arabe 330g پاریس، Marcel 16، Is 1615 II چستربیتی و 1611 mkh235 منامه است؛ شش برگ فروخته‌شده در رن (۲۰۱۱) در آن نیست.',
        'Covers the 20 St Petersburg folios and the 3 Paris folios (Arabe 328 (d)).' => 'آیه‌های ۲۰ برگ سن پترزبورگ و ۳ برگ پاریس (Arabe 328 (d)) است.',
        'Marcel 15 is described there only as a whole, not page by page.' => 'مأخذ، Marcel 15 را یک‌جا وصف کرده است، نه صفحه به صفحه.',
        'The Cairo leaves are known from photographs of parts of pages.' => 'برگ‌های قاهره تنها از عکس بخش‌هایی از صفحه‌ها شناخته‌اند.',
        'From the 1905 facsimile of the Tashkent folios (353 folios), as listed by Corpus Coranicum; leaves kept elsewhere are not included.' => 'از چاپ عکسی ۱۹۰۵ برگ‌های تاشکند (۳۵۳ برگ) است؛ برگ‌هایی که جای دیگر نگهداری می‌شود در آن نیست.',
        'Counted from the opening to the end of sura 77 only: its last three leaves were supplied in 307 AH, and which verses they hold is not recorded.' => 'تنها تا پایان سورۀ ۷۷ است؛ سه برگ پایانی در سال ۳۰۷ق افزوده شده و آیه‌های آن ثبت نشده است.',
        'Known only from photographs of parts of pages.' => 'نسخه تنها از عکس بخش‌هایی از صفحه‌ها شناخته است.',
        'Near-complete; which verses fall on the 17 lost folios is not recorded.' => 'نسخه کمابیش کامل است؛ آیه‌های ۱۷ برگ گمشده ثبت نشده است.',
        'Outer limits only; there is a lacuna inside these limits.' => 'تنها آغاز و پایان متن است و میان آن افتادگی دارد.',
        'Contents of the published leaf only.' => 'تنها آیه‌های برگ منتشرشده است.',
        'Contents of the published page only.' => 'تنها آیه‌های صفحۀ منتشرشده است.',
        'Covers Marcel 17 and Birmingham Islamic Arabic 1572b; the Doha leaves are not included.' => 'آیه‌های Marcel 17 و Islamic Arabic 1572b بیرمنگام است؛ برگ‌های دوحه در آن نیست.',
        'Only the page shown on Grohmann\'s plate is included.' => 'تنها صفحه‌ای است که گرومان تصویرش را چاپ کرده است.',
        'Corpus Coranicum describes 463 pages; the full extent of the manuscript is not recorded.' => 'Corpus Coranicum ۴۶۳ صفحه را وصف کرده و حجم کامل نسخه ثبت نشده است.',
        'Corpus Coranicum reads only part of the text with certainty.' => 'Corpus Coranicum تنها بخشی از متن را با اطمینان خوانده است.',
        'Includes the Doha leaves (MIA Ms. 68, 69, 70, 699) and Houston TR:490-2007.' => 'آیه‌های برگ‌های دوحه (MIA Ms. 68، 69، 70، 699) و هیوستن (TR:490-2007) را هم در بر دارد.',
        'Corpus Coranicum\'s catalogue entry says the text runs on into sura 12; the folios it describes stop at Q 10:51.' => 'به گفتۀ Corpus Coranicum متن تا سورۀ ۱۲ می‌رسد، ولی برگ‌هایی که وصف کرده در آیۀ ۵۱ سورۀ ۱۰ پایان می‌یابد.',
        'Corpus Coranicum describes only two of its pages (Q 51:3–37 and 52:7–44).' => 'Corpus Coranicum تنها دو صفحۀ نسخه را وصف کرده است.',
        'Sura 114 is also present except for two verses; it is not counted here because the missing verses are not identified.' => 'سورۀ ۱۱۴ هم، جز دو آیه، در نسخه هست؛ چون آن دو آیه معلوم نیست در اینجا نیامده است.',
    ];

    private const OWN_SOURCES = 'the sources cited on this entry';

    /**
     * @return array{ranges: string[], whole: bool, verses: ?int, at_least: bool, note: ?string, dispersed: bool, source: ?string}|null
     */
    public static function of(Manuscript $manuscript): ?array
    {
        $record = $manuscript->metadata['islamicworks'] ?? null;
        $quran = is_array($record) ? ($record['quran'] ?? null) : null;
        $spans = array_values(array_filter(array_map(self::span(...), (array) ($quran['ranges'] ?? []))));
        if (! $spans) {
            return null;
        }
        // a record may add ranges at its end: here they stand in the order of the Qur'an
        usort($spans, fn ($a, $b) => [$a[0], $a[1] ?? 1] <=> [$b[0], $b[1] ?? 1]);
        $kind = $quran['precision'] ?? null;
        $source = trim((string) ($quran['source'] ?? ''));

        return [
            'ranges' => array_map(self::label(...), $spans),
            'whole' => $kind === 'exact' && self::verses($spans) === array_sum(Quran::AYAHS),
            // the number is told only where the list is of verses read on the leaves, not of the two ends of the text
            'verses' => in_array($kind, ['exact', 'partial', 'conservative'], true) ? self::verses($spans) : null,
            'at_least' => $kind !== 'exact',
            'note' => ($note = self::NOTES[$quran['note'] ?? ''] ?? self::KINDS[$kind] ?? null) ? __($note) : null,
            // the record is of the whole codex, and this copy is one of its parts
            'dispersed' => ($record['pieces'] ?? 1) > 1,
            'source' => match (true) {
                $source === '' => null,
                $source === self::OWN_SOURCES => 'Early Islamic Works',
                str_starts_with($source, 'Corpus Coranicum') => 'Corpus Coranicum',
                default => $source,
            },
        ];
    }

    /** @return array{0: int, 1: ?int, 2: int, 3: ?int}|null the first sura and verse and the last; no verse for a whole sura */
    private static function span(mixed $range): ?array
    {
        if (! is_string($range) || ! preg_match('/^(\d+)(?::(\d+))?(?:-(\d+)(?::(\d+))?)?$/', $range, $m, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        [$sura, $ayah] = [(int) $m[1], $m[2] === null ? null : (int) $m[2]];
        [$lastSura, $lastAyah] = $m[3] === null ? [$sura, $ayah] : [(int) $m[3], $m[4] === null ? null : (int) $m[4]];
        $known = fn (int $s, ?int $a) => isset(Quran::AYAHS[$s]) && ($a === null || ($a >= 1 && $a <= Quran::AYAHS[$s]));

        return $known($sura, $ayah) && $known($lastSura, $lastAyah) && [$sura, $ayah ?? 1] <= [$lastSura, $lastAyah ?? Quran::AYAHS[$lastSura]]
            ? [$sura, $ayah, $lastSura, $lastAyah] : null;
    }

    /** «بقره ۱۰ تا ۲۰», «بقره ۲۶۵ تا آل عمران ۴», «کهف»; a sura from its first verse to its last is named alone too. */
    private static function label(array $span): string
    {
        [$sura, $ayah, $lastSura, $lastAyah] = $span;
        if ($sura === $lastSura && ($ayah ?? 1) === 1 && ($lastAyah ?? Quran::AYAHS[$sura]) === Quran::AYAHS[$sura]) {
            return (string) Quran::sura($sura);
        }
        $from = trim(Quran::sura($sura) . ' ' . $ayah);
        $to = $sura === $lastSura ? (string) $lastAyah : trim(Quran::sura($lastSura) . ' ' . $lastAyah);

        return Num::digits($sura === $lastSura && $ayah === $lastAyah ? $from : __(':from تا :to', ['from' => $from, 'to' => $to]));
    }

    /** The verses in the ranges, one named twice counted once. */
    private static function verses(array $spans): int
    {
        $before = [];
        $sum = 0;
        foreach (Quran::AYAHS as $sura => $count) {
            $before[$sura] = $sum;
            $sum += $count;
        }
        $ends = array_map(fn ($s) => [$before[$s[0]] + ($s[1] ?? 1), $before[$s[2]] + ($s[3] ?? Quran::AYAHS[$s[2]])], $spans);
        sort($ends);
        $total = $reached = 0;
        foreach ($ends as [$first, $last]) {
            $total += max(0, $last - max($first, $reached + 1) + 1);
            $reached = max($reached, $last);
        }

        return $total;
    }
}
