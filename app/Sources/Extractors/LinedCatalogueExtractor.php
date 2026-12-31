<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/** What the readers of the Razavi and Sepahsalar catalogues share: a volume as lines, read once, and the treatises of a collected volume. */
abstract class LinedCatalogueExtractor implements EntryTextExtractor
{
    protected const DASH = '[-ـ–—ــ]';

    protected const SCRIPTS = '(?:شکسته|نسخ|نستعلیق|تعلیق|ثلث|رقاع|دیوانی|سیاق|کوفی|مغربی|محقق|ریحان|تحریری|رقعی?)';

    /** @var array<string, array> */
    private static array $read = [];

    /** @return array<int, list<array>> the volume's copies by number */
    abstract protected static function copies(array $lines): array;

    /** @return array{lines: list<array>, copies: array<int, list<array>>} */
    protected static function volume(array $pages): array
    {
        // one volume at a time; the same array again is known by its address, so a run over thousands of entries stays quick
        if ((self::$read[static::class]['pages'] ?? null) !== $pages) {
            self::$read[static::class] = ['pages' => $pages, 'volume' => self::readVolume($pages)];
        }

        return self::$read[static::class]['volume'];
    }

    private static function readVolume(array $pages): array
    {
        $lines = [];
        foreach ($pages as $page => $text) {
            foreach (preg_split('/\R/u', (string) $text) as $line) {
                if (($line = trim($line)) === '---') {
                    break; // the page's footnotes
                }
                if ($line !== '') {
                    $digits = preg_replace(['/\s*\[؟\]|[¹²³⁰-⁹]+/u', '/[\x{200c}\x{200d}]+/u', '/^(\d{1,3})\s*_/u'], ['', ' ', '$1-'], Format::digits($line));
                    $lines[] = ['page' => (int) $page, 'text' => $line, 'digits' => trim($digits)];
                }
            }
        }

        return ['lines' => $lines, 'copies' => static::copies($lines)];
    }

    /** The shelfmark as its number, its treatise and what stands beside it: «170/11 صدر», «ض 12801», «1-11452/18». */
    protected static function shelfmark(string $shelfmark): ?array
    {
        $digits = Format::digits($shelfmark);
        $digits = preg_replace('/^\D*\d{1,2}\s*[-\/]\s*(?=\d{4})/u', '', $digits);
        if (! preg_match('/(\d+)(?:\s*\/\s*(\d+))?/', $digits, $m)) {
            return null;
        }

        return ['number' => (int) $m[1], 'part' => isset($m[2]) ? (int) $m[2] : null, 'mark' => preg_match('/صدر|مشیر|ض/u', $digits, $k) ? $k[0] : null];
    }

    /** How many of the work's title words a text has. */
    protected static function score(array $hints, string $text): int
    {
        $words = array_unique(array_filter(array_map([self::class, 'letters'], preg_split('/[^\p{L}]+/u', (string) value($hints['title'] ?? null))), fn ($w) => mb_strlen($w) > 2));
        $text = self::letters($text);

        return count(array_filter($words, fn ($w) => str_contains($text, $w)));
    }

    /**
     * The treatise of a number among the lines of a collected volume, down to the next number: from, to. The words of the
     * title tell a treatise from the chapters another one counts; several in one line are taken with their line.
     */
    protected static function treatise(array $lines, int $from, int $to, int $part, array $hints): ?array
    {
        $places = $inline = [];
        for ($i = $from; $i < $to; $i++) {
            if (preg_match('/^[(«]?\s*(\d{1,3})\s*(?:' . self::DASH . '+|[.)])\s*(?=[\p{L}«(])/u', $lines[$i]['digits'], $m) && (int) $m[1] === $part) {
                $places[] = $i;
            } elseif (preg_match('/(?<![\d\/×:])' . $part . '\s*' . self::DASH . '+\s*\p{L}/u', $lines[$i]['digits'])) {
                $inline[] = $i;
            }
        }
        $places = $places ?: $inline;
        if (! $places) {
            return null;
        }
        $score = fn ($i) => self::score($hints, $lines[$i]['digits']);
        usort($places, fn ($a, $b) => $score($b) <=> $score($a) ?: $a <=> $b);
        for ($end = $places[0] + 1; $end < $to; $end++) {
            if (preg_match('/^[(«]?\s*(\d{1,3})\s*(?:' . self::DASH . '+|[.)])\s*(?=[\p{L}«(])/u', $lines[$end]['digits'], $m) && (int) $m[1] > $part && (int) $m[1] <= $part + 3) {
                break;
            }
        }

        return [$places[0], $end];
    }

    /**
     * The numbers that head the copies, out of all the numbers that could: the longest run that grows through the volume.
     *
     * @param  list<array{0: int, 1: int}>  $all  line and number
     * @param  int  $reach  how far the next number may be
     * @return list<array{0: int, 1: int}>
     */
    protected static function growing(array $all, int $reach = 60): array
    {
        $best = $before = [];
        foreach ($all as $k => [, $number]) {
            [$best[$k], $before[$k]] = [1, null];
            for ($j = max(0, $k - 300); $j < $k; $j++) {
                $step = $number - $all[$j][1];
                $gain = $step === 1 ? 3 : ($step > 1 && $step < $reach ? 1 : 0);
                if ($gain && $best[$j] + $gain > $best[$k]) {
                    [$best[$k], $before[$k]] = [$best[$j] + $gain, $j];
                }
            }
        }
        $run = [];
        for ($k = $best ? array_search(max($best), $best, true) : null; $k !== null; $k = $before[$k]) {
            array_unshift($run, $all[$k]);
        }

        return $run;
    }

    /**
     * A run with its misread numbers: «۳۹۴» and nothing else between ۳۸۳ and ۳۸۵ is ۳۸۴.
     *
     * @param  list<array{0: int, 1: int}>  $run
     * @param  list<array{0: int, 1: int}>  $all
     * @return list<array{0: int, 1: int}>
     */
    protected static function repaired(array $run, array $all): array
    {
        $more = [];
        foreach (array_slice($run, 1) as $k => [$i, $number]) {
            $gap = $number - $run[$k][1] - 1;
            if ($gap > 0) {
                $between = array_values(array_filter($all, fn ($a) => $a[0] > $run[$k][0] && $a[0] < $i));
                foreach (count($between) === $gap ? $between : [] as $n => $a) {
                    $more[] = [$a[0], $run[$k][1] + 1 + $n];
                }
            }
        }
        $run = [...$run, ...$more];
        sort($run);

        return $run;
    }

    /** Whether the page that begins at this line is of an index, «ادعیه و سور ..... ۲۹۳، ۲۹۵», or of errata, «صفحه ۵۵۵ سطر ۹ : …». */
    protected static function isIndex(array $lines, int $from): bool
    {
        for ($i = $from, $all = $index = 0; $i < count($lines) && $lines[$i]['page'] === $lines[$from]['page']; $i++, $all++) {
            $index += preg_match('/\p{L}.*[^\d\/×]\d{1,4}\W{0,3}$|\p{L}.*[\s,،؛]\d\/\d{1,3}\W{0,3}$|\p{L}.* = \p{L}|(?:صفح[هۀ]|ص)\s*\d+\s*(?:سطر|س)\s*\d|(?:\|.*){3}/u', $lines[$i]['digits']);
        }

        return $all >= 10 && $index > $all * 0.6;
    }

    /** The line where the indexes at the end of the volume begin: many of the pages from there on are lists. */
    protected static function lists(array $lines): int
    {
        $index = $first = [];
        foreach ($lines as $i => $line) {
            if (! isset($first[$line['page']])) {
                $first[$line['page']] = $i;
                $index[$line['page']] = self::isIndex($lines, $i);
            }
        }
        $end = count($lines);
        $listed = $pages = 0;
        foreach (array_reverse($index, true) as $page => $is) {
            $listed += (int) $is;
            $pages++;
            if ($is && $listed > $pages / 3) {
                $end = $first[$page];
            }
        }

        return $end;
    }

    /** Where the last copy ends: the lists that follow it, «فهرست الفبائی …», «حرف الف», or pages the volume lacks. */
    protected static function finish(array $lines, int $from): int
    {
        for ($i = $from; $i < count($lines); $i++) {
            if ($i > $from && $lines[$i]['page'] !== $lines[$i - 1]['page'] && self::isIndex($lines, $i)) {
                return $i;
            }
            if (preg_match('/^\W*(?:پایان\W*$|نمایه|یادداشت\s*ها\W*$|استدراک\W*$|صفح[هۀ]\s*اول\s*کتاب\s*[ـ–—-]|نام\s*کتاب\s*شمار|حرو?ف\s*(?:[آا]|الف)\W*$|فهرست\s*(?:ها\W*$|الفبا|اسما|نسخه|نام|اعلام|کتاب|منابع|مراجع|مجموع|عنوان|مندرجات))/u', $lines[$i]['digits']) || $lines[$i]['page'] - $lines[max($i - 1, $from)]['page'] > 1) {
                return $i;
            }
        }

        return $i;
    }

    protected static function join(array $lines, array $ids): ?string
    {
        return implode("\n", array_map(fn ($i) => $lines[$i]['text'], $ids)) ?: null;
    }

    protected static function letters(string $text): string
    {
        return preg_replace(['/[\s\x{200c}ـ]+|\p{M}/u', '/^ال/u'], '', strtr($text, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا']));
    }
}
