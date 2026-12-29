<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * The catalogue of the libraries of Rasht and Hamadan, each library in its own form. Read here:
 *
 * - the collected volumes, «۴۵۵۴- شکسته‌نستعلیق ، وزیری ، دارای چهارکتاب :» and their treatises below
 * - the shelfmark in brackets after the title, «مفاتیح الشرایع [۷۶]», «۱۲ ـ حلیة المتقین : مجلسی . [۵۲]», and alone above
 *   another copy of the work, «[۷۷]»; «* نسخ …» describes the copy
 *
 * The works with their copies below them, «* ۴۶۲۶ ، شکسته …», and the numbered lists are read as the «نشریه» is.
 */
class RashtHamedanCatalogueExtractor extends LinedCatalogueExtractor
{
    /** A small number is a treatise's unless the line says what the volume holds. */
    private const VOLUME = '/^(?:(\d{3,5})\s*[-ـ–—_=](?!\s*\d)|(\d{1,2})\s*[-ـ–—_=]\s*(?=.{0,70}(?:دارای|مجموعه)))/u';

    private const BRACKET = '/^(.*?)\s*\[\s*(\d{1,3})\s*\]\s*(?:' . self::DASH . '.*)?$/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        // «62الف» is of the library of Rasht, before the pages read here
        if (! isset($pages[$page]) || preg_match('/\d\W*\p{L}/u', Format::digits($shelfmark))) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        if (preg_match('/^\s*(\d+)(?:\s*\/\s*(\d+))?/u', Format::digits($shelfmark), $m)) {
            $part = isset($m[2]) ? (int) $m[2] : null;
            $found = [];
            foreach ($copies[(int) $m[1]] ?? [] as $copy) {
                if ($lines[$copy['from']]['page'] <= $page && $lines[$copy['end']]['page'] >= $page && ($own = self::own($lines, $copy, $part, $hints))) {
                    $found[] = $own;
                }
            }
            $rank = fn ($c) => [(int) (($hints['shelfmark_page'] ?? null) === $c['shelfmark_page']), self::score($hints, $c['entry_text'])];
            usort($found, fn ($a, $b) => $rank($b) <=> $rank($a));
            if ($found && $page >= $found[0]['page_start'] && $page <= ($found[0]['page_end'] ?? $found[0]['page_start'])) {
                return $found[0];
            }
        }

        // where the shelfmarks are in brackets, a number that is not there is not the copy's
        if (array_filter($copies, fn ($all) => array_filter($all, fn ($c) => $c['bracket'] && $lines[$c['at']]['page'] === $page))) {
            return null;
        }

        return (new NashriyyeCatalogueExtractor)->extract($pages, $shelfmark, $page, $hints);
    }

    /** The copy, or its treatise. */
    private static function own(array $lines, array $copy, ?int $part, array $hints): ?array
    {
        ['from' => $from, 'to' => $to, 'at' => $at, 'end' => $end] = $copy;
        $described = $copy['copy'];
        if ($part !== null) {
            // Fankha has «۴۷۰۷/۱۰۰» for the tenth treatise
            $own = self::treatise($lines, $from + 1, $end + 1, $part, $hints)
                ?? ($part % 100 === 0 ? self::treatise($lines, $from + 1, $end + 1, intdiv($part, 10), $hints) : null);
            if (! $own) {
                return null;
            }
            $first = self::treatise($lines, $from + 1, $end + 1, 1, [])[0] ?? $own[0];
            if ($copy['bracket']) {
                // «* نسخ …» below the treatises is of the whole volume
                $described = array_values(array_filter(range($own[0], $end), fn ($i) => str_starts_with($lines[$i]['digits'], '*')));
                $described = $described ? range($described[0], self::sentence($lines, $described[0], $end)) : [];
                $own[1] = $described ? min($own[1], $described[0]) : $own[1];
            } else {
                $described = range($from, max($from, min($first, $own[0]) - 1));
                // the first treatise was not told from the others
                $described = mb_strlen(self::join($lines, $described)) > 1200 ? [$from] : $described;
            }
            [$from, $to] = [$own[0], $own[1] - 1];
        }
        $last = max($to, $described ? max($described) : 0);

        return [
            'entry_text' => self::join($lines, range($from, $to)),
            'copy_text' => $described ? self::join($lines, $described) : null,
            'page_start' => $lines[$from]['page'],
            'page_end' => $lines[$last]['page'] > $lines[$from]['page'] ? $lines[$last]['page'] : null,
            'shelfmark_page' => $lines[$at]['page'],
            'entry_number' => null,
        ];
    }

    /** The description of a copy runs to the line that ends with a full stop. */
    private static function sentence(array $lines, int $from, int $end): int
    {
        for ($i = $from; $i < $end && ! preg_match('/\.\s*$/u', $lines[$i]['digits']); $i++);

        return $i;
    }

    protected static function copies(array $lines): array
    {
        $copies = $marks = [];
        // the bracketed shelfmarks begin where many of them stand together
        $brackets = array_keys(array_filter($lines, fn ($l) => preg_match(self::BRACKET, $l['digits']) && (preg_match('/^(?:\d{1,2}\s*' . self::DASH . '|مجموع)/u', $l['digits']) || ! preg_match('/[:«»]/u', $l['digits'])) && mb_strlen($l['digits']) < 130));
        $brackets = array_values(array_filter($brackets, fn ($i) => count(array_filter($brackets, fn ($k) => abs($lines[$k]['page'] - $lines[$i]['page']) < 6)) > 5));
        $open = $brackets[0] ?? count($lines);
        foreach ($lines as $i => $line) {
            if ($i < $open && preg_match(self::VOLUME, $line['digits'], $m)) {
                $marks[] = [$i, (int) ($m[1] ?: $m[2])];
            }
        }
        foreach ($marks as $k => [$i, $number]) {
            for ($end = $i; $end + 1 < min($marks[$k + 1][0] ?? count($lines), $open) && ! preg_match('/^(?:[*☆٭]|\p{L}$|الف$)/u', $lines[$end + 1]['digits']) && $lines[$end + 1]['page'] - $lines[$end]['page'] < 2; $end++);
            $copies[$number][] = ['from' => $i, 'to' => $end, 'at' => $i, 'end' => $end, 'copy' => [], 'bracket' => false];
        }
        $work = null;
        foreach ($brackets as $k => $i) {
            preg_match(self::BRACKET, $lines[$i]['digits'], $m);
            $end = ($brackets[$k + 1] ?? self::finish($lines, $i + 1)) - 1;
            for ($star = $i + 1; $star <= $end && ! str_starts_with($lines[$star]['digits'], '*'); $star++);
            if ($lines[$end]['page'] - $lines[min($star, $end)]['page'] > 2) {
                $end = self::sentence($lines, $star, $end); // the last of a library
            }
            if ($m[1] !== '' || $star > $i + 1 || $work === null) {
                $work = [$m[1] !== '' ? $i : min($i + 1, $end), max($i, $star - 1)];
            }
            $copies[(int) $m[2]][] = ['from' => $work[0], 'to' => max($work), 'at' => $i, 'end' => $end, 'copy' => $star <= $end ? range($star, $end) : [], 'bracket' => true];
        }

        return $copies;
    }
}
