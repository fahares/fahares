<?php

namespace App\Sources\Extractors;

/**
 * Volumes 1 to 27 of the Marashi catalogue: the shelfmark in brackets heads the account, «(۵۳۱۰)», and a collected volume
 * goes on with «مجموعه :» and its treatises, «۱ ـ العصیر التمری … (فقه ـ عربی)». The description comes last, «نسخ ، …
 * عناوین شنگرف ، جلد تیماج», and ends in the leaves, «۳۱۵ گ ، ۲۶ س ، ۴۰ × ۲۰/۵ سم»; MarashiCatalogueExtractor hands them over.
 */
class MarashiHeadedCatalogueExtractor extends HeadedCopyCatalogueExtractor
{
    protected const HEAD = '/^[(«]\s*(\d[\d ]{0,6})\s*[)»]$/u';

    private const LEAVES = '/^\W*\d+\s*(?:گ|برگ)(?!\p{L})/u';

    protected const COPY = '/^(?:(?:این\s*(?:مجموعه|نسخه)\s*)?(?:به\s*|ب)?(?:خط\s*)?' . self::SCRIPTS . '(?!\p{L})|(?:هر\s*(?:دو|سه|چهار)\s*)?(?:کتاب(?:ها|های)?|رسال[هۀة](?:ها|های)?)\s*(?:اول|دوم|سوم|چهارم|پنجم|ششم|آخر|نخست)?.{0,80}?' . self::SCRIPTS . '(?!\p{L})|(?:نسخه|مجموعه)?\s*(?:ای)?\s*(?:چاپ|بخط|به\s*خط|بخطوط|خطوط))/u';

    /** Whether the volume is printed so. */
    public static function reads(array $pages): bool
    {
        return preg_match_all('/^[ \t]*\([ \t]*[۰-۹\d]{1,5}[ \t]*(?:\[؟\])?[ \t]*\)[ \t]*$/mu', implode("\n", $pages)) > 100;
    }

    /** @return list<array{0: int, 1: int}> every number in brackets on a line alone */
    protected static function bracketed(array $lines): array
    {
        $all = [];
        foreach ($lines as $i => $line) {
            if (preg_match(static::HEAD, $line['digits'], $m)) {
                $all[] = [$i, (int) str_replace(' ', '', $m[1])];
            }
        }

        return $all;
    }

    protected static function heads(array $lines): array
    {
        $all = self::bracketed($lines);

        return [self::repaired(self::growing($all), $all), []];
    }

    protected static function copies(array $lines): array
    {
        $copies = parent::copies($lines);
        // «(۷۷۲۴)» misprinted for ۷۶۲۴ is cited by Fankha as it is printed: the copy goes by both numbers
        [$heads] = self::heads($lines);
        $printed = array_column(self::bracketed($lines), 1, 0);
        foreach ($heads as [$i, $number]) {
            if ($printed[$i] !== $number) {
                $page = $lines[$i]['page'];
                foreach ($copies[$number] ?? [] as $copy) {
                    if ($copy['first'] === $page) {
                        $copies[$printed[$i]][] = $copy;
                    }
                }
            }
        }

        return $copies;
    }

    protected static function split(array $lines, int $from, int $to): int
    {
        // the last treatise has its account before the description, whose words an incipit may begin with too
        for ($start = $to - 1; $start >= $from && ! preg_match('/^(?:[اآ]غاز|انجام|پایان)\s*[\p{L}\s]{0,20}:/u', $lines[$start]['digits']); $start--);
        $split = parent::split($lines, max($from, $start), $to);
        if ($split < $to) {
            return $split;
        }
        for ($leaves = $to - 1; $leaves > $from && ! preg_match(self::LEAVES, $lines[$leaves]['digits']); $leaves--);
        if ($leaves <= $from) {
            return $to;
        }
        // no script is named: the line before the leaves, unless it closes a quotation or refers to another entry
        return $leaves - 1 > max($from, $start) && ! preg_match('/^(?:به\s*شمار|از\s*:)|».{0,3}$/u', $lines[$leaves - 1]['digits']) ? $leaves - 1 : $leaves;
    }
}
