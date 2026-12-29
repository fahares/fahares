<?php

namespace App\Sources\Extractors;

/**
 * The catalogue of the Feyziye school of Qom. The first two volumes give the works by title, «حاشیه کشاف زمخشری (تفسیر)»,
 * each copy a line «○ ش ۱۱۴۲ ، نسخ …» below its work. The third is of the collected volumes: the shelfmark
 * alone («۱۰۷۸ف ع۱: ۴۲۶»), the treatises, and the description of the volume, «○ نسخ و نستعلیق …».
 */
class FeyziyeCatalogueExtractor extends LinedCatalogueExtractor
{
    private const NUMBER = '/^\W{0,2}(\d{1,4})\s*(?:[\/(]?\s*ف.{0,16})?\W{0,3}$/u';

    private const STAR = '/^(?:[○◯⚬*☆٭]\s*' . self::DASH . '?\s*(?:[شس](?:ماره)?\s*)?|ش\s*(?=\d+\s*(?:[،,.]|ف\s*ع|نسخ|نستعلیق)))(\d{1,5})(?!\d)/u';

    /** «مجمع البیان (تفسیر)»: the subject in brackets closes the title. */
    private const TITLE = '/^(?![○◯⚬*☆٭(])\P{N}{0,3}\p{L}.*\((?:[^()\d:]{2,40})\)\s*\.?$/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        $mark = self::shelfmark($shelfmark);
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        if (isset($copies['works'])) {
            return $this->single($lines, $copies['works'][$mark['number']] ?? [], $page, $hints);
        }
        $copy = $copies[$mark['number']][0] ?? null;
        if (! $copy || $page < $copy['first'] || $page > $copy['last']) {
            return null;
        }
        [$from, $to] = [$copy['from'], $copy['split']];
        $part = $mark['part'] !== null ? self::treatise($lines, $from, $to, $mark['part'], $hints) : null;
        if ($part) {
            [$from, $to] = $part;
        } elseif ($mark['part'] !== null && ! empty($hints['strict_part'])) {
            return null;
        }
        $start = $part ? $lines[$from]['page'] : $copy['first'];
        $end = $part ? $lines[$to - 1]['page'] : $copy['last'];

        return [
            'entry_text' => self::join($lines, range($from, max($from, $to - 1))),
            'copy_text' => $copy['split'] < $copy['to'] && $copy['split'] > $copy['from'] ? self::join($lines, range($copy['split'], $copy['to'] - 1)) : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $copy['first'],
            'entry_number' => $mark['number'],
        ];
    }

    /** A copy of the first two volumes: the work above it, and its own lines. */
    private function single(array $lines, array $found, int $page, array $hints): ?array
    {
        $found = array_filter($found, fn ($c) => $page >= $c['first'] && $page <= $c['last']);
        if (! $found) {
            return null;
        }
        $score = fn ($c) => [($hints['shelfmark_page'] ?? null) === $lines[$c['at']]['page'], self::score($hints, self::join($lines, range($c['from'], $c['to'])))];
        usort($found, fn ($a, $b) => $score($b) <=> $score($a) ?: $a['at'] <=> $b['at']);
        $copy = $found[0];

        return [
            'entry_text' => self::join($lines, range($copy['from'], $copy['to'])),
            'copy_text' => self::join($lines, range($copy['at'], $copy['end'])),
            'page_start' => $copy['first'],
            'page_end' => $copy['last'] > $copy['first'] ? $copy['last'] : null,
            'shelfmark_page' => $lines[$copy['at']]['page'],
            'entry_number' => null,
        ];
    }

    /** @param list<array> $lines the volume of works: its copies below them */
    private static function works(array $lines): array
    {
        $marks = $copies = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::STAR, $line['digits'], $m)) {
                $marks[] = [$i, (int) $m[1]];
            }
        }
        $work = null;
        foreach ($marks as $k => [$i, $number]) {
            $title = self::title($lines, $k ? $marks[$k - 1][0] + 1 : 0, $i);
            if ($title !== null || $work === null) {
                $work = [$title ?? max(0, $i - 1), $i - 1];
            }
            $next = $marks[$k + 1][0] ?? self::finish($lines, $i + 1);
            $end = max($i, (self::title($lines, $i + 1, $next) ?? $next) - 1);
            $copies[$number][] = ['from' => $work[0], 'to' => $work[1], 'at' => $i, 'end' => $end, 'first' => $lines[$work[0]]['page'], 'last' => $lines[$end]['page']];
        }

        return $copies;
    }

    /**
     * Between two copies, the line that names the next work: with its subject in brackets, or the line below the one
     * that closes the copy with its leaves and lines, «۱۶۰ گ (۱۳ × ۳۰) ۲۲ س .»
     */
    private static function title(array $lines, int $from, int $to): ?int
    {
        for ($i = $from; $i < $to; $i++) {
            if (preg_match(self::TITLE, $lines[$i]['digits'])
                || $i > 0 && preg_match('/(?:\d\s*(?:س|سطر|گ|برگ)|\d\s*[×x]\s*\d+\s*\)?|\)\s*\d+)\W*$/u', $lines[$i - 1]['digits']) && preg_match('/^(?!و\s|با\s|در\s)[«\p{L}]/u', $lines[$i]['digits'])) {
                // «ترجمه اکمال الاصلاح = ترجمه اصلاح العمل» sends to another title
                for (; $i < $to - 1 && str_contains($lines[$i]['digits'], '=') && ! preg_match(self::TITLE, $lines[$i]['digits']); $i++);

                return $i;
            }
        }
        // a copy described in a line, and the author below the next title
        for ($i = $from + 1; $i < $to; $i++) {
            if (preg_match('/^از\s*:?\s*\p{L}/u', $lines[$i]['digits'])) {
                return $i - 1;
            }
        }

        return null;
    }

    protected static function copies(array $lines): array
    {
        $all = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::NUMBER, $line['digits'], $m)) {
                $all[] = [$i, (int) $m[1]];
            }
        }
        $copies = [];
        $marks = self::growing($all, 300);
        if (count($marks) < 60) {
            return ['works' => self::works($lines)];
        }
        // a few volumes stand out of their order
        if (count($marks) > 0.7 * count($all)) {
            $marks = array_values(array_filter($all, fn ($a) => $a[1] > 9 || in_array($a, $marks, true)));
        }
        foreach ($marks as $k => [$i, $number]) {
            $to = $marks[$k + 1][0] ?? self::finish($lines, $i + 1);
            if ($to <= $i + 1) {
                continue;
            }
            for ($split = $i + 1; $split < $to && ! preg_match('/^[○◯⚬*☆٭]/u', $lines[$split]['digits']); $split++);
            $copies[$number][] = ['from' => $i + 1, 'split' => $split, 'to' => $to, 'first' => $lines[$i]['page'], 'last' => $lines[$to - 1]['page']];
        }

        return $copies;
    }
}
