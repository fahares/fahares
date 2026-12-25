<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * Catalogues whose copies are numbered in a series of their own, the number centred on a line, «۱۱۹», and each copy's
 * line begins with its shelfmark and goes on with its hand, date, leaves and size, «۶۹۱ نستعلیق محمد قلی … ۲۴۶ گ،
 * ۱۲×۱۹/۴، …»; a composite volume then lists its treatises «۳ـ رسالة لابی یوسف یعقوب بن اسحق الکندی … (۶ر ـ ۸پ).»
 * (the Malek library catalogue, vol. 5, backlog item 147).
 *
 * The copy's line is the copy text; the treatise a shelfmark «691/3» names, or the volume's whole list, is the entry
 * text. A copy stands on every page from its number's to the next number's, since Fankha cites the page of a treatise.
 *
 * Vols. 6–9 (step 14.808) also have a copy whose series number was left out, one with a title line between the two
 * numbers, and one with no shelfmark printed. A shelfmark the volume does not print is sought among the copies of the
 * cited page alone: the copy whose series number it is (Fankha's «975/7» is the 7th treatise of no. 975, shelfmark
 * 3846), else the one copy in whose place it falls and whose printed number is missing, or out of order and a digit away. A
 * number a digit away but in order is left alone: it is as often another copy (vol. 5 prints 1035 where 1034 is cited).
 *
 * Vols. 1–4 are arranged by title with starred copies: StarredCopyCatalogueExtractor reads those.
 */
class SerialShelfmarkCatalogueExtractor implements EntryTextExtractor
{
    /** The series number on a line of its own, «۱۱۹», «[۴۷]», «۹۲[؟]». */
    private const SERIAL = '/^\[?\d{1,4}\]?\s*(?:\[؟\])?$/u';

    /** The copy's line after it, beginning with the shelfmark, «۶۹۱ نستعلیق …», «۳۰۷ ۱۱۱ برگ …», «[۴۷۴] …», or the shelfmark alone. */
    private const SHELF = '/^\[?(\d{1,6})\]?(?:\[؟\])?(?:\s+\S|\s*[^\d\s\/:]|$)/u';

    /** The words a copy's description begins with, its hand: «نسخ …», «شکسته نستعلیق …», «به‌چند نسخ …». */
    private const HAND = '(?:به[\s\x{200C}]?(?:چند|یک|یك|دو)[\s\x{200C}]+)?(?:نسخ|نستعلیق|شکسته|شکستۀ|تعلیق|ثلث|رقاع|خط)(?!\p{L})';

    /** A treatise, «۳ـ رسالة …», «۱۱ - حاشیة …». */
    private const ITEM = '/^\s*(\d{1,3})(?:\[؟\])?\s*[-–ـ]\s*\S/u';

    /** @var array<string, array> the reading of each volume's pages */
    private static array $read = [];

    /** @var array<string, bool> whether a volume's copies are starred lines under their works */
    private static array $starred = [];

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if (! $pages || ! preg_match('/(\d+)(?:\s*\/\s*(\d+))?/', Format::digits($shelfmark), $m)) {
            return null;
        }
        $key = md5(implode(',', array_keys($pages)) . '|' . array_sum(array_map('strlen', $pages)));
        if (self::$starred[$key] ??= StarredCopyCatalogueExtractor::reads($pages)) {
            return app(StarredCopyCatalogueExtractor::class)->extract($pages, $shelfmark, $page, $hints);
        }
        $read = self::$read[$key] ??= self::read($pages);
        $part = isset($m[2]) ? (int) $m[2] : null;
        $entry = null;
        foreach ($read['entries'] as $e) {
            if ($e['shelf'] === (int) $m[1] && $e['page_start'] <= $page && $e['page_last'] >= $page) {
                $entry = $e;

                break;
            }
        }
        $entry ??= self::otherwiseNumbered($read['entries'], (int) $m[1], $page);
        if (! $entry) {
            return null;
        }
        $lines = $read['lines'];
        $first = $entry['items'] ? min(array_column($entry['items'], 'from')) : $entry['end'];
        $item = $part !== null ? ($entry['items'][$part] ?? null) : null;
        if ($item === null && $part !== null && $entry['items'] && ! empty($hints['strict_part'])) {
            return null;
        }
        $body = $item ? range($item['from'], $item['to'] - 1) : ($first < $entry['end'] ? range($first, $entry['end'] - 1) : []);
        $last = $lines[$entry['end'] - 1]['page'];

        return [
            'entry_text' => self::join($lines, $body),
            'copy_text' => self::join($lines, range($entry['body'], $first - 1)),
            'page_start' => $entry['page_start'],
            'page_end' => $last > $entry['page_start'] ? $last : null,
            'shelfmark_page' => $lines[$item['from'] ?? $entry['line']]['page'],
            'entry_number' => $entry['serial'],
        ];
    }

    /**
     * The copy of a page meant by a shelfmark the volume prints nowhere: the one with that series number, else the only
     * one whose printed shelfmark is missing, or a digit away and out of order, when the number falls between its
     * neighbours'.
     */
    private static function otherwiseNumbered(array $entries, int $shelf, int $page): ?array
    {
        if (in_array($shelf, array_column($entries, 'shelf'), true)) {
            return null;
        }
        $here = array_filter($entries, fn ($e) => $e['page_start'] <= $page && $e['page_last'] >= $page);
        foreach ($here as $e) {
            if ($e['serial'] === $shelf) {
                return $e;
            }
        }
        $near = array_filter($here, function ($e, $k) use ($entries, $shelf) {
            $before = $entries[$k - 1]['shelf'] ?? PHP_INT_MAX;
            $after = $entries[$k + 1]['shelf'] ?? 0;

            return $before < $shelf && $shelf < $after && ($e['shelf'] === null
                || (($e['shelf'] < $before || $e['shelf'] > $after) && self::digitAway($e['shelf'], $shelf)));
        }, ARRAY_FILTER_USE_BOTH);

        return count($near) === 1 ? reset($near) : null;
    }

    /** Whether two numbers differ in one digit, «۴۱۸۹» and 4181, or in the order of two neighbours, «۶۱۶۴» and 6146. */
    private static function digitAway(int $a, int $b): bool
    {
        [$a, $b] = [(string) $a, (string) $b];
        if (strlen($a) !== strlen($b)) {
            return false;
        }
        $at = array_values(array_filter(range(0, strlen($a) - 1), fn ($i) => $a[$i] !== $b[$i]));

        return count($at) === 1
            || (count($at) === 2 && $at[1] === $at[0] + 1 && $a[$at[0]] === $b[$at[1]] && $a[$at[1]] === $b[$at[0]]);
    }

    /**
     * The volume's lines and its copies in order: each with its shelfmark and series number (null where not printed),
     * its first line, the line its text begins at, the line after its last, its treatises (number => from, to) and its
     * pages.
     *
     * @return array{lines: list<array{page: int, text: string}>, entries: list<array>}
     */
    public static function read(array $pages): array
    {
        $lines = [];
        foreach ($pages as $page => $text) {
            foreach (preg_split('/\R/u', (string) $text) as $line) {
                if (trim($line) === '---') {
                    break;
                }
                if (trim($line) !== '') {
                    $lines[] = ['page' => (int) $page, 'text' => trim($line)];
                }
            }
        }
        $plain = array_map(fn ($line) => Format::digits($line['text']), $lines);
        $hand = fn (int $i) => preg_match('/^\[?(\d{3,6})\]?\s+' . self::HAND . '/u', $plain[$i] ?? '', $s) ? (int) $s[1] : null;
        $heads = [];
        foreach ($plain as $i => $text) {
            if (! isset($lines[$i + 1]) || ! preg_match(self::SERIAL, $text)) {
                continue;
            }
            $serial = (int) preg_replace('/\D/', '', $text);
            if (preg_match(self::SHELF, $plain[$i + 1], $s)) {
                $heads[$i] = [$i + 1, (int) $s[1], $serial];
            } elseif ($shelf = $hand($i + 2)) {
                $heads[$i] = [$i + 1, $shelf, $serial];
            } elseif (preg_match('/^' . self::HAND . '/u', $plain[$i + 1])) {
                $heads[$i] = [$i + 1, null, $serial];
            }
        }
        // a copy with no series number, in its place between the shelfmarks around it
        $before = 0;
        $after = [];
        foreach (array_reverse($heads, true) as $i => $head) {
            $after[$i] = $head[1] ?? end($after) ?: PHP_INT_MAX;
        }
        foreach (array_keys($plain) as $i) {
            if (isset($heads[$i])) {
                $before = $heads[$i][1] ?? $before;
                array_pop($after);
            } elseif ($before && $after && ! isset($heads[$i - 1]) && ! isset($heads[$i - 2]) && ($shelf = $hand($i))
                && $shelf > $before && $shelf < end($after)) {
                $heads[$i] = [$i, $shelf, null];
                $before = $shelf;
            }
        }
        ksort($heads);
        $entries = [];
        $starts = array_keys($heads);
        foreach ($starts as $k => $from) {
            [$body, $shelf, $serial] = $heads[$from];
            $end = $starts[$k + 1] ?? count($lines);
            $items = [];
            $open = null;
            for ($i = $body + 1; $i < $end; $i++) {
                if (preg_match(self::ITEM, $plain[$i], $it) && ! isset($items[(int) $it[1]])) {
                    if ($open !== null) {
                        $items[$open]['to'] = $i;
                    }
                    $open = (int) $it[1];
                    $items[$open] = ['from' => $i, 'to' => $end];
                }
            }
            $entries[] = [
                'line' => $from, 'body' => $body, 'end' => $end, 'items' => $items, 'shelf' => $shelf, 'serial' => $serial,
                'page_start' => $lines[$from]['page'], 'page_last' => $lines[$end - 1]['page'],
            ];
        }

        return ['lines' => $lines, 'entries' => $entries];
    }

    /** The lines, a paragraph each. */
    private static function join(array $lines, array $ids): ?string
    {
        $text = implode("\n", array_map(fn ($i) => $lines[$i]['text'], $ids));

        return $text === '' ? null : $text;
    }
}
