<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;
use App\Sources\Extractors\MarkedShelfmarkCatalogueExtractor as Marked;

/**
 * The University of Tehran catalogue, vols 16 and 17, and its catalogue of microfilms, vols 1 to 3 (backlog item 147):
 * a copy begins with its number, starred or not, and runs to the next one.
 *
 * - «* ۶۵۷۳ ، نسخ در ۹ ع ۱ /۱۲۷۱، …» and on the next line the work, or «مجموعه» and its treatises: the first line is the
 *   copy text, the rest the entry text.
 * - «* ف ۳۴۷۸ - ترجمۀ حال قاآنی» (microfilms 2) and «۴۰۰۳، صحیفة الاولیاء: …» (3): the title comes with the number, so
 *   the whole is the entry text.
 * - microfilms 1 has two parts. In the first the works stand in the order of their titles, each with the films of its
 *   copies under it, «* ف ۱۲۸۸، موزۀ بریتانیا …»; in the second a collected volume is «مجموعه : ف ۵۹ ، … دارای :».
 */
class LeadingShelfmarkCatalogueExtractor implements EntryTextExtractor
{
    private const STAR = '(?:\*\s*)';

    private const KIND = '(?:ف(?:یلم)?|فـ|ع(?:کس)?)';

    /** The number a line begins with: star, kind, number, what follows it. */
    private const HEAD = '/^(' . self::STAR . ')?(' . self::KIND . ')?\s*(\d{1,2}\s*-\s*)?(\d{1,5})(?!\d|\/\d|\s*[×\/])\s*(.*)$/u';

    /** «مجموعه : ف۵۹، فاتح ش۵۴۰۶، …», «مجموعه : ۸۴۹، پاریس …», «مجموعه و جنگ رسائل ، مورخ ۷۵۰ تا ۸۱۱، ف ۱۹۵ ، …». */
    private const COLLECTED = '/^(?:\*\s*)?م{0,2}(?:مجموع|جنگ|جموعه|مجوعه)(?:.{0,70}?(?<!\p{L})(?:' . self::KIND . '|ق)|[^:\d]{0,30}:)\s*(\d{1,5})(?![\d\/])(.*)$/u';

    /** @var array<string, array> */
    private static array $read = [];

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if (! $pages) {
            return null;
        }
        $key = md5(implode(',', array_keys($pages)) . '|' . array_sum(array_map('strlen', $pages)));
        $read = self::$read[$key] ??= self::read($pages);
        foreach (self::numbers($shelfmark) as [$number, $part]) {
            $here = array_values(array_filter($read['entries'][$number] ?? [], fn ($e) => $e['page_start'] <= $page && $e['page_last'] >= $page));
            // a film of a collected volume comes under each of its works too
            usort($here, fn ($a, $b) => [$part === null ? $a['collected'] : ! $a['collected'], abs($a['page_start'] - $page)] <=> [$part === null ? $b['collected'] : ! $b['collected'], abs($b['page_start'] - $page)]);
            if ($here && ($found = self::entry($read['lines'], $here, $part, $page, $hints))) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The numbers a shelfmark names, each with its treatise: «3773/10-ف و 3774/10-ف», «4655 و 2084ف».
     *
     * @return list<array{0: int, 1: ?int}>
     */
    private static function numbers(string $shelfmark): array
    {
        // «1/6079/4» is a part of the first of a number's two volumes
        $shelfmark = preg_replace('/(?<!\d)\d{1,2}\s*\/\s*(\d{3,5}\s*\/)/', '$1', Format::digits($shelfmark));
        preg_match_all('/(\d+)(?:\s*\/\s*(\d+))?(?:\s*\/\s*\d+)*/', $shelfmark, $all, PREG_SET_ORDER);

        return array_map(fn ($m) => [(int) $m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null], $all);
    }

    private static function entry(array $lines, array $here, ?int $part, int $page, array $hints): ?array
    {
        $words = fn () => array_values(array_filter(array_map([self::class, 'letters'], preg_split('/[^\p{L}]+/u', (string) value($hints['title'] ?? null))), fn ($w) => mb_strlen($w) > 2));
        $list = null;
        $score = function (int $i) use ($lines, $words, &$list) {
            $text = self::letters($lines[$i]['text']);

            return count(array_filter($list ??= $words(), fn ($w) => str_contains($text, $w)));
        };
        $entry = $here[0];
        if (count($here) > 1 && $part === null) {
            // the same film under two works of one page
            usort($here, fn ($a, $b) => $score($b['title'] ?? $b['body'][0]) <=> $score($a['title'] ?? $a['body'][0]));
            $entry = $here[0];
        }
        [$from, $to] = $entry['body'];
        $body = $title = $from < $to ? range($from, $to - 1) : [];
        if (isset($entry['notes'])) {
            [$from, $to] = $entry['notes'];
            $body = [...$body, ...($from < $to ? range($from, $to - 1) : [])];
        } else {
            $title = [];
        }
        $start = $page - $entry['page_start'] > 1 ? $page : $entry['page_start'];
        $at = $entry['page_start'];
        if ($part !== null && $from < $to) {
            $items = Marked::items($lines, $from, $to);
            $first = $items ? min(array_column($items, 'from')) : $to;
            $head = $first > $from ? range($from, min($first, $from + 6) - 1) : [];
            $item = self::treatise($lines, $items, $from, $to, $part, $page, $score);
            if (! $item && ! empty($hints['strict_part'])) {
                return null;
            }
            if ($item) {
                $body = [...$title, ...$head, ...range(max($item[0], $from + count($head)), max($item[0], $item[1] - 1))];
                $at = $start = $lines[$item[0]]['page'];
            } elseif (count($items) > 9 || count($body) > 40) {
                $body = [...$title, ...$head];
                $start = $page;
            }
        }
        $copy = $entry['copy'][0] < $entry['copy'][1] ? range($entry['copy'][0], $entry['copy'][1] - 1) : [];
        $body = array_values(array_diff(array_unique($body), $copy));
        $end = $lines[$body ? end($body) : end($copy)]['page'];

        return [
            'entry_text' => Marked::join($lines, $body ?: $copy),
            'copy_text' => $body ? Marked::join($lines, $copy) : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $at,
            'entry_number' => null,
        ];
    }

    /**
     * The treatise of a number in a collected volume: from, to. A treatise may count its own chapters from 1 again, and
     * several may stand in one line, «۲۳- سوز و گداز ۲۴- نخل»: the words of the title tell which is meant.
     */
    private static function treatise(array $lines, array $items, int $from, int $to, int $part, int $page, callable $score): ?array
    {
        $own = $items[$part] ?? null;
        $places = $inline = [];
        for ($i = $from; $i < $to; $i++) {
            if ($lines[$i]['note'] || abs($lines[$i]['page'] - $page) > 1) {
                continue;
            }
            if (preg_match('/^' . $part . '\s*[-ـ–—.]/u', $lines[$i]['digits'])
                || (preg_match('/^(\d{1,3})\s*(?:تا|و)\s*(\d{1,3})\s*[-ـ–—.]/u', $lines[$i]['digits'], $m) && $m[1] <= $part && $m[2] >= $part)) {
                $places[] = $i;
            } elseif (preg_match('/(?<![\d\/×:])' . $part . '\s*[-ـ–—]\s*\p{L}/u', $lines[$i]['digits'])) {
                $inline[] = $i;
            }
        }
        if ($own && abs($lines[$own['from']]['page'] - $page) <= 1 && ($score($own['from']) || ! array_filter($places, $score))) {
            return [$own['from'], self::nextItem($lines, $own['from'], $own['to'], $part)];
        }
        usort($places, fn ($a, $b) => $score($b) <=> $score($a) ?: $a <=> $b);
        if ($places) {
            return [$places[0], self::nextItem($lines, $places[0], $to, $part)];
        }

        return $inline ? [$inline[0], $inline[0] + 1] : null;
    }

    /** Where a treatise ends: at the line of one of the next numbers, «۵ تا ۸- فال نامه» too. */
    private static function nextItem(array $lines, int $from, int $to, int $part): int
    {
        for ($i = $from + 1; $i < $to; $i++) {
            if (! $lines[$i]['note'] && preg_match('/^(\d{1,3})\s*(?:(?:تا|و)\s*\d{1,3}\s*)?[-ـ–—.]\s*(?!\d)/u', $lines[$i]['digits'], $m) && (int) $m[1] > $part && (int) $m[1] <= $part + 4) {
                return $i;
            }
        }

        return $to;
    }

    /**
     * The volume's lines, and its entries by number.
     *
     * @return array{lines: list<array>, entries: array<int, list<array>>}
     */
    public static function read(array $pages): array
    {
        $lines = [];
        foreach ($pages as $page => $text) {
            $note = false;
            foreach (preg_split('/\R/u', (string) $text) as $line) {
                if (($line = trim($line)) !== '') {
                    $note = $note || $line === '---';
                    $lines[] = ['page' => (int) $page, 'text' => $line, 'note' => $note, 'digits' => trim(preg_replace(['/\s*\[؟\]/u', '/[\x{200c}\x{200d}]+/u'], ['', ' '], Format::digits($line)))];
                }
            }
        }
        $works = count(array_filter($lines, fn ($l) => preg_match('/^مجموعه\s*:\s*' . self::KIND . '\s*\d/u', $l['digits']))) >= 3;

        return ['lines' => $lines, 'entries' => $works ? self::byWork($lines) : self::byNumber($lines)];
    }

    /** The entries of a volume in the order of its numbers. */
    private static function byNumber(array $lines): array
    {
        $found = $photographs = [];
        $photo = false;
        foreach ($lines as $i => $line) {
            // the list of photographs at the end of microfilms 3 counts from 1
            $photo = $photo || preg_match('/^فهرست عکس/u', $line['digits']);
            if ($photo) {
                if (! $line['note'] && preg_match('/^(\d{1,5})\s*((?:،|تا|و\s*\d|-\s*\d{3}|\(\d|\p{L}).*)$/u', $line['digits'], $m)
                    && (! $photographs || $line['page'] - $lines[end($photographs)[0]]['page'] <= 3)) {
                    $photographs[] = [$i, (int) $m[1], true, '', $m[2]];
                }

                continue;
            }
            if (! $line['note'] && preg_match(self::HEAD, $line['digits'], $m) && ($m[1] !== '' || $m[2] !== '' || strlen($m[4]) >= 4)
                && ($m[1] !== '' || preg_match('/^(?:$|[،:؛,=-]|ـ|(?:تا|و)\s*\d|\p{L})/u', $m[5]))) {
                $found[] = [$i, (int) $m[4], $m[1] !== '', trim($m[3]), $m[5]];
            }
        }
        // without a star, a year or a number of another catalogue is told by its neighbours
        $marks = array_values(array_filter($found, function ($f, $k) use ($found) {
            if ($f[2] || (isset($found[$k - 1]) && levenshtein((string) ($found[$k - 1][1] + 1), (string) $f[1]) === 1)) {
                return true;
            }
            $near = array_filter([...array_slice($found, max(0, $k - 4), min(4, $k)), ...array_slice($found, $k + 1, 4)], fn ($o) => abs($o[1] - $f[1]) <= 40);

            return count($near) >= 4;
        }, ARRAY_FILTER_USE_BOTH));
        [$photographs, $meant] = self::rising($photographs);
        $marks = [...$marks, ...$photographs];
        $aliases = collect(Marked::withMisprints(array_map(fn ($f) => [$f[0], $f[1]], array_slice($marks, 0, count($marks) - count($photographs)))))->keyBy(0);
        $entries = [];
        $titled = null;
        foreach ($marks as $k => [$i, $n, , $before, $after]) {
            $next = $marks[$k + 1][0] ?? null;
            if ($next === null) {
                // what follows the last copy's page is the volume's end matter
                for ($next = $i + 1; $next < count($lines) && $lines[$next]['page'] === $lines[$i]['page']; $next++);
            }
            $numbers = [$n];
            if (isset($aliases[$i][2])) {
                $numbers[] = $aliases[$i][2];
            }
            $numbers = [...$numbers, ...($meant[$i] ?? [])];
            // «۵۴۰۳ تا ۵۴۰۷», «۸۱۱۹-۸۱۲۰», «۸۰۳۲-۳», «۳ - ۸۱۸۰», «۱۳و۳۲»
            foreach ($numbers as $number) {
                array_push($numbers, ...self::films((string) $number, preg_match('/^(\d{1,2})/', $before, $m) ? '-' . $m[1] : $after));
            }
            // the description of the copy, broken by the page's end
            $copy = [$i, $i];
            if (preg_match('/^(?:تا|و|[-ـ–])?\s*\d*\s*[،:؛,-]?\s*(?:شکسته\s*)?(?:خط|به خط|نسخ|نستعلیق|تعلیق|ثلث|رقاع|دیوانی|سیاق|کوفی|مغربی|نستعلیقی|رقعی)(?!\p{L})/u', $after)
                || (preg_match('/\d\s*گ/u', $after) && preg_match('/کاغذ|جلد/u', $after) && ! preg_match('/^[^،]{0,40}:/u', $after))) {
                $copy[1] = $i + 1;
                if ($i + 1 < $next && $lines[$i + 1]['page'] > $lines[$i]['page'] && ! preg_match('/[.)]\s*$/u', $lines[$i]['digits']) && preg_match('/کاغذ|جلد|\d\s*[گس]|×|^.{0,30}(?:ربعی|وزیری|بغلی|خشتی|رحلی|بیاضی|رقعی)/u', $lines[$i + 1]['digits'])) {
                    $copy[1]++;
                }
            }
            $entry = [
                'body' => [$copy[1], $next], 'copy' => $copy, 'collected' => true, 'title' => null,
                'page_start' => $lines[$i]['page'], 'page_last' => $lines[$next - 1]['page'],
            ];
            foreach (array_unique($numbers) as $number) {
                $entries[$number][] = $entry;
            }
        }

        return $entries;
    }

    /**
     * The longest run of marks whose numbers rise, and the marks off it that a misprint of one digit or two explains,
     * each with the numbers it may stand for: «۷۹۴۱» between 7117 and 7143.
     *
     * @return array{0: list<array>, 1: array<int, list<int>>}
     */
    private static function rising(array $marks): array
    {
        $length = $prev = $run = $meant = [];
        foreach ($marks as $k => $mark) {
            [$length[$k], $prev[$k]] = [1, null];
            for ($j = 0; $j < $k; $j++) {
                if ($marks[$j][1] < $mark[1] && $length[$j] + 1 > $length[$k]) {
                    [$length[$k], $prev[$k]] = [$length[$j] + 1, $j];
                }
            }
        }
        for ($k = $length ? array_search(max($length), $length) : null; $k !== null; $k = $prev[$k]) {
            array_unshift($run, $k);
        }
        $kept = [];
        foreach ($marks as $k => $mark) {
            if (in_array($k, $run, true)) {
                $kept[] = $mark;
                $low = $mark[1];

                continue;
            }
            $high = $marks[array_values(array_filter($run, fn ($r) => $r > $k))[0] ?? -1][1] ?? null;
            $number = (string) $mark[1];
            if (! isset($low) || $high === null || strlen($number) < 4 || ! preg_match('/^(?:،|تا|و)/u', $mark[4])) {
                continue;
            }
            $near = array_filter($high - $low > 1 ? range($low + 1, $high - 1) : [], fn ($n) => levenshtein((string) $n, $number) === 1 || count_chars((string) $n, 1) == count_chars($number, 1));
            if ($near) {
                $kept[] = $mark;
                $meant[$mark[0]] = array_values($near);
            }
        }

        return [$kept, $meant];
    }

    /** The entries of the first volume of microfilms: the films under each work, then the collected volumes. */
    private static function byWork(array $lines): array
    {
        $entries = $marks = [];
        foreach ($lines as $i => $line) {
            if ($line['note']) {
                continue;
            }
            if (preg_match(self::COLLECTED, $line['digits'], $m)) {
                $marks[] = [$i, 'volume', self::films($m[1], $m[2])];
            } elseif (preg_match('/^(?:\*|فیلم\s|ف\s*\d{2,4}\s*(?:،|و\s*\d))/u', $line['digits'])) {
                $films = [];
                // «* فیلم کتابخانۀ ملی، (ف۱۲۸۲ و ۱۲۸۳) ع۱۷۶۳ .»
                for ($rest = mb_substr($line['digits'], 0, 90); preg_match('/(?:^\*\s*|(?<!\p{L})' . self::KIND . '\s*)(?:\d{1,2}\/)?(\d{1,5})(?!\d)(.*)$/u', $rest, $m); $rest = $m[2]) {
                    $films = [...$films, ...self::films($m[1], $m[2])];
                }
                $volume = preg_match('/^ف/u', $line['digits']) && preg_match('/^1\s*[-ـ]/mu', implode("\n", array_column(array_slice($lines, $i + 1, 4), 'digits')));
                $marks[] = [$i, $volume ? 'volume' : 'film', array_unique($films)];
            }
        }
        $title = null;
        foreach ($marks as $k => [$i, $type, $films]) {
            $before = $marks[$k - 1][0] ?? -1;
            $next = $marks[$k + 1][0] ?? min(count($lines), $i + 40);
            if ($type === 'volume') {
                $entry = ['body' => [$i + 1, $next], 'copy' => [$i, $i + 1], 'collected' => true, 'title' => null];
            } else {
                // the title is the last line before the film that names a work; none, and it is another film of the same
                for ($j = $i - 1; $j > $before; $j--) {
                    if (self::isTitle($lines, $j)) {
                        $title = [$j, $i];

                        break;
                    }
                }
                if ($title === null || $title[0] < $before && $marks[$k - 1][1] === 'volume') {
                    $title = [$i, $i];
                }
                // its notes, down to the next work's title
                for ($end = $i + 1; $end < $next && ! self::isTitle($lines, $end); $end++);
                $entry = ['body' => $title, 'copy' => [$i, $i + 1], 'notes' => [$i + 1, $end], 'collected' => false, 'title' => $title[0]];
            }
            $entry += ['page_start' => $lines[$i]['page'], 'page_last' => $lines[max($entry['body'][1], $entry['copy'][1], $entry['notes'][1] ?? 0) - 1]['page']];
            foreach ($films as $film) {
                $entries[$film][] = $entry;
            }
        }

        return $entries;
    }

    /** «۱۷۲۵ و ۱۷۲۶», «۲۸۵۹-۶۱». */
    private static function films(string $first, string $after): array
    {
        $films = [(int) $first];
        $after = preg_replace('/^\s*،\s*(?=\(ج)/u', ' ', $after);
        while (preg_match('/^\s*(?:\([^()]{1,9}\)\s*)?(و|تا|[-ـ–])\s*' . self::KIND . '?\s*(\d{1,5})(?![\d\/])(.*)$/u', $after, $m)) {
            $last = end($films);
            $number = $m[1] !== 'و' && strlen($m[2]) < strlen((string) $last) ? (int) (substr((string) $last, 0, -strlen($m[2])) . $m[2]) : (int) $m[2];
            $films = $m[1] !== 'و' && $number > $last && $number - $last <= 30 ? [...$films, ...range($last + 1, $number)] : [...$films, $number];
            $after = $m[3];
        }

        return $films;
    }

    /** «دیوان : نصیبی .», «لیلی و مجنون (…) : نظامی»: a work's title, with its author after a colon, or a short line. */
    private static function isTitle(array $lines, int $i): bool
    {
        $text = $lines[$i]['digits'];
        if ($lines[$i]['note'] || ! preg_match('/^[\p{L}«(]/u', $text) || preg_match('/^(?:آغاز|انجام|پایان|بنگرید|نیز|چاپ|در |از |این |همین |همان |فهرست |نشریه |ص |ش |چنین |دارای)/u', $text)) {
            return false;
        }

        return (bool) preg_match('/^[^:\d]{2,110}:(?!\s*\d)/u', $text) || (mb_strlen($text) < 60 && ! preg_match('/\d/', $text) && preg_match('/^\*/u', $lines[$i + 1]['digits'] ?? ''));
    }

    private static function letters(string $text): string
    {
        return preg_replace(['/[\s\x{200c}ـ]+/u', '/^ال/u'], '', strtr($text, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا']));
    }
}
