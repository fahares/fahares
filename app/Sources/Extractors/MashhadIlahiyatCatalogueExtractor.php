<?php

namespace App\Sources\Extractors;

/**
 * The catalogue of the Theology Faculty of Mashhad. An entry begins with its number alone and is closed by the shelfmark
 * of the copy, «[شماره ۳۱۷]» in the first volume and «[۲۲۶۷۷]» in the other two. The copy text is the entry from the
 * line that describes the copy on, «نسخ ۲۱ سطری …». The treatises of a collected volume are «۱ـ …».
 *
 * The photographs at the end of the third volume have no shelfmark but their entry number: «68 عکسی».
 */
class MashhadIlahiyatCatalogueExtractor extends LinedCatalogueExtractor
{
    private const CLOSE = '/\[\s*(?:شمار[هۀة]\s*:?\s*)?(\d{1,5})(?:\s*(?:و|تا|[-ـ–])\s*(\d{1,5}))?\s*(?:عکسی)?\s*\]?\W*$/u';

    private const COPY = '/^(?:(?:این|تمام)\s*(?:مجموعه|نسخه|رساله\s?ها)\s*)?(?:ب?خط\s*)?' . self::SCRIPTS . '(?!\p{L})/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        $mark = self::shelfmark($shelfmark);
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $photo = str_contains($shelfmark, 'عکسی');
        $found = array_filter($copies[$mark['number']] ?? [], fn ($c) => $page >= $c['first'] && $page <= $c['last'] && ($photo || ! $c['photo']));
        if (! $found) {
            return null;
        }
        $score = fn ($c) => [($hints['shelfmark_page'] ?? null) === $c['last'], self::score($hints, self::join($lines, range($c['from'], $c['to'])))];
        usort($found, fn ($a, $b) => $score($b) <=> $score($a) ?: $a['from'] <=> $b['from']);
        $copy = $found[0];
        [$from, $to] = [$copy['from'], $copy['split']];
        $part = $mark['part'] !== null && $from < $to ? self::treatise($lines, $from, $to, $mark['part'], $hints) : null;
        if ($part) {
            [$from, $to] = $part;
        } elseif ($mark['part'] !== null && (! empty($hints['strict_part']) || $lines[$to - 1]['page'] - $lines[$from]['page'] > 5)) {
            // a volume of a hundred treatises is not the text of one it does not count
            return null;
        }
        $start = $part ? $lines[$from]['page'] : $copy['first'];
        $end = $part ? $lines[$to - 1]['page'] : $copy['last'];

        return [
            'entry_text' => self::join($lines, range($from, max($from, $to - 1))),
            'copy_text' => $copy['split'] <= $copy['to'] && $copy['split'] > $copy['from'] ? self::join($lines, range($copy['split'], $copy['to'])) : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $copy['last'],
            'entry_number' => $copy['entry'],
        ];
    }

    protected static function copies(array $lines): array
    {
        $all = [];
        foreach ($lines as $i => $line) {
            if (preg_match('/^\W{0,2}(\d{1,4})\W{0,2}$/u', $line['digits'], $m)) {
                $all[] = [$i, (int) $m[1]];
            }
        }
        // the photographs are counted anew
        $entries = self::growing($all);
        $after = $entries ? end($entries)[0] : -1;
        $photos = array_slice(self::growing(array_values(array_filter($all, fn ($a) => $a[0] > $after))), 0);
        $photoFrom = count($photos) > 20 ? $photos[0][0] : PHP_INT_MAX;
        $heads = array_column([...$entries, ...($photoFrom < PHP_INT_MAX ? $photos : [])], 1, 0);
        ksort($heads);
        $copies = [];
        $at = array_keys($heads);
        foreach ($at as $k => $i) {
            $next = $at[$k + 1] ?? self::finish($lines, $i + 1);
            $from = $i + 1;
            // an entry whose number was lost follows its neighbour: every closing shelfmark ends one
            for ($j = $from; $j < $next; $j++) {
                $close = preg_match(self::CLOSE, $lines[$j]['digits'], $m);
                if (! $close && $j < $next - 1) {
                    continue;
                }
                // in a collected volume each treatise may have its own description: the last one is the volume's
                for ($last = $j; $last > $from && ! preg_match('/^\d{1,3}\s*(?:' . self::DASH . '|[.)])\s*\p{L}/u', $lines[$last]['digits']); $last--);
                for ($split = $last + 1; $split <= $j && ! preg_match(self::COPY, $lines[$split]['digits']); $split++);
                if ($split > $j && $close && $j > $last) {
                    // no script named: the line of the shelfmark, with the one above it when it stands alone
                    $split = preg_match('/^\W*\[/u', $lines[$j]['digits']) && $j - 1 > max($last, $from) ? $j - 1 : max($j, $from + 1);
                }
                $copy = ['from' => $from, 'to' => $j, 'split' => min($split, $j + 1), 'first' => $lines[$from]['page'], 'last' => $lines[$j]['page'], 'entry' => $heads[$i], 'photo' => $i >= $photoFrom];
                foreach (array_unique(array_filter([(int) ($m[1] ?? 0), (int) ($m[2] ?? 0), $copy['photo'] || ! $close && $from === $i + 1 ? $heads[$i] : 0])) as $number) {
                    $copies[$number][] = $copy;
                }
                $from = $j + 1;
            }
        }

        return $copies;
    }
}
