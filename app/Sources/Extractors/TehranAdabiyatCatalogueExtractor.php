<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * The catalogue of the Faculty of Letters of Tehran. In the first volume an account of a work is closed by its shelfmark,
 * a number and the letter of its collection, «[۱۰۲ - ب]», and the copy is described after it: «ش۴ دفتر (۱۳پ-۱۴ر)» for a
 * treatise of a collected volume, or the script, the paper and last the leaves, «۱۱۸گ ۱۸×۲۸ - ۲۰س۱۱×۲۱». The photographs
 * have a number alone. The catalogue of the Faculty of Law is of the same hand
 * and form. The other two volumes (the Hikmat and Kerman collections) are read as the «نشریه» is.
 */
class TehranAdabiyatCatalogueExtractor extends LinedCatalogueExtractor
{
    private const CLOSER = '/^\[\s*(?:ش\s*)?(\d{1,3}(?:\s*(?:و|،|تا|' . self::DASH . ')\s*\d{1,3})*)\s*(?:\/\s*(\d{1,3})\s*)?(?:' . self::DASH . '\s*)?([بجد])?\s*(?:عکس[یي]?)?\s*\]\s*(.*)$/u';

    private const ORDINALS = ['یکم' => 1, 'نخست' => 1, 'اول' => 1, 'دوم' => 2, 'سوم' => 3, 'چهارم' => 4, 'پنجم' => 5, 'ششم' => 6, 'هفتم' => 7, 'هشتم' => 8,
        'نهم' => 9, 'دهم' => 10, 'یازدهم' => 11, 'دوازدهم' => 12, 'سیزدهم' => 13, 'چهاردهم' => 14, 'پانزدهم' => 15, 'شانزدهم' => 16, 'هفدهم' => 17,
        'هجدهم' => 18, 'هیجدهم' => 18, 'نوزدهم' => 19, 'بیستم' => 20];

    /** A line of the description of a copy. */
    private const DESCRIPTION = '/^(?:ش\s*[\d(]|\d+\s*(?:گ|ص|برگ|س)|نسخ|نستعلیق|شکسته|تعلیق|ثلث|خط|بخط|کاغذ|جلد|عکس|در متن|بی.?تاریخ|دفتر|\(?\d{5}|نوشت[هۀ]|مورخ|\.)/u';

    /** The end of the description: leaves and their size. */
    private const LAST = '/\d\s*(?:گ|ص|برگ)\s*[،.(]?\s*\d[\d\/]*\s*[×x]/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if (! isset($pages[$page])) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        if (! $copies) {
            return (new NashriyyeCatalogueExtractor)->extract($pages, $shelfmark, $page, $hints);
        }
        $digits = Format::digits($shelfmark);
        $letter = preg_match('/([بجد])\s*$/u', $digits, $m) ? $m[1] : null;
        preg_match_all('/\d+/', $digits, $m);
        $numbers = array_map('intval', $m[0]);
        if (! $numbers || count($numbers) > 3) {
            return null;
        }
        // «8/208/1 - ج» and «74/6/1 - ب» have a third number, in either order
        $words = max(1, count(array_filter(preg_split('/[^\p{L}]+/u', (string) value($hints['title'] ?? null)), fn ($w) => mb_strlen($w) > 2)));
        $tries = count($numbers) === 3 ? [[$numbers[1], $numbers[0]], [$numbers[0], $numbers[1]]] : [[$numbers[0], $numbers[1] ?? null]];
        foreach ($tries as [$number, $part]) {
            $found = array_filter($copies[$number] ?? [], fn ($c) => $c['letter'] === $letter && $page >= $c['first'] && $page <= $c['last']);
            $score = fn ($c) => self::score($hints, self::join($lines, range($c['from'], $c['to'])));
            $all = fn ($c) => self::score($hints, self::join($lines, range($c['from'], $c['end'])));
            if ($part !== null) {
                // the treatises of one volume in one account, whose shelfmark names the first or none
                $own = fn ($c) => ($o = self::treatise($lines, $c['from'], $c['to'] + 1, $part, $hints)) && self::score($hints, self::join($lines, range($o[0], $o[1] - 1))) > 0;
                $found = array_filter($found, fn ($c) => in_array($part, $c['parts'], true))
                    ?: array_filter($found, $own)
                    ?: array_filter($found, fn ($c) => ! $c['parts'] && $all($c) >= $words / 2);
            }
            if ($found) {
                $rank = fn ($c) => [(int) (($hints['shelfmark_page'] ?? null) === $lines[$c['at']]['page']), $score($c)];
                usort($found, fn ($a, $b) => $rank($b) <=> $rank($a) ?: $a['at'] <=> $b['at']);
                $copy = $found[0];
                // the treatises of one volume in one account
                $own = $part !== null && $copy['parts'] !== [$part] ? self::treatise($lines, $copy['from'], $copy['to'] + 1, $part, $hints) : null;
                if ($own) {
                    [$copy['from'], $copy['to']] = [$own[0], $own[1] - 1];
                    $copy['first'] = $lines[$own[0]]['page'];
                }

                return [
                    'entry_text' => self::join($lines, range($copy['from'], $copy['to'])),
                    'copy_text' => self::join($lines, range($copy['at'], $copy['end'])),
                    'page_start' => $copy['first'],
                    'page_end' => $copy['last'] > $copy['first'] ? $copy['last'] : null,
                    'shelfmark_page' => $lines[$copy['at']]['page'],
                    'entry_number' => null,
                ];
            }
        }

        return null;
    }

    protected static function copies(array $lines): array
    {
        $marks = $copies = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::CLOSER, $line['digits'], $m)) {
                preg_match_all('/\d+/', $m[1], $numbers);
                $marks[] = [$i, array_map('intval', $numbers[0]), ($m[3] ?? '') ?: null, array_map('intval', array_filter([$m[2] ?? '']))];
            }
        }
        if (count($marks) < 60) {
            return [];
        }
        $work = null;
        foreach ($marks as $k => [$i, $numbers, $letter, $parts]) {
            $from = $k ? $end + 1 : max(0, $i - 12);
            // no account between two shelfmarks: another copy of the same work
            if ($work === null || $from < $i) {
                $work = [$from, max($from, $i - 1)];
            }
            $end = self::ending($lines, $i, $marks[$k + 1][0] ?? self::finish($lines, $i + 1));
            for ($n = $i; ! $parts && $n <= min($end, $i + 3); $n++) {
                // the Faculty of Law: «شمارۀ سوم دفتر است و بخط نستعلیق»
                if (preg_match('/شمار[هۀة]\s*(?:(\d{1,3})|(\p{L}+?))(?:ا?ست)?\s*(?:این\s*)?دفتر/u', $lines[$n]['digits'], $m) && ($own = (int) $m[1] ?: self::ORDINALS[$m[2] ?? ''] ?? null)) {
                    $parts = [$own];
                }
            }
            foreach ($parts ? [] : range($i, min($end, $i + 2)) as $n) {
                if (preg_match('/(?:^|\]\s*)ش\s*(\d{1,3}(?:\s*(?:و|تا|' . self::DASH . ')\s*\d{1,3})*)/u', $lines[$n]['digits'], $m)) {
                    preg_match_all('/\d+/', $m[1], $all);
                    $parts = array_map('intval', $all[0]);
                    // «ش۱ - ۱۶ دفتر»
                    $parts = count($parts) === 2 && ! str_contains($m[1], 'و') && $parts[1] > $parts[0] ? range(...$parts) : $parts;
                    break;
                }
            }
            foreach ($numbers as $number) {
                $copies[$number][] = ['letter' => $letter, 'parts' => $parts, 'from' => $work[0], 'to' => $work[1], 'at' => $i, 'end' => $end,
                    'first' => $lines[$work[0]]['page'], 'last' => $lines[$end]['page']];
            }
        }

        return $copies;
    }

    /** The last line of the description that opens at $i, before the next shelfmark at $next. */
    private static function ending(array $lines, int $i, int $next): int
    {
        $end = null;
        for ($k = $i; $k < $next && $end === null; $k++) {
            $end = preg_match(self::LAST, $lines[$k]['digits']) ? $k : null;
        }
        if ($end === null) {
            // a treatise, or a photograph: to the full stop that a title follows
            for ($end = $i, $k = $i + 1; $k < $next; $k++) {
                $text = $lines[$k]['digits'];
                $opens = preg_match('/^از\s?\p{L}|^(?:این|در این|رساله|ترجمه)/u', $lines[$k + 1]['digits'] ?? '');
                if ((($k > $i + 1 && preg_match('/[.)]\s*$/u', $lines[$k - 1]['digits'])) || $opens) && preg_match('/^(?!اغاز|آغاز|انجام|پایان|چنین|سپس|پس\s|در\s|از)\p{L}/u', $text)
                    && ! preg_match(self::DESCRIPTION, $text) && mb_strlen($text) < 70 && ! preg_match('/\.\s*$/u', $text)) {
                    break;
                }
                $end = $k;
            }
        }
        while ($end + 1 < $next && preg_match(self::DESCRIPTION, $lines[$end + 1]['digits'])) {
            $end++;
        }

        return $end;
    }
}
