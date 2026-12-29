<?php

namespace App\Sources\Extractors;

/**
 * «آشنایی با چند نسخۀ خطی»: short lists of some libraries of Qom, each with numbers of its own. A copy stands below its work,
 * «۵۱-نسخ …» or «○ ش ۱۲۲ - نستعلیق …»; a collected volume has its number alone, the treatises and «○ نسخ …», or
 * the treatises and then «۱۳۸ - نستعلیق …». Other lists name the work behind the number, «۳۴) مجلی الشریعة …».
 */
class AshnayiCatalogueExtractor extends LinedCatalogueExtractor
{
    private const COPY = '/^(?:[○◯*]\s*)?(?:ش(?:ماره|مارۀ)?\s*)?(\d{1,4})(?:\s*(?:و|،)\s*(\d{1,4}))?\s*(?:\[؟\]\s*)?(?:' . self::DASH . '+|(\))|(?=\s' . self::SCRIPTS . '))\s*(?=\p{L}|[«(])/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        $mark = self::shelfmark($shelfmark);
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $found = array_filter($copies[$mark['number']] ?? [], fn ($c) => $page >= $c['first'] && $page <= $c['last'] && ($c['volume'] || $mark['part'] === null || empty($hints['strict_part'])));
        if (! $found) {
            return null;
        }
        $score = fn ($c) => [($hints['shelfmark_page'] ?? null) === $lines[$c['at']]['page'], $c['volume'] === ($mark['part'] !== null), self::score($hints, self::join($lines, range($c['from'], $c['to'] - 1)))];
        usort($found, fn ($a, $b) => $score($b) <=> $score($a) ?: $a['at'] <=> $b['at']);
        $copy = $found[0];
        if ($score($copy)[2] === 0 && $page - $lines[$copy['at']]['page'] > 2) {
            return null;
        }
        [$from, $to] = [$copy['from'], $copy['to']];
        $part = $mark['part'] !== null ? self::treatise($lines, $from, $to, $mark['part'], $hints) : null;
        if ($part) {
            [$from, $to] = $part;
        } elseif ($mark['part'] !== null && ! empty($hints['strict_part'])) {
            return null;
        }
        $start = $lines[$from]['page'];
        $end = $part ? $lines[$to - 1]['page'] : $copy['last'];

        return [
            'entry_text' => self::join($lines, range($from, $to - 1)),
            'copy_text' => $copy['copy'] < $copy['end'] ? self::join($lines, range($copy['copy'], $copy['end'] - 1)) : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $lines[$copy['at']]['page'],
            'entry_number' => null,
        ];
    }

    protected static function copies(array $lines): array
    {
        $marks = [];
        $volume = false;
        foreach ($lines as $i => $line) {
            if (preg_match('/^\W{0,2}(\d{1,4})\W{0,2}$/u', $line['digits'], $m)) {
                // the number alone heads a collected volume when its first treatise is near
                if (self::counts($lines, $i)) {
                    $marks[] = [$i, [(int) $m[1]], $volume = true];
                }
            } elseif (preg_match(self::COPY, $line['digits'], $m) && ! preg_match('/^ش[\s\d]+(?:\)|\p{L})/u', $line['digits'])) { // «ش ۱ نسخ …» is of a treatise
                $sign = preg_match('/^(?:[○◯*]|ش.*?' . self::DASH . ')|\[؟\]/u', $line['digits']);
                $list = $marks && ! empty(end($marks)[4]) && $line['page'] - $lines[end($marks)[0]]['page'] <= 3;
                $script = preg_match('/^.{0,40}?' . self::SCRIPTS . '(?!\p{L})|به\s*(?:چند|دو|سه|\d)\s*(?:قلم|خط)/u', $line['digits']);
                $listed = ($m[3] ?? '') !== '' && (! $marks || ! empty(end($marks)[4]) || $lines[$i]['page'] - $lines[end($marks)[0]]['page'] > 3);
                $next = $marks && (int) $m[1] - max(end($marks)[1]) === 1;
                if ($sign || $listed && ($next || (int) $m[1] === 1) || ($m[3] ?? '') === '' && ($volume || $list ? ($script || self::counts($lines, $i)) && $next : $script || $next)) {
                    $marks[] = [$i, array_map('intval', array_filter([$m[1], $m[2] ?? ''])), $volume = ! $listed && self::counts($lines, $i), $listed || ! $sign && ! $script, $listed];
                }
            }
        }
        $copies = [];
        $work = null;
        foreach ($marks as $k => $mark) {
            [$i, $numbers, $volume] = $mark;
            $next = $marks[$k + 1][0] ?? self::finish($lines, $i + 1);
            // the last copy of a library does not run on into the pages between two lists
            for ($n = $i; $n < $next && $lines[$n]['page'] <= $lines[$i]['page'] + ($volume ? 6 : 2); $n++);
            $next = $n;
            if ($k && $lines[$i]['page'] - $lines[$marks[$k - 1][0]]['page'] > 4) {
                // another list
                $work = null;
                for ($n = $i; $n > 0 && $lines[$n - 1]['page'] >= $lines[$i]['page'] - 1; $n--);
                $title = self::title($lines, max(1, $n), $i);
            } else {
                $title = $k ? self::title($lines, $marks[$k - 1][0] + 1, $i) : max(0, $i - 2);
            }
            if ($mark[3] ?? false) {
                $copy = ['from' => $i, 'to' => $next, 'copy' => $next, 'end' => $next];
                $end = $next;
                $work = null;
            } elseif ($volume) {
                for ($split = $next - 1; $split > $i && ! preg_match('/^[○◯*]/u', $lines[$split]['digits']); $split--);
                $split = $split > $i ? $split : $next;
                $end = $split < $next ? self::title($lines, $split + 1, $next) ?? $next : $next;
                $copy = ['from' => min($i + 1, $split - 1), 'to' => $split, 'copy' => $split, 'end' => $end];
                $work = null;
            } else {
                $work = $title !== null || $work === null ? [$title ?? max(0, $i - 1), $i] : $work;
                $end = self::title($lines, $i + 1, $next) ?? $next;
                $copy = ['from' => $work[0], 'to' => max($work[0] + 1, $work[1]), 'copy' => $i, 'end' => $end];
            }
            foreach ($numbers as $number) {
                $copies[$number][] = $copy + ['at' => $i, 'volume' => $volume || ($mark[3] ?? false), 'first' => $lines[$copy['from']]['page'], 'last' => $lines[max($i, $end - 1)]['page']];
            }
        }

        return $copies;
    }

    /** Whether the treatises of a collected volume begin below a line. */
    private static function counts(array $lines, int $i): bool
    {
        // below a dated copy the next work, «مجموعه», may begin at once
        for ($k = $i + 1; preg_match('/^\W*\d+\W*$|مجموع/u', $lines[$i]['digits']) && $k < min($i + 5, count($lines)); $k++) {
            if (preg_match('/^1\s*(?:' . self::DASH . '|[.)])/u', $lines[$k]['digits'])) {
                return true;
            }
        }

        return false;
    }

    /** Between two copies, the line that names the next work: short, below a line that ends with a full stop. */
    private static function title(array $lines, int $from, int $to): ?int
    {
        for ($i = $from; $i < $to; $i++) {
            if (preg_match('/^از\s*[:؛]/u', $lines[$i]['digits']) && $i > $from) {
                return $i - (preg_match('/^(?:شرح|حاشیه|ترجمه|تعلیق)/u', $lines[$i - 1]['digits']) && $i - 2 >= $from && mb_strlen($lines[$i - 2]['digits']) < 40 && ! preg_match('/[.،]\s*$/u', $lines[$i - 2]['digits']) ? 2 : 1);
            }
            if (mb_strlen($lines[$i]['digits']) < 60 && preg_match('/^[\p{L}«]/u', $lines[$i]['digits']) && ! preg_match('/[.،]\s*$/u', $lines[$i]['digits']) && preg_match('/[.»)]\s*$/u', $lines[$i - 1]['digits'])) {
                return $i;
            }
        }

        return null;
    }
}
