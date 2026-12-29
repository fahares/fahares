<?php

namespace App\Sources\Extractors;

/**
 * The brief catalogue of the Majlis library, by title: the work with its subject and language, «تخمیس قصیدۀ برده (شعر -
 * فارسی و عربی)», its author and a note, then its copies, each a line «[۱۳۷۲] ش ۸۹۴۴/۱ (ص ۱ - ۴۴)، نستعلیق، قرن ۱۱هـ».
 * «ش ۱۰۸۲ط» is a copy of the Tabatabai collection. The entry text is the work, the copy text the copy's own line.
 */
class BriefMajlisCatalogueExtractor extends LinedCatalogueExtractor
{
    private const COPY = '/^\[?\s*(\d{1,5})\s*\]?\s*(?:(?<=[\]\s])[^\[\]\/]{1,70}?\s)?(?:ش\s*)?ش\s*[:.]?\s*(\d{1,5})\s*(ط|س)?(?:\s*\/\s*(\d{1,4}))?\s*(ط|س)?/u';

    private const TITLE = '/[-–—=،]\s*(?:عربی|فارسی|ترکی|اردو|فرانس|انگلیسی|کردی|لاتین|روسی|پهلوی|گیلکی)[^()]*\)|\([^()]*(?:عربی|فارسی|ترکی)\s*\)/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        $mark = self::shelfmark($shelfmark);
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $side = preg_match('/ط|سنا/u', $shelfmark, $m) ? mb_substr($m[0], 0, 1) : null;
        $found = array_filter($copies[$mark['number']] ?? [], fn ($c) => $page >= $c['first'] && $page <= $c['last'] && ($c['side'] === $side || $side === null));
        $exact = array_filter($found, fn ($c) => $c['part'] === $mark['part']);
        if (! $exact && empty($hints['strict_part'])) {
            $words = self::score($hints, (string) value($hints['title'] ?? null));
            $exact = array_filter($found, fn ($c) => ($c['part'] === null || $mark['part'] === null) && $words && self::score($hints, $lines[$c['from']]['digits']) * 2 >= $words);
        }
        if (! $exact) {
            return null;
        }
        $score = fn ($c) => [$c['side'] === $side, self::score($hints, $lines[$c['from']]['digits']), ($hints['shelfmark_page'] ?? null) === $lines[$c['at']]['page']];
        usort($exact, fn ($a, $b) => $score($b) <=> $score($a) ?: $a['at'] <=> $b['at']);
        $copy = $exact[0];

        return [
            'entry_text' => self::join($lines, range($copy['from'], $copy['to'])),
            'copy_text' => self::join($lines, range($copy['at'], $copy['end'])),
            'page_start' => $copy['first'],
            'page_end' => $copy['last'] > $copy['first'] ? $copy['last'] : null,
            'shelfmark_page' => $lines[$copy['at']]['page'],
            'entry_number' => $copy['entry'],
        ];
    }

    protected static function copies(array $lines): array
    {
        $copies = [];
        $marks = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::COPY, $line['digits'], $m)) {
                $marks[] = [$i, $m];
            }
        }
        $work = null;
        foreach ($marks as $k => [$i, $m]) {
            // the work above: its title, or for the first copy of the volume the lines before it
            $title = self::title($lines, $k ? $marks[$k - 1][0] + 1 : max(0, $i - 4), $i);
            if ($title !== null || $work === null) {
                $work = [$title ?? $i, max($title ?? $i, $i - 1)];
            }
            $next = $marks[$k + 1][0] ?? min(count($lines), $i + 1);
            $end = (self::title($lines, $i + 1, $next) ?? $next) - 1;
            $copies[(int) $m[2]][] = [
                'part' => ($m[4] ?? '') !== '' ? (int) $m[4] : null,
                'side' => ($m[3] ?? '') ?: (($m[5] ?? '') ?: null),
                'entry' => (int) $m[1], 'from' => $work[0], 'to' => $work[1], 'at' => $i, 'end' => $end,
                'first' => $lines[$work[0]]['page'], 'last' => $lines[$end]['page'],
            ];
        }

        return $copies;
    }

    /** Between two copies, the line that names the next work; the lines above it belong to the copy before. */
    private static function title(array $lines, int $from, int $to): ?int
    {
        for ($i = $from; $i < $to; $i++) {
            if (preg_match(self::TITLE, $lines[$i]['digits'])) {
                // a long title may begin a line above: «الاثنی عشریة الصومیه (فقه» + «امامیه - عربی)»
                return $i > $from && substr_count($lines[$i]['digits'], '(') < substr_count($lines[$i]['digits'], ')') ? $i - 1 : $i;
            }
        }

        return null;
    }
}
