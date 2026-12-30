<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * Catalogues in which the shelfmark closes the account of a copy: Imam Sadiq of Chalus, «۱۵۵ برگ، … [شمارۀ ۴۰۷]», Imam Sadiq
 * of Qazvin, «تعداد سطور:۲۷، [شماره ۱۱۱۴/۱]», and the shrine of Qom, «(۳ : ۱۴۱ - ۸۳۵۳)», where the last number is the shelfmark;
 * the Qur'ans of its museum, «۱۴ـ قرآن», have theirs alone, «(۱۳۸)» or «(۲۰۶تا۲۱۰)», and the endowment below it. The account
 * begins below the one before it, some with a number of its own. The treatises of a collected volume are «۱- …», in
 * Qazvin each with its shelfmark.
 */
class ClosedShelfmarkCatalogueExtractor extends LinedCatalogueExtractor
{
    private const NAMED = '/\[\s*شمار[هۀة]ٔ?\s*(?:های)?\s*:?\s*(\d[^\])]*)[\])]?\W*$/u';

    private const PAIR = '/^\W*\(?\s*(?:(\d{1,2})\s*:\s*(\d{1,3})\s*)?' . self::DASH . '\s*(\d{3,5})\s*\)\W*$/u';

    private const MUSEUM = '/^\W*\(\s*(\d{1,3})(?:\s*(تا|و)\s*(\d{1,3}))?\s*\)\W*$/u';

    private const COPY = '/^(?:\*|(?:خط\s*|به?\s?خط\s*)?' . self::SCRIPTS . '(?!\p{L})|تاریخ\s*(?:کتابت|تحریر)|این نسخه)/u';

    private const NUMBER = '/^\W{0,2}(\d{1,4})\W{0,2}$/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        [$found, $part] = self::find($copies, $shelfmark);
        $found = array_filter($found, fn ($c) => $page >= $c['first'] && $page <= $c['last']);
        if ($part !== null && ($own = array_filter($found, fn ($c) => $c['part'] === $part))) {
            [$found, $part] = [$own, null];
        } else {
            $found = array_filter($found, fn ($c) => $c['part'] === null || $part === null);
        }
        if (! $found) {
            return null;
        }
        $score = fn ($c) => [($hints['shelfmark_page'] ?? null) === $c['last'], self::score($hints, self::join($lines, range($c['from'], $c['end'])))];
        usort($found, fn ($a, $b) => $score($b) <=> $score($a) ?: $a['end'] <=> $b['end']);
        $copy = $found[0];
        [$from, $to] = [$copy['from'], $copy['to']];
        $own = $part !== null ? self::treatise($lines, $from, $to, $part, $hints) : null;
        if ($own) {
            [$from, $to] = $own;
        } elseif ($part !== null && (! empty($hints['strict_part']) || $lines[$to - 1]['page'] - $lines[$from]['page'] > 5)) {
            return null;
        }
        $start = $lines[$from]['page'];
        $end = $own ? $lines[$to - 1]['page'] : $copy['last'];

        return [
            'entry_text' => self::join($lines, range($from, $to - 1)),
            'copy_text' => $copy['copy'] === null ? null : self::join($lines, range($copy['copy'], $copy['end'])),
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $copy['last'],
            'entry_number' => $copy['entry'],
        ];
    }

    /** The copies of a shelfmark and its treatise. @return array{0: list<array>, 1: ?int} */
    private static function find(array $copies, string $shelfmark): array
    {
        $digits = Format::digits($shelfmark);
        // «3/149/1-8830», «44/1-5991»: the shelf, the treatise, and the number behind the dash
        if (isset($copies['pairs']) && preg_match('/^\s*([\d\/\s]*?)\s*-\s*(\d{3,5})\s*$/', $digits, $m)) {
            $found = $copies[(int) $m[2]] ?? [];
            preg_match_all('/\d+/', $m[1], $all);
            $before = array_map('intval', $all[0]);
            $shelf = $found[0]['shelf'] ?? [];
            $part = count($before) > 1 && $before !== $shelf ? end($before) : null;

            return [$found, $part];
        }
        if (isset($copies['pairs']) && preg_match('/^\s*(\d{1,3})(?:\s*(?:و|-)\s*(\d{1,3}))?(?:\s*موزه)?\s*$/u', $digits, $m)) {
            return [$copies[(int) $m[1]] ?? $copies[(int) ($m[2] ?? 0)] ?? [], null];
        }
        $mark = self::shelfmark($shelfmark);

        return $mark ? [$copies[$mark['number']] ?? [], $mark['part']] : [[], null];
    }

    protected static function copies(array $lines): array
    {
        $marks = $pairs = $museum = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::NAMED, $line['digits'], $m) && ! preg_match('/^\W*(?:مانند|رک|ر\.ک|کتابشناسی)/u', $line['digits'])) {
                preg_match_all('/(\d+)(?:\s*\/\s*(\d{1,3}))?/', $m[1], $all, PREG_SET_ORDER);
                $marks[$i] = array_map(fn ($a) => [(int) $a[1], isset($a[2]) ? (int) $a[2] : null, []], $all);
                if (preg_match('/(\d+)\s*تا\s*(\d+)/u', $m[1], $r) && $r[2] > $r[1] && $r[2] < $r[1] + 60) {
                    array_push($marks[$i], ...array_map(fn ($n) => [$n, null, []], range($r[1] + 1, $r[2] - 1)));
                }
            } elseif (preg_match(self::PAIR, $line['digits'], $m)) {
                $pairs[$i] = [[(int) $m[3], null, $m[1] !== '' ? [(int) $m[1], (int) $m[2]] : []]];
            } elseif (preg_match(self::MUSEUM, $line['digits'], $m)) {
                $to = (int) ($m[3] ?? $m[1]);
                $museum[$i] = array_map(fn ($n) => [$n, null, []], ($m[2] ?? '') === 'تا' && $to > $m[1] && $to < $m[1] + 60 ? range((int) $m[1], $to) : array_unique([(int) $m[1], $to]));
            }
        }
        $paired = count($pairs) > count($marks);
        $marks = $paired ? $pairs + $museum : $marks;
        // the Qur'ans of the museum come first, among a few with the number of a shelf
        $books = array_keys($pairs)[10] ?? 0;
        ksort($marks);
        if (count($marks) < 100) {
            return [];
        }
        $copies = $paired ? ['pairs' => []] : [];
        // the first account begins at its title, «ابواب الجنان (اخلاق - فارسی)», or at its number, not in the preface
        $head = array_key_first($marks);
        $before = array_reverse(range(max(0, $head - 30), max(0, $head - 1)));
        $title = array_filter($before, fn ($i) => preg_match('/^\p{L}.{0,120}\([^()\d]*\p{L}\s*' . self::DASH . '\s*\p{L}[^()\d]*\)\W*$/u', $lines[$i]['digits']));
        $from = reset($title) ?: (current(array_filter($before, fn ($i) => preg_match(self::NUMBER, $lines[$i]['digits']))) ?: max(0, $head - 12));
        $before = [];
        $work = null;
        foreach ($marks as $i => $numbers) {
            $entry = null;
            for (; $from < $i; $from++) {
                if (preg_match(self::NUMBER, $lines[$from]['digits'], $m)) {
                    $entry = (int) $m[1];
                } elseif (! preg_match('/^\W*(?:منابع|کتابشناسی|مجموعه)\W*(?:کتابشناسی\W*\[.*)?$|^\p{L}$/u', $lines[$from]['digits'])) {
                    break;
                }
            }
            // the description of the copy, below the last treatise
            for ($last = $i; $last > $from && ! preg_match('/^\d{1,3}\s*(?:' . self::DASH . '|[.)])\s*[\p{L}\[«]/u', $lines[$last]['digits']); $last--);
            for ($copy = $last; $copy < $i && ! preg_match(self::COPY, $lines[$copy]['digits']); $copy++);
            if ($copy === $from && $work && $from < $i + 1 && $lines[$work[0]]['page'] >= $lines[$i]['page'] - 8) {
                [$first, $to] = $work; // another copy of the work above
            } else {
                if (isset($museum[$i]) && $i < $books && $last > $from) {
                    // what stands between the number and the next «۱۴ـ قرآن» is of the copy before
                    foreach ($before as $n) {
                        $k = array_key_last($copies[$n]);
                        [$copies[$n][$k]['end'], $copies[$n][$k]['last']] = [$last - 1, $lines[$last - 1]['page']];
                        $copies[$n][$k]['copy'] ??= $copies[$n][$k]['to'] < $last ? $copies[$n][$k]['to'] : null;
                    }
                    $from = $last;
                }
                [$first, $to] = $work = [$from, max($copy, $from + 1)];
            }
            $before = array_column($numbers, 0);
            foreach ($numbers as [$number, $part, $shelf]) {
                $copies[$number][] = ['part' => $part, 'shelf' => $shelf, 'from' => $first, 'to' => $to, 'copy' => $copy >= $to ? $copy : null,
                    'end' => $i, 'first' => $lines[$first]['page'], 'last' => $lines[$i]['page'], 'entry' => $entry];
            }
            $from = $i + 1;
        }

        return $copies;
    }
}
