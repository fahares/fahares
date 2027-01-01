<?php

namespace App\Sources\Extractors;

/**
 * Catalogues in the order of the shelfmarks, each heading its account: Goharshad, «۱۰۱۸» or «(۱۶۶۵)», Nawwab, «۳۰۲ مجموعه»,
 * Namazi of Khoy, «(۴۷۸)», and the National Library, «۲۶۴۰/ف (شعر)», where a treatise has a heading too, «۲۶۴۰/ف/۲», or the
 * same one again, with its number below it or none. The treatises of the others are «۱- …». The description of the copy is
 * the last of the account, «نستعلیق، قرن سیزدهم …», of a collected volume «رسالۀ اول نسخ ۱۷ سطری …».
 */
class HeadedCopyCatalogueExtractor extends LinedCatalogueExtractor
{
    private const LETTERED = '/^\W{0,2}(\d{1,5})\s*(?:\[؟\])?\s*\/?\s*(?:رف|[فع](?![\p{L}\p{M}])|(?<=\/)\s*[یيد](?!\p{L}))\s*(?:\/\s*(\d{1,3}))?(?!\d)/u';

    private const ALONE = '/^\W{0,2}(\d{1,4})\W{0,2}$/u';

    /** «۳۵۷ طراز الاوّل … (زبانشناسی - عربی)» */
    private const TITLED = '/^(\d{1,4})\s+(?=[\p{L}«(\[])(?!(?:ق|ه|هـ|م|برگ|گ|س|سطر|ص|صفحه|سال)(?!\p{L}))/u';

    protected const COPY = '/^(?:[○*]|(?:این\s*(?:مجموعه|نسخه)\s*)?(?:به\s*|ب)?(?:خط\s*)?' . self::SCRIPTS . '(?!\p{L})|(?:(?:هر\s*(?:دو|سه|چهار)\s*)?رسال[هۀة]|این\s*(?:مجموعه|بیاض|کتاب|نسخه)).{0,60}?(?:' . self::SCRIPTS . '(?!\p{L})|ب?خط).{0,80}?(?:سطر|کاتب|تحریر))/u';

    protected const ITEM = '/^\d{1,3}\s*(?:' . self::DASH . '|[.)])\s*[\p{L}\[«]/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        $mark = self::shelfmark($shelfmark);
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $here = array_values(array_filter($copies[$mark['number']] ?? [], fn ($c) => $page >= $c['first'] && $page <= $c['last']));
        if (count($here) > 1) {
            // the treatises of a collected volume that stand in different chapters under its number: the title tells
            $score = array_map(fn ($c) => self::score($hints, self::join($lines, range($c['from'], min($c['to'] - 1, $c['from'] + 3)))), $here);
            $here = [$here[array_search(max($score), $score, true)]];
        }
        $copy = $here[0] ?? null;
        if (! $copy) {
            return null;
        }
        [$from, $to] = [$copy['from'], $copy['split']];
        $part = null;
        if ($mark['part'] !== null) {
            // Fankha writes some tenth and twentieth treatises «100» and «200»
            foreach ([$mark['part'], $mark['part'] && $mark['part'] % 100 === 0 ? intdiv($mark['part'], 10) : null] as $sought) {
                $part ??= $sought === null ? null : ($copy['parts'][$sought] ?? self::treatise($lines, $from, $to, $sought, $hints));
            }
            if ($part) {
                [$from, $to] = $part;
            } elseif (! empty($hints['strict_part']) || $copy['parts'] || $lines[$to - 1]['page'] - $lines[$from]['page'] > 5) {
                return null;
            }
        }
        $start = $lines[$from]['page'];
        $end = $part ? $lines[$to - 1]['page'] : $copy['last'];

        return [
            'entry_text' => self::join($lines, [...(isset($copy['work']) ? [$copy['work'], $copy['work'] + 1] : []), ...range($from, max($from, $to - 1))]),
            'copy_text' => $copy['split'] < $copy['to'] ? self::join($lines, range($copy['split'], $copy['to'] - 1)) : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $copy['first'],
            'entry_number' => $mark['number'],
        ];
    }

    /** The volumes of one work in Khoy, «ش ۲۷۹: از اول کتاب تا …», below its title and author. */
    private static function volumes(array $lines): array
    {
        $copies = [];
        $title = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/^از\s*:/u', $line['digits'])) {
                $title = max(0, $i - 1);
            } elseif ($title !== null && $i - $title < 80 && preg_match('/^ش\s*(\d{1,4})\s*:/u', $line['digits'], $m)) {
                for ($to = $i + 1; $to < count($lines) && ! preg_match('/^ش\s*\d+\s*:|^\W{0,2}\d+\W{0,2}$|\([^()]*(?:عربی|فارسی|ترکی)\)\W*$/u', $lines[$to]['digits']); $to++);
                for ($split = $i + 1; $split < $to && ! preg_match(static::COPY, $lines[$split]['digits']); $split++);
                $copies[(int) $m[1]][] = ['from' => $i, 'split' => $split, 'to' => $to, 'first' => $line['page'], 'last' => $lines[$to - 1]['page'], 'parts' => [], 'work' => $title];
            }
        }

        return $copies;
    }

    /**
     * The lines that head the copies, with their numbers, and those that head a treatise.
     *
     * @return array{0: list<array{0: int, 1: int}>, 1: array<int, array<int, int>>}
     */
    protected static function heads(array $lines): array
    {
        $lettered = $alone = $titled = $parts = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::LETTERED, $line['digits'], $m)) {
                $number = (int) $m[1];
                $part = isset($m[2]) ? (int) $m[2] : (preg_match('/^(\d{1,3})$/', $lines[$i + 1]['digits'] ?? '', $n) ? (int) $n[1] : null);
                if ($part === null && $number === (end($lettered)[1] ?? null) || $part !== null && isset($parts[$number][$part])) {
                    $part = max([0, ...array_keys($parts[$number] ?? [])]) + 1;
                }
                $part === null ? $lettered[] = [$i, $number] : $parts[$number][$part] = $i;
            } elseif (preg_match(self::ALONE, $line['digits'], $m)) {
                $alone[] = [$i, (int) $m[1]];
            } elseif (preg_match(self::TITLED, $line['digits'], $m)) {
                $titled[] = [$i, (int) $m[1]];
            }
        }
        if (count($lettered) > 100) {
            // a volume whose first heading was lost begins with its first treatise
            $known = array_column($lettered, 1, 1);
            foreach ($parts as $number => $own) {
                isset($known[$number]) || $lettered[] = [min($own), $number];
            }
            sort($lettered);
            $marks = self::growing($lettered);
        } else {
            $all = count($titled) > count($alone) ? [...$alone, ...$titled] : $alone;
            sort($all);
            $marks = self::repaired(self::growing($all), $alone);
        }

        return [$marks, $parts];
    }

    /** Where the description of the copy begins among the lines after its last treatise. */
    protected static function split(array $lines, int $from, int $to): int
    {
        for ($split = $from; $split < $to && ! preg_match(static::COPY, $lines[$split]['digits']); $split++);

        return $split;
    }

    protected static function copies(array $lines): array
    {
        [$marks, $parts] = static::heads($lines);
        // numbers alone on their lines stand in the indexes of the volume too
        $end = self::lists($lines);
        $marks = array_values(array_filter($marks, fn ($m) => $m[0] < $end));
        $copies = self::volumes($lines);
        foreach ($marks as $k => [$i, $number]) {
            $to = $marks[$k + 1][0] ?? self::finish($lines, $i + 1);
            $from = preg_match('/\p{L}/u', $lines[$i]['digits']) ? $i : min($i + 1, $to - 1);
            $own = array_filter($parts[$number] ?? [], fn ($p) => $p >= $i && $p < $to);
            asort($own);
            $starts = array_values($own);
            if ($own) {
                // the description stands in the head of the volume, before its first treatise
                $head = $starts[0] > $i ? $starts[0] : $to;
                for ($split = $from; $split < $head && ! preg_match(static::COPY, $lines[$split]['digits']); $split++);
                $copies[$number][] = ['from' => $from, 'split' => $split < $head ? $split : $head, 'to' => $head, 'first' => $lines[$i]['page'], 'last' => $lines[$to - 1]['page'],
                    'parts' => array_map(fn ($p) => [$p, $starts[array_search($p, $starts, true) + 1] ?? $to], $own)];

                continue;
            }
            for ($last = $to - 1; $last > $from && ! preg_match(self::ITEM, $lines[$last]['digits']); $last--);
            $split = static::split($lines, $last + 1, $to);
            $copies[$number][] = ['from' => $from, 'split' => $split, 'to' => $to, 'first' => $lines[$i]['page'], 'last' => $lines[$to - 1]['page'], 'parts' => []];
        }

        return $copies;
    }
}
