<?php

namespace App\Sources\Extractors;

/**
 * The catalogue of the Senate library (Majlis no. 2), in the order of the shelfmarks: the number, alone in the first
 * volume and «۹۱۵، نسخ سدۀ ۱۳، …» in the second, the description of the copy closed by its accession number,
 * «(۱۴۲۹۰)», and then the work. The treatises of a collected volume are «۱- …».
 */
class SenateCatalogueExtractor extends LinedCatalogueExtractor
{
    private const NUMBER = '/^(?:\W*(\d{1,4})\W*|\W{0,3}(\d{3,4})\s*(?:' . self::DASH . '+)?\s*[،,.]?\s*(?=.*(?:نسخ|نستعلیق|شکسته|تعلیق|ثلث|اندازه|عنوان|مجلد|\d\s?گ))\D.*)$/u';

    /** «۱۵۰و۱۴۹»: one volume under two numbers. */
    private const TWO = '/^\W*(\d{1,4})\s*و\s*(\d{1,4})\W*$/u';

    private const ACCESSION = '/\(\s*\d{4,6}\s*\)\W*$/u';

    /** «شرف‌نامۀ منیری (فارسی - فرهنگ)». */
    private const TITLE = '/\([^()]*(?:عربی|فارسی|ترکی|اردو|فرانس|انگلیسی|کردی)[^()]*\)?/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        // «4/352/6» is treatise 6 of no. 352
        $mark = self::shelfmark(preg_replace('/^\s*[\d۰-۹]{1,2}\s*\/\s*(?=[\d۰-۹]{3,4}\s*\/)/u', '', $shelfmark));
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $copy = $copies[$mark['number']][0] ?? null;
        if (! $copy || $page < $copy['first'] || $page > $copy['last']) {
            return null;
        }
        [$from, $to] = $copy['entry'];
        $part = $mark['part'] !== null && $from < $to ? self::treatise($lines, $from, $to, $mark['part'], $hints) : null;
        if ($part) {
            [$from, $to] = $part;
        } elseif ($mark['part'] !== null && ! empty($hints['strict_part'])) {
            return null;
        }
        $entry = $from < $to ? self::join($lines, range($from, $to - 1)) : null;
        $description = self::join($lines, range($copy['copy'][0], $copy['copy'][1] - 1));
        $start = $part ? $lines[$from]['page'] : $copy['first'];
        $end = $part ? $lines[$to - 1]['page'] : $copy['last'];

        return [
            'entry_text' => $entry ?? $description,
            'copy_text' => $entry === null ? null : $description,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $copy['first'],
            'entry_number' => $mark['number'],
        ];
    }

    protected static function copies(array $lines): array
    {
        $all = $twin = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::TWO, $line['digits'], $m) && abs($m[1] - $m[2]) === 1) {
                $all[] = [$i, max((int) $m[1], (int) $m[2])];
                $twin[$i] = min((int) $m[1], (int) $m[2]);
            } elseif (preg_match(self::NUMBER, $line['digits'], $m)) {
                $all[] = [$i, (int) ($m[1] !== '' ? $m[1] : $m[2])];
            }
        }
        $copies = [];
        $marks = self::repaired(self::growing($all), $all);
        foreach ($marks as $k => [$i, $number]) {
            $next = $marks[$k + 1][0] ?? self::finish($lines, $i + 1);
            // the number alone, or with the description behind it
            $at = ! isset($twin[$i]) && preg_match('/\p{L}/u', $lines[$i]['digits']) ? $i : min($i + 1, $next - 1);
            for ($end = $at; $end < $next && $end < $at + 12 && ! preg_match(self::ACCESSION, $lines[$end]['digits']); $end++);
            if ($end >= $next || $end >= $at + 12) {
                // no accession number: down to the line that names the work
                for ($end = $at + 1; $end < $next && ! preg_match(self::TITLE, $lines[$end]['digits']); $end++);
                $end = $end < $next ? $end - 1 : $at;
            }
            foreach (array_filter([$number, $twin[$i] ?? 0]) as $one) {
                $copies[$one][] = ['copy' => [$at, $end + 1], 'entry' => [$end + 1, $next], 'first' => $lines[$i]['page'], 'last' => $lines[$next - 1]['page']];
            }
        }

        return $copies;
    }
}
