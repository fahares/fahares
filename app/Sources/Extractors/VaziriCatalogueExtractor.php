<?php

namespace App\Sources\Extractors;

/**
 * The catalogue of the Vaziri library of Yazd. The copies are numbered through its five volumes, and that number is the
 * shelfmark Fankha gives. The library's accession number, «شمارۀ عمومی ۱۲۷۰», closes the description of the copy.
 *
 * - volumes 1 and 2: the number alone, the work, the description of the copy («* نسخ …») and the accession number
 * - volumes 3 to 5: the number («۱۲۲۶ * * *», «*** ۲۹۴۴»), the description, the accession number, and then the work
 *
 * The treatises of a collected volume are «۱- …»; the copy text is the description of the whole volume.
 * «همان کتاب», and a copy with no title, is given with the title of the work above it.
 */
class VaziriCatalogueExtractor extends LinedCatalogueExtractor
{
    private const NUMBER = '/^[*☆٭\s]*(\d{1,4})[*☆٭\s.]*$/u';

    /** «شمارۀ عمومی ۱۲۷۰», «شمـارۀ عمومـی1200». */
    private const CLOSE = '/^\W{0,3}شم[ـ]*ار[هۀة]?ٔ?\s*عمو[معـ]+ی/u';

    /** «* پایان نسخه‌های خطی موجود تا این تاریخ»: the lists of the last volume follow. */
    private const END = '/^\W*پایان نسخه\s?های خطی/u';

    private const COPY = '/^[*☆٭]\s*[^*☆٭\s\d]/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        $mark = self::shelfmark($shelfmark);
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $copy = $copies[$mark['number']][0] ?? null;
        if (! $copy || $page < $copy['first'] || $page > $copy['last']) {
            return null;
        }
        [$from, $to] = $copy['entry'];
        $part = null;
        if ($mark['part'] !== null) {
            $part = self::treatise($lines, $from, $to, $mark['part'], $hints);
            if ($part) {
                [$from, $to] = $part;
                if ($page > $lines[$to - 1]['page'] && $page > $lines[$copy['copy'][1] - 1]['page']) {
                    return null;
                }
            } elseif (! empty($hints['strict_part'])) {
                return null;
            }
        }
        $ids = fn ($a, $b) => array_values(array_filter($a < $b ? range($a, $b - 1) : [], fn ($i) => preg_match('/[\p{L}\d]/u', $lines[$i]['digits'])));
        $entry = $ids($from, $to);
        if (! $part && $copy['work'] !== null) {
            array_unshift($entry, $copy['work']);
        }
        $start = $part ? $lines[$from]['page'] : $copy['first'];
        $end = $part ? $lines[$to - 1]['page'] : $copy['last'];

        $description = self::join($lines, $ids(...$copy['copy']));

        return [
            'entry_text' => self::join($lines, $entry) ?? $description,
            'copy_text' => $entry ? $description : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $lines[$copy['at']]['page'],
            'entry_number' => $mark['number'],
        ];
    }

    protected static function copies(array $lines): array
    {
        $copies = [];
        $marks = self::sequence($lines);
        $work = null; // the line that names the work, for «همان کتاب» below it
        foreach ($marks as $k => [$i, $number]) {
            $next = $marks[$k + 1][0] ?? count($lines);
            for ($end = $i + 1; $end < $next && ! preg_match(self::END, $lines[$end]['digits']); $end++);
            $next = $end;
            for ($from = $i + 1; $from < $next && ! preg_match('/[\p{L}\d]/u', $lines[$from]['digits']); $from++);
            for ($close = $from; $close < $next && ! preg_match(self::CLOSE, $lines[$close]['digits']); $close++);
            for ($star = $close - 1; $star >= $from && ! preg_match(self::COPY, $lines[$star]['digits']); $star--);
            $first = $lines[$from]['digits'] ?? '';
            if ($from < $next && (preg_match(self::COPY, $first) || preg_match('/^' . self::SCRIPTS . '(?!\p{L})/u', $first))) {
                // the description, the accession number, then the work
                $end = $close < $next ? $close + 1 : $from + 1;
                $copy = [$from, $end];
                $entry = [$end, $next];
            } else {
                $split = $star >= $from ? $star : $close;
                $copy = [$split, min($next, $close + 1)];
                $entry = [$from, $split];
            }
            $named = $entry[0] < $entry[1] ? $lines[$entry[0]]['digits'] : '';
            if ($named !== '' && ! preg_match('/^همان/u', $named)) {
                $work = $entry[0];
            }
            $copies[$number][] = ['entry' => $entry, 'copy' => $copy, 'at' => $i, 'first' => $lines[$i]['page'], 'last' => $lines[max($entry[1], $copy[1], $i + 1) - 1]['page'],
                'work' => $work !== null && $work !== $entry[0] ? $work : null];
        }

        return $copies;
    }

    /**
     * The numbers that head the copies: the longest run that grows through the volume, which leaves out a page number, a
     * figure of a table or a misprint, and the numbers it lacks.
     *
     * @return list<array{0: int, 1: int}> line and number
     */
    private static function sequence(array $lines): array
    {
        $all = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::NUMBER, $line['digits'], $m) && (int) $m[1] > 0) {
                $all[] = [$i, (int) $m[1]];
            }
        }
        $best = $before = [];
        foreach ($all as $k => [, $number]) {
            [$best[$k], $before[$k]] = [1, null];
            for ($j = max(0, $k - 60); $j < $k; $j++) {
                $step = $number - $all[$j][1];
                $gain = $step === 1 ? 3 : ($step > 1 && $step < 60 ? 1 : 0);
                if ($gain && $best[$j] + $gain > $best[$k]) {
                    [$best[$k], $before[$k]] = [$best[$j] + $gain, $j];
                }
            }
        }
        $run = [];
        for ($k = $best ? array_search(max($best), $best, true) : null; $k !== null; $k = $before[$k]) {
            array_unshift($run, $all[$k]);
        }
        // a sheet bound out of its place: a number the run lacks, beside its neighbour or with its stars
        $has = array_column($run, 0, 1);
        foreach ($all as $k => [$i, $number]) {
            $beside = ($all[$k - 1][1] ?? null) === $number - 1 || ($all[$k + 1][1] ?? null) === $number + 1;
            if (! isset($has[$number]) && $run && $number > $run[0][1] && $number < end($run)[1]
                && ($beside || preg_match('/[*☆٭]/u', $lines[$i]['digits'] . ($lines[$i + 1]['digits'] ?? '')))) {
                $has[$number] = $i;
                $run[] = $all[$k];
            }
        }
        sort($run);
        // «۲۵۶۱ * * *» between ۲۴۶۰ and ۲۴۶۲ is ۲۴۶۱
        foreach (array_slice($run, 1) as $k => [$i, $number]) {
            if ($number === $run[$k][1] + 2 && ! isset($has[$number - 1])) {
                $between = array_values(array_filter($all, fn ($a) => $a[0] > $run[$k][0] && $a[0] < $i && preg_match('/[*☆٭]/u', $lines[$a[0]]['digits'] . $lines[$a[0] + 1]['digits'])));
                count($between) === 1 && $run[] = [$between[0][0], $number - 1];
            }
        }
        sort($run);

        return $run;
    }
}
