<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * The volumes of the Majlis catalogue that do not head an entry with the shelfmark alone (step 14.937); each cataloguer
 * had a print of their own, told by format(), and ShelfmarkHeadedCatalogueExtractor hands them over.
 *
 * The number stands at the head of the account:
 * - vol. 4: «۱۲۸۴ (۱۲۸۳)», the number of the text and of the volume that holds it; the copy is «قطع … شمارۀ دفتر ۱۴۴۰۴»;
 * - vols 5, 6 and 18: at the end of the title, «حاشیۀ شرح تجرید ۱۷۳۸», or in the line below it;
 * - vols 39 and 51: «۱۰۳ || مجموعه», and the copy ends in «(ثبت ۲۱۱۸۲۶)».
 *
 * Or the work comes first, and under its account the copies, each with its number, «[۶۲]», of a treatise «[۴/۶۱]»
 * (vol. 7), «۲۸۳» (vol. 21), its description and the register number that closes it. Vol. 3 is the other way round: the
 * number «۸۳۴», the copy to its register number, and then the work (step 14.987).
 */
class EarlyMajlisCatalogueExtractor extends LinedCatalogueExtractor
{
    /** What tells the print of a volume, with how many times it must stand there. */
    private const FORMATS = [
        'barred' => ['/^\s*\d{1,5}\s*\|\|/mu', 50],
        'grouped' => ['/^\s*\d{4}\s*\(\s*\d{4}\s*\)\s*$/mu', 60],
        'sized' => ['/^\s*[\d\/]+\s*در\s*[\d\/]+\s*سانتی/mu', 100],
        'specified' => ['/^\s*(?:فهرست\s*)?مشخصات\s*نسخ/mu', 80],
        'measured' => ['/^\s*\p{L}[^\d\n:.،]{4,50}\s\d{1,2}\s*$(?=(?s:.{20,6000}?)^\s*خط\s.*اندازه\s*نوشته)/mu', 14],
        'leaves' => ['/شمار[هۀ]\s*برگها.*شمار[هۀ]\s*دفتر/mu', 150],
        'bracketed' => ['/^\s*\[\s*\d{1,3}(?:\s*\/\s*\d{1,3})?\s*\]\s*$/mu', 100],
        'registered' => ['/ثبت\s*قدیم\s*:?\s*\d+.{0,20}جدید/mu', 80],
    ];

    /** The number at the head of an account, in the prints that begin with it. */
    private const HEADS = [
        'barred' => '/^(\d{1,5})\s*(?:\|\|?|\/\/)/u',
        'grouped' => '/^(\d{4})\s*(?:\(\s*(\d{4})\s*\))?$/u',
        'sized' => '/^(?:\D.{0,80}?[^\d\/.:،]\s*)?\(?(2\d{3})\)?\W{0,2}$/u',
        'specified' => '/^(?:\D.{0,80}?[^\d\/:،]\s*)?\(?(1[4-9]\d\d|20\d\d)\)?\W{0,2}$/u',
        'measured' => '/^(?:\D[^.،]{1,60}?\s+)?(\d{1,2})$/u',
    ];

    /** The same without its sign, known by the register number that closes the copy above. */
    private const AFTER = [
        'barred' => '/^(\d{1,5})\s+(?=\p{L})/u',
        'grouped' => '/^\(\s*\d\s*\)\s*' . self::DASH . '\s*(\d{4})$/u',
    ];

    /** The number of a copy, in the prints that give the work first. */
    private const NUMBERS = [
        'leaves' => '/^(?|[\[(]?\s*(\d{3,4})\s*(?:\/\s*(\d{1,3}))?\s*[\])]?|(\d{3,4})\s*و\s*\d{3,4}()|شمار[هۀ]\s*(\d{3,4})(?!\d)()\s*(?:' . self::DASH . '\s*)?[\p{L}(].{0,60})$/u',
        'bracketed' => '/^[\[(]\s*(?:(?<part>\d{1,3})\s*\/\s*)?(?<number>\d{1,3})\s*[\])]$/u',
        'registered' => '/^\(?\s*(?:مرقع\s*)?(\d{1,3})\s*\)?$/u',
    ];

    /** Where the description of the copy begins. */
    private const COPIES = [
        'barred' => '/^(?:خط|کاتب|تاریخ(?:\s*کتابت)?|عنوان|عناوین|جلد)(?:\s*:|\s*و\s*نشان)/u',
        'grouped' => '/^(?:قطع|طول|خط\s*:)/u',
        'sized' => '/^[\d\/\s]+در\s*[\d\/\s]+\s*سانتی/u',
        'specified' => '/^(?:(?:فهرست\s*)?مشخصات\s*نسخ|نسخه\s*(?:ای\s*)?(?:ایست|است|ش\s*:)|این\s*نسخه|قطع\s*:)/u',
        'measured' => '/^خط\s*' . self::SCRIPTS . '/u',
    ];

    /** The register number, the end of a copy. */
    private const REGISTER = '/(?:دفتر|ثبت|جدید)\D{0,14}\d{3,6}\D{0,4}$/u';

    private const TITLE = '/^.{2,90}\(\s*(?:عربی|فارسی|ترکی|اردو|گیلکی|کردی)[^()]{0,20}\)\W*$/u';

    /** Which of the prints a volume has, or none of them. */
    public static function format(array $pages): ?string
    {
        $text = Format::digits(implode("\n", $pages));
        foreach (self::FORMATS as $format => [$pattern, $least]) {
            if (preg_match_all($pattern, $text) >= $least) {
                return $format;
            }
        }

        return null;
    }

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        $mark = $pages ? self::shelfmark($shelfmark) : null;
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $here = array_filter($copies[$mark['number']] ?? [], fn ($c) => $page >= $c['first'] && $page <= ($mark['part'] !== null ? $c['reach'] ?? $c['last'] : $c['last']));
        // the treatise that has an account of its own goes before the volume it is in
        $own = array_filter($here, fn ($c) => $mark['part'] !== null && $c['part'] === $mark['part']);
        $here = $own ?: array_filter($here, fn ($c) => $c['part'] === null || $mark['part'] === null || $c['group']) ?: [];
        if (! $here) {
            return null;
        }
        $score = fn ($c) => self::score($hints, self::join($lines, array_slice($c['body'], 0, 5)) ?? '');
        usort($here, fn ($a, $b) => $score($b) <=> $score($a) ?: abs($lines[$a['at']]['page'] - $page) <=> abs($lines[$b['at']]['page'] - $page));
        $copy = $here[0];
        [$body, $description] = [$copy['body'], $copy['copy']];
        if ($mark['part'] !== null && $copy['part'] === null && ! ($copy['group'] && $score($copy))) {
            $item = null;
            foreach ([$body, $description] as $place) {
                $item ??= $place ? self::treatise($lines, $place[0], end($place) + 1, $mark['part'], $hints) : null;
            }
            if (isset($copy['reach']) && ! $item && $mark['part'] === 1 && $body && ($second = self::treatise($lines, $body[0], end($body) + 1, 2, $hints))
                && $second[0] > $body[0]) {
                $item = [$body[0], $second[0]]; // the first treatise printed without its number (858)
            }
            if (isset($copy['reach']) && ! ($item && preg_match('/\(\s*ص[^()]*دفتر/u', $lines[$item[0]]['digits']))) {
                // «(ص ۲۱ - ۲۳ دفتر)» beside the number: the copy's own treatise; else vol. 3 numbers the poems
                // of a poet, not those of the copy: the one of this title
                $item = self::titled($lines, [$body, $description], $hints, $item ? self::score($hints, $lines[$item[0]]['digits']) : 0) ?? $item;
            }
            if ($item) {
                $body = range($item[0], $item[1] - 1);
            } elseif (! empty($hints['strict_part']) || (count($body) > 40 && ! isset($copy['reach']))) {
                return null;
            } elseif (count($body) > 40) {
                $body = []; // a long account of the whole volume: the copy alone, which lists its treatises
            }
        }
        $all = [...$body, ...$description];
        isset($copy['reach']) && sort($all); // vol. 3: the copy stands above its work
        [$start, $end] = [$lines[$all[0]]['page'], $lines[end($all)]['page']];

        return [
            'entry_text' => self::join($lines, $body ?: $description),
            'copy_text' => $body && $description ? self::join($lines, $description) : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $lines[$copy['at']]['page'],
            'entry_number' => null,
        ];
    }

    protected static function copies(array $lines): array
    {
        $format = self::format(array_column($lines, 'digits'));

        return isset(self::HEADS[$format]) ? self::headed($lines, $format) : (isset(self::NUMBERS[$format]) ? self::following($lines, $format) : []);
    }

    /** The numbered item that says most of the title's words, and more than $least, of any number: from, to. */
    private static function titled(array $lines, array $places, array $hints, int $least): ?array
    {
        foreach (array_filter($places) as $place) {
            [$best, $most] = [null, $least];
            for ($n = 1; $n <= 30; $n++) {
                $item = self::treatise($lines, $place[0], end($place) + 1, $n, $hints);
                $score = $item ? self::score($hints, $lines[$item[0]]['digits']) : 0;
                [$best, $most] = $score > $most ? [$item, $score] : [$best, $most];
            }
            if ($best) {
                return $best;
            }
        }

        return null;
    }

    /** The prints where the number heads the account. */
    private static function headed(array $lines, string $format): array
    {
        $all = $groups = [];
        foreach ($lines as $i => $line) {
            $closed = $i > 0 && preg_match(self::REGISTER, $lines[$i - 1]['digits']);
            if ((preg_match(self::HEADS[$format], $line['digits'], $m) || $closed && preg_match(self::AFTER[$format] ?? '/^$/', $line['digits'], $m)) && ($format === 'barred' || ! preg_match('/^(?:مشخصات|فهرست)|(?<!\p{L})(?:ثبت|دفتر|تاریخ|سال|سنۀ|سنه|شمارۀ|شماره|ش|م|ص|ج)\W*\d+\W*$/u', $line['digits']))) {
                $all[] = [$i, (int) $m[1]];
                $groups[$i] = isset($m[2]) ? (int) $m[2] : null;
            }
        }
        $marks = self::growing($all);
        if ($format === 'measured' && ($marks[0][1] ?? 1) > 1) {
            array_unshift($marks, [0, 1]); // vol. 18 opens in the middle of its first copy
        } elseif ($format !== 'measured') {
            $marks = self::repaired($marks, $all);
            // vol. 5 gives a treatise the number of its volume, vol. 4 ends in what it had left out: these do not grow
            $known = array_column($marks, 0, 0);
            $within = [min(array_column($marks, 1) ?: [0]), max(array_column($marks, 1) ?: [0])];
            foreach (in_array($format, ['specified', 'grouped'], true) ? $all : [] as [$i, $number]) {
                if (! isset($known[$i]) && $number >= $within[0] && $number <= $within[1]) {
                    $marks[] = [$i, $number];
                }
            }
            sort($marks);
        }
        $copies = $heads = [];
        foreach ($marks as $k => [$i]) {
            // the title in the lines above its number, down from the register number that closes the copy before it
            $heads[$k] = $i;
            for ($j = $i - 1; ! in_array($format, ['barred', 'grouped'], true) && $j >= max($i - 3, ($marks[$k - 1][0] ?? -1) + 1); $j--) {
                if (preg_match(self::REGISTER, $lines[$j]['digits'])) {
                    $heads[$k] = $j + 1;
                }
            }
            if ($heads[$k] === $i && preg_match('/^\W*\d+\W*$/u', $lines[$i]['digits']) && ! in_array($format, ['barred', 'grouped'], true) && $i > 0 && mb_strlen($lines[$i - 1]['digits']) < 80) {
                $heads[$k] = $i - 1;
            }
        }
        foreach ($marks as $k => [$i, $number]) {
            $from = $heads[$k];
            $to = $heads[$k + 1] ?? self::finish($lines, $i + 1);
            for ($j = $i + 1; ! isset($heads[$k + 1]) && $j < $to; $j++) {
                if (preg_match(self::REGISTER, $lines[$j]['digits']) || $format === 'measured' && preg_match(self::COPIES[$format], $lines[$j]['digits'])) {
                    $to = $j + 1; // the last copy: what follows it is the volume's end matter
                    break;
                }
            }
            for ($j = $i + 2; $format === 'specified' && $j < $to; $j++) {
                if (preg_match(self::REGISTER, $lines[$j - 1]['digits']) && preg_match('/^\p{L}[^:،.]{3,60}\s\d{4}$/u', $lines[$j]['digits'])) {
                    $to = $j; // the next title, its number misprinted: «الاصول الآصفیه ۱۱۷۱» for 1711
                }
            }
            for ($split = $i + 1; $split < $to && ! preg_match(self::COPIES[$format], $lines[$split]['digits']); $split++);
            if ($format === 'measured' && $to - $split > 40) {
                $to = $split + 1; // the list of printed books after the first collection of vol. 18
            }
            if ($split === $to) {
                for ($j = $i + 1; $j < $to && ! preg_match(self::REGISTER, $lines[$j]['digits']); $j++);
                $split = min($j, $to);
            }
            $copy = ['at' => $i, 'body' => range($from, max($from, $split - 1)), 'copy' => $split < $to ? range($split, $to - 1) : [],
                'first' => $lines[$from]['page'], 'last' => $lines[$to - 1]['page'], 'part' => null, 'group' => $format === 'specified'];
            $group = $groups[$i] ?? null;
            if ($group && ! $copy['copy']) {
                $copy['copy'] = $copies[$group][0]['copy'] ?? []; // «در همان مجموعۀ بالا»
            }
            $copies[$number][] = $copy;
            if ($group && $group !== $number) {
                // Fankha cites it by the volume that holds it too
                $copies[$group][] = ['group' => true] + $copy;
            }
        }

        // vol. 5 closes with treatises that other volumes describe: the title, then «… ش ۱۴۰۴/۴ ص ۵۸-۸۱ …»
        foreach ($format === 'specified' ? $lines : [] as $i => $line) {
            if ($i > 0 && preg_match('/(?<!\p{L})ش\s*:?\s*(1[1-6]\d\d)\s*\/\s*(\d{1,2})\s*ص/u', $line['digits'], $m)) {
                for ($to = $i + 1; $to < count($lines) && $to < $i + 12 && ! preg_match('/(?<!\p{L})ش\s*:?\s*\d{4}\s*\//u', $lines[$to + 1]['digits'] ?? ''); $to++);
                $copies[(int) $m[1]][] = ['at' => $i, 'body' => range($i - 1, min($to, count($lines)) - 1), 'copy' => [], 'first' => $lines[$i - 1]['page'],
                    'last' => $line['page'], 'part' => (int) $m[2], 'group' => false];
            }
        }

        return $copies;
    }

    /** The prints where the copies follow the account of their work, and vol. 3, where they stand above it. */
    private static function following(array $lines, string $format): array
    {
        $marks = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::NUMBERS[$format], $line['digits'], $m) && ! preg_match('/^\W*\d+\W*$/u', $lines[$i + 1]['digits'] ?? '0')) {
                [$number, $part] = $format === 'bracketed' ? [$m['number'], $m['part']] : [$m[1], $m[2] ?? ''];
                $marks[] = [$i, (int) $number, $part === '' ? null : (int) $part, (bool) preg_match('/\p{L}{2}/u', $line['digits'])];
            }
        }
        $copies = $work = $tails = [];
        $done = null;
        foreach ($marks as $k => [$i, $number, $part, $titled]) {
            $next = $marks[$k + 1][0] ?? count($lines);
            $limit = min($next, $i + 150);
            // in vol. 3 the list of the treatises may begin on the register's own line, «جدید ۹۱۲۰ مجموعه ایست شامل :»
            $register = $format === 'leaves' ? '/(?:دفتر|ثبت|جدید)\D{0,14}\d{3,6}(?:\D{0,4}$|\s*مجموعه)|شماره\s*ثبت$/u' : self::REGISTER;
            for ($to = $i + 1; $to < $limit && ! preg_match($register, $lines[$to]['digits']); $to++);
            if ($to < $limit) {
                $to++;
            } elseif ($format === 'leaves' && $part !== null) {
                // «(۸۱۷/۴)», a treatise with an account of its own: up to the title, the first short line that is no verse
                // and ends no sentence
                for ($to = $i + 2; $to < min($next, $i + 8) && (mb_strlen($lines[$to]['digits']) > 60 || preg_match('/\S {2,}\S|[.:]\s*$/u', $lines[$to]['text'])); $to++);
                $to = min($to, $next);
            } else {
                // no register number: up to the title of the next work
                for ($to = $i + 2; $to < $limit && ! preg_match(self::TITLE, $lines[$to]['digits']); $to++);
                $to = min($to, $limit < $next ? $i + 4 : $next);
            }
            if ($titled) {
                $work = []; // «مرقع ۴۲» (vol. 21)
            } elseif ($i > ($done ?? 0)) {
                $from = $done ?? max(0, $i - 20);
                for ($far = $format === 'registered' ? 40 : 14; $lines[$i]['page'] - $lines[$from]['page'] > $far; $from++);
                // a work whose copy was not found stands before this one: the last title is its own
                $list = array_filter(range($from, $i - 1), fn ($j) => preg_match('/^مجموعه(?!\p{L})/u', $lines[$j]['digits']) && preg_grep('/^1\s*' . self::DASH . '/u', array_column(array_slice($lines, $j + 1, 12), 'digits')));
                for ($j = $list ? end($list) : $i - 1; ! $list && $j > $from && ! (preg_match(self::TITLE, $lines[$j]['digits']) && ! preg_match('/^\W*\d/u', $lines[$j]['digits'])); $j--);
                $work = range($j, $i - 1);
            }
            $done = $to;
            $copies[$number][] = ['at' => $i, 'body' => $work, 'copy' => range($i, $to - 1), 'part' => $part, 'group' => false,
                'first' => $lines[$work[0] ?? $i]['page'], 'last' => $lines[$to - 1]['page']];
            if ($format === 'leaves') {
                for ($end = $k + 1 < count($marks) ? $next : self::finish($lines, $to); $titled && $lines[$end - 1]['page'] > $lines[$i]['page'] + 12; $end--);
                $tails[] = [$number, array_key_last($copies[$number]), $to < $end ? range($to, $end - 1) : [], $titled];
            }
            if ($part !== null && $format === 'bracketed') {
                // the first pages of vol. 7 write the volume before its treatise, the others after it
                $copies[$part][] = ['part' => $number] + end($copies[$number]);
            }
        }
        // vol. 3 prints the copy first and its work after it, the copies of one work one after another above its account
        $account = [];
        foreach (array_reverse($tails) as [$number, $k, $tail, $titled]) {
            $copy = &$copies[$number][$k];
            if ($titled) {
                // «شمارۀ ۸۱۶ مجموعه» among the additions at the end: the treatises the first part left out
                [$copy['body'], $copy['copy']] = [[], [...$copy['copy'], ...$tail]];
                $copy['reach'] = $lines[end($copy['copy'])]['page'];
                unset($copy);

                continue;
            }
            $account = count($tail) > 1 ? $tail : $account;
            $copy['body'] = $account;
            $copy['reach'] = $account ? $lines[end($account)]['page'] : $copy['last'];
            unset($copy);
        }

        return $copies;
    }
}
