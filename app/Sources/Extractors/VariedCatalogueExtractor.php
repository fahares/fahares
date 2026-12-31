<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * Catalogues that name the shelfmark in words or in a place of their own (step 14.959); format() tells the print of a volume.
 *
 * A record for each copy, from one heading to the next, with the shelfmark in it:
 * - row: «شماره ردیف ۴۸۰ ثبت ۹۷۳» (Shahcheragh 1, 2); special: «شماره اختصاصی ۱۳۴/۷-ع» (Melli Fars); section: «شماره بخش : ۸۶۸۸»;
 * - entitled: «(۱۰۲)», then «حاشیه بر شرح تجرید عربی شماره ۲۵۱» (Tarbiat); library: «(۳۱۲)» … «نمرۀ کتابخانه (۱۸۹۶)» (Sepahsalar 1);
 * - shelved: «۲۳۴», the title, «(۱۳۱)» (Jalili); abridged: «۴۸۲» … «ت.ک.» … «ج . تیماج» (Nurbakhsh 2); leading: «۸۱۲۲ مجموعه» (Majlis 27).
 * - exhibited: «(۴۰) دیوان …», and the documents «۴۴», «حسام‌السلطنه …», «خط : …» (the exhibition list of Nashriyye 1).
 *
 * Or the work first and its copies below it, each with its number:
 * - dashed: «۲۵۲ - این نسخه …» (Imam Asr, Shahcheragh 3); shown: «* ش ۲۹۷، رحلی …»; ended: «* نسخ …، ربعی (۱۱۰۳/۶) .»; below: «۴۷۹» (Majlis 24).
 */
class VariedCatalogueExtractor extends LinedCatalogueExtractor
{
    private const LANGUAGE = '(?:عربی|فارسی|ترکی|اردو|فرانسه|انگلیسی)';

    /** What tells the print, with how many times it must stand in the volume. */
    private const FORMATS = [
        'row' => ['/^\s*شمار[هۀ]\W*ردیف\D{0,3}\d+\W*ثبت/mu', 100],
        'special' => ['/^\s*شمار[هۀد]\s*اختصاصی/mu', 100],
        'section' => ['/^\s*شمار[هۀ]\s*بخش\s*:/mu', 100],
        'library' => ['/نمر.{0,2}\s*کتابخانه\s*\(\s*\d/mu', 200],
        'entitled' => ['/^.{2,90}' . self::LANGUAGE . '.{0,20}شمار[هۀ]\s*\(?\d+\)?\W*$/mu', 100],
        'abridged' => ['/^\s*ت\s*\.\s*[کك]\s*\./mu', 100],
        'shelved' => ['/^\s*\d{1,3}\s*\n.{2,120}\n\s*\(\s*\d{1,3}(?:\/\d+)?\s*\)\s*$/mu', 100],
        'leading' => ['/^\s*\[\s*ثبت\s*:\s*\d+/mu', 80],
        'below' => ['/^\s*\d{1,4}\s*\n\s*این\s*نسخه\s/mu', 200],
        'shown' => ['/^\s*\*\s*ش\s*(?:ض\s*)?\d+/mu', 200],
        'ended' => ['/^\s*\*.*\(\s*\d+(?:\s*\/\s*\d+)?\s*\)\s*\.?\s*$/mu', 400],
        'exhibited' => ['/^\s*(?:\(\s*\d{1,3}\s*\).{3,90}|\d{1,3}\s*\n.{3,90})\n\s*(?:ب?خط)\s*[:ّ\p{L}]/mu', 60],
        'dashed' => ['/^\s*\d{1,4}\s*(?:\/\s*\d+\s*)?' . self::DASH . '+\s*(?:این\s*نسخه|سال\s*\d|قرن\s*\d|خط\s)/mu', 100],
    ];

    /** The line a record begins with. */
    private const HEADS = [
        'row' => '/^شمار[هۀ]\W*(?:ردیف|ثبت\s*\d+\s*ثبت)/u',
        'special' => '/^شمار[هۀد]\s*اختصاصی/u',
        'section' => '/^شمار[هۀ]\s*(?:میکرو\s*فیلم)/u',
        'library' => '/^[(\[]\s*(\d{1,4})\s*[)\]]/u',
        'entitled' => '/^\(\s*(\d{1,4})\s*\)$/u',
        'abridged' => '/^\W{0,2}(\d{1,4})\W{0,2}$/u',
        'shelved' => '/^(\d{1,3})$/u',
        'leading' => '/^(\d{4})\s+(?=[\p{L}\[«])/u',
        'exhibited' => '/^\(\s*(\d{1,3})\s*\)\s*\p{L}/u',
    ];

    /** The shelfmark in it: the number, the treatise, or the last number of several. */
    private const MARKS = [
        'row' => '/(?:^|\d\W{1,5})ثبت\D{0,4}(?<number>\d+)(?:\s*(?:تا|و)\s*(?<last>\d+))?/u',
        // «شماره اختصاصی», and «۶۱۳» on the line below it
        'special' => '/^(?:شمار[هۀد]\s*اختصاصی\D{0,4})?(?<number>\d{1,3})(?:\s*(?:تا|و)\s*(?<last>\d+))?(?!\d)/u',
        'section' => '/^شمار[هۀ]\s*بخش\D{0,4}(?<number>\d+)/u',
        'library' => '/نمر.{0,2}\s*(?|کتابخانه\s*\(\s*(?<number>\d+)|\(\s*(?<number>\d+)\s*\)\s*کتابخانه)/u',
        'entitled' => '/(?:' . self::LANGUAGE . '|شمار[هۀ]?).{0,20}?\(?(?<number>\d+)\)?\W*$/u',
        'abridged' => '/^\W{0,2}(?<number>\d{1,4})\W{0,2}$/u',
        'shelved' => '/^\(\s*(?<number>\d{1,3})(?:\s*\/\s*(?<part>\d{1,3}))?\s*\)$/u',
        'leading' => '/^(?<number>\d{4})\s+(?=[\p{L}\[«])/u',
        'exhibited' => '/^\(?\s*(?<number>\d{1,3})/u',
        'below' => '/^(?<number>\d{1,4})$/u',
        'shown' => '/^(?:\*|مجموع[هۀ])\s*ش\s*(?:ض\s*)?(?<number>\d+)(?:\s*\/\s*(?<part>\d+))?/u',
        'ended' => '/\(\s*(?<number>\d+)(?:\s*\/\s*(?<part>\d+))?\s*\)\s*\.?$/u',
        'dashed' => '/^(?:ض\s*)?(?<number>\d{1,4})(?:\s*\/\s*(?<part>\d{1,4}))?\s*(?:' . self::DASH . ')+\s*(?=\S.{8})/u',
    ];

    /** How many lines of a record are looked at for its shelfmark. */
    private const REACH = ['row' => 3, 'special' => 2, 'section' => 4, 'entitled' => 4, 'shelved' => 5];

    /** Where the description of the copy begins in a record. */
    private const COPIES = [
        'row' => '/^(?:جلد\s*[،:,]|(?:اندازۀ|اندازه)\s|عدد\s*(?:اوراق|صفحات|سطور))/u',
        'special' => '/^(?:جلد\s|اندازه\s|عدد\s*(?:اوراق|سطور))/u',
        'library' => '/^(?:جلد\s|کاغذ\s|عد[هۀ]\s*اوراق)/u',
        'entitled' => '/^(?:نام\s*نویسنده|نویسنده|تاریخ\s*(?:کتابت|تحریر)|(?:این\s*نسخه\s*)?(?:به\s*|ب)?خط\s)/u',
        'abridged' => '/^ج\s*\./u',
        'shelved' => '/^(?:(?:به\s*|ب)?خط\s|' . self::SCRIPTS . '\s)/u',
        'section' => '/^.{0,60}(?:به\s*|ب)?خط\s/u',
        'leading' => '/^(?:(?:به\s*|ب)?(?:خط\s*:?\s*)?' . self::SCRIPTS . '(?!\p{L})|\d+\s*(?:برگ|گ)(?!\p{L}))/u',
    ];

    /** «ف ۴», «ف۳ رساله اسرار الطالبین», «ف ۴ـ متن»: the treatises of Shahcheragh and Melli Fars. */
    private const PIECE = '/^ف\s*(\d{1,2})(?:\W*$|[\s\-ـ–]+\p{L})/u';

    private const TITLE = '/^(?![=*]).{2,160}[(（][^()]*' . self::LANGUAGE . '[^()]*\)?\W*$/u';

    /** @var array{0: array, 1: ?string}|null the pages of one volume and its print */
    private static ?array $known = null;

    public static function format(array $pages): ?string
    {
        if ((self::$known[0] ?? null) !== $pages) {
            self::$known = [$pages, self::recognize($pages)];
        }

        return self::$known[1];
    }

    private static function recognize(array $pages): ?string
    {
        $text = preg_replace('/[\x{200c}\x{200d}]+/u', ' ', Format::digits(implode("\n", $pages)));
        foreach (self::FORMATS as $format => [$pattern, $least]) {
            if (preg_match_all($pattern, $text) >= $least) {
                return $format;
            }
        }

        return null;
    }

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        $mark = $pages ? self::mark($shelfmark) : null;
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $here = array_values(array_filter($copies[$mark['number']] ?? [], fn ($c) => $page >= $c['first'] && $page <= $c['last']));
        // the copy that is given as the treatise itself goes before the volume
        $own = array_values(array_filter($here, fn ($c) => $c['part'] === $mark['part']));
        $here = $own ?: ($mark['part'] === null ? $here : array_values(array_filter($here, fn ($c) => $c['part'] === null)));
        if (! $here) {
            return null;
        }
        // read again, the copy is on the page it was found on
        $close = $hints['shelfmark_page'] ?? $page;
        $score = fn ($c) => self::score($hints, (string) self::join($lines, range($c['from'], min($c['split'], $c['from'] + 4))));
        usort($here, fn ($a, $b) => $score($b) <=> $score($a) ?: abs($lines[$a['at']]['page'] - $close) <=> abs($lines[$b['at']]['page'] - $close));
        $copy = $here[0];
        // the account of a work ends where the first of its copies begins
        [$from, $to] = [$copy['from'], $copy['listed'] ? min($copy['works'], $copy['split']) : $copy['split']];
        $description = [$copy['split'], $copy['to']];
        if ($mark['part'] !== null && $copy['part'] === null) {
            $part = $copy['listed'] ? null : (self::lettered($lines, $from, $copy['to'], $mark['part']) ?? self::item($lines, $from, self::format($pages) === 'dashed' ? $copy['split'] : $copy['to'], $mark['part'], $hints));
            if ($part) {
                // a treatise with a description of its own, else the one of the volume after its treatises
                [$from, $to] = $part;
                $own = self::description($lines, self::format($pages), $from, $to);
                $description = $own < $to ? [$own, $to] : ($description[0] >= $to ? $description : null);
                $to = $own;
            } elseif (! empty($hints['strict_part']) || $lines[$copy['to'] - 1]['page'] - $lines[$from]['page'] > 3) {
                return null;
            }
        }
        // the scrap-books of Majlis 27 have hundreds of treatises, each with a copy of its own
        if ($copy['part'] === null && $mark['part'] === null && $lines[$to - 1]['page'] - $lines[$from]['page'] > 12) {
            for ($i = $from + 1; $i < $to && ! preg_match('/^1\s*' . self::DASH . '+\s*\S/u', $lines[$i]['digits']); $i++);
            $to = $i;
        }
        $entry = $from < $to ? self::join($lines, range($from, $to - 1)) : null;
        $end = $lines[($description && $description[0] < $description[1] ? $description[1] : max($to, $from + 1)) - 1]['page'];
        $description = $description && $description[0] < $description[1] ? self::join($lines, range($description[0], $description[1] - 1)) : null;
        $start = $lines[$from]['page'];

        return [
            'entry_text' => $entry ?? $description,
            'copy_text' => $entry ? $description : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $lines[$copy['at']]['page'],
            'entry_number' => null,
        ];
    }

    /** The line the description of a copy begins at, or the end. */
    private static function description(array $lines, string $format, int $from, int $to): int
    {
        for ($i = $from + 1; $i < $to && (! isset(self::COPIES[$format]) || ! preg_match(self::COPIES[$format], $lines[$i]['digits'])); $i++);

        return min($i, $to);
    }

    /** «94-ش/295» of Melli Fars is no. 295, «ف323/8» and «ف/335/3» are treatises 8 and 3 of nos. 323 and 335. */
    private static function mark(string $shelfmark): ?array
    {
        $digits = Format::digits($shelfmark);
        if (preg_match('/^\s*\d+\s*-\s*\p{L}+\s*\/\s*(\d+)/u', $digits, $m) || preg_match('/^\s*\d+\s*-\s*(\d+)\s*\/\s*\p{L}+\s*$/u', $digits, $m)) {
            return ['number' => (int) $m[1], 'part' => null];
        }

        return self::shelfmark(preg_replace('/^\s*\p{L}\s*\/\s*/u', '', $digits));
    }

    /** The treatise of a number, whose title may stand in square brackets, «۲۱۳ـ [اشعار سحاب اصفهانی]». */
    private static function item(array $lines, int $from, int $to, int $part, array $hints): ?array
    {
        for ($i = $from; $i < $to; $i++) {
            $lines[$i]['digits'] = preg_replace('/^(\d{1,3}\s*(?:' . self::DASH . '+|[.)])\s*)\[/u', '$1', $lines[$i]['digits']);
        }

        return self::treatise($lines, $from, $to, $part, $hints);
    }

    private static function lettered(array $lines, int $from, int $to, int $part): ?array
    {
        $start = null;
        for ($i = $from; $i < $to; $i++) {
            if (preg_match(self::PIECE, $lines[$i]['digits'], $m)) {
                if ($start !== null) {
                    break;
                }
                $start = (int) $m[1] === $part ? $i : null;
            }
        }

        return $start === null ? null : [$start, $i];
    }

    protected static function copies(array $lines): array
    {
        $format = self::recognize(['' => implode("\n", array_column($lines, 'digits'))]);

        return match (true) {
            isset(self::HEADS[$format]) => self::records($lines, $format),
            $format !== null => self::listed($lines, $format),
            default => [],
        };
    }

    private static function records(array $lines, string $format): array
    {
        $heads = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::HEADS[$format], $line['digits'], $m)) {
                $heads[] = [$i, (int) ($m[1] ?? 0)];
            }
        }
        if (in_array($format, ['abridged', 'shelved', 'leading', 'exhibited'], true)) {
            $heads = self::repaired(self::growing($heads), $heads);
        }
        if ($format === 'exhibited') {
            // after the books «(۴۰) دیوان …» the documents, «۴۴» with their account below
            $alone = [];
            foreach ($lines as $i => $line) {
                if ($i > (end($heads)[0] ?? 0) && preg_match('/^(\d{1,3})$/u', $line['digits'], $m)) {
                    $alone[] = [$i, (int) $m[1]];
                }
            }
            $heads = [...$heads, ...self::repaired(self::growing($alone), $alone)];
        }
        $copies = [];
        $end = self::lists($lines);
        foreach ($heads as $k => [$i, $head]) {
            $to = $heads[$k + 1][0] ?? count($lines);
            // the last book of the exhibition, before the essays that part it from the documents
            for ($page = $lines[$i]['page']; $format === 'exhibited' && $to > $i + 1 && $lines[$to - 1]['page'] > $page + 1; $to--);
            // «*( جغرافی )*», the name of the next chapter
            while ($to > $i + 1 && preg_match('/^\*\s*\(.*\)\s*\*$/u', $lines[$to - 1]['digits'])) {
                $to--;
            }
            for ($at = $i; $at < min($to, $i + (self::REACH[$format] ?? 10000)) && ! preg_match(self::MARKS[$format], $lines[$at]['digits'], $m); $at++);
            if ($at >= $to || ! preg_match(self::MARKS[$format], $lines[$at]['digits'], $m)) {
                continue;
            }
            $to = self::bounded($lines, $i, $to, $end);
            // the number of a heading that was misread is the one its place gives
            $number = in_array($format, ['abridged', 'leading'], true) ? $head : (int) $m['number'];
            $items = array_keys(array_filter(array_slice($lines, $i, $to - $i, true), fn ($l) => preg_match(self::PIECE, $l['digits'])));
            $split = $format === 'leading' ? self::last($lines, $i, $to) : self::description($lines, $format, $items ? end($items) : $i, $to);
            if ($items) {
                $split = $to;
            }
            $copy = ['from' => $i, 'split' => $split, 'to' => $to, 'at' => $at, 'first' => $lines[$i]['page'], 'last' => $lines[$to - 1]['page'], 'part' => isset($m['part']) && $m['part'] !== '' ? (int) $m['part'] : null, 'listed' => false];
            $last = isset($m['last']) && (int) $m['last'] > $number && (int) $m['last'] < $number + 40 ? (int) $m['last'] : $number;
            foreach (range($number, $last) as $n) {
                $copies[$n][] = $copy;
            }
        }

        return $copies;
    }

    /** The end of a record before the lists that follow the last copy, whose lines may look like another record. */
    private static function bounded(array $lines, int $from, int $to, int $end): int
    {
        // «استدراک», the corrections to the copies before it
        for ($i = $from + 1; $i < $to && ! preg_match('/^\W*استدراک\W*$/u', $lines[$i]['digits']); $i++);
        if ($i < $to) {
            return $i;
        }

        return $to < $end ? $to : self::finish(array_slice($lines, 0, max($end, $from + 1)), $from + 1);
    }

    /** Majlis 27 describes the copy once, at the end: «* نستعلیق، …» down to «۲۱۶ گ، ۱۵ س، …» and «[ثبت: …]». */
    private static function last(array $lines, int $from, int $to): int
    {
        for ($end = $to - 1; $end > $from && ! preg_match('/^\d+\s*(?:برگ|گ|ص)(?!\p{L})/u', $lines[$end]['digits']); $end--);
        for ($i = $end; $i > max($from, $end - 25); $i--) {
            if (preg_match('/^(?:\*\s*|(?:به\s*|ب)?(?:خط\s*:?\s*)?' . self::SCRIPTS . '(?!\p{L}))/u', $lines[$i]['digits'])) {
                return $i;
            }
        }

        return $end > $from ? $end : $to;
    }

    /** The prints that give the work, and below it its copies. */
    private static function listed(array $lines, string $format): array
    {
        $copies = $open = [];
        $work = $copy = null;
        $end = self::lists($lines);
        $close = function (int $to) use (&$open, &$copies, &$copy, $lines, $end) {
            if (isset($copy['number']) && $to > $copy['split']) {
                $to = self::bounded($lines, $copy['split'], $to, $end);
                $copy += ['to' => $to, 'last' => $lines[$to - 1]['page']];
                $copies[$copy['number']][] = $copy;
            }
            $copy = null;
        };
        $closed = true;
        $collected = false;
        foreach ($lines as $i => $line) {
            $starts = $format === 'ended' ? preg_match('/^(?:\*|مجموع[هۀ]\s*:)/u', $line['digits']) : preg_match(self::MARKS[$format], $line['digits'], $m);
            if ($format === 'dashed' && $starts && preg_match(self::TITLE, $line['digits']) && ! preg_match('/برگ|نسخ|نستعلیق|شکسته/u', $line['digits'])) {
                $starts = false;
            }
            // an item of the collected volume, not the copy: «۱ـ باب المخارج ۲ـ الصفات …»
            if ($format === 'dashed' && $starts && $collected && ! $open && ! preg_match('/نسخ|سال|قرن|خط|نستعلیق|شکسته|تاریخ|×/u', $line['digits'])) {
                $starts = false;
            }
            $title = ! $starts && ($format === 'ended' ? $closed && ! preg_match($copy && ! $copy['listed'] ? '/^(?:[*(]|\d+\s*' . self::DASH . ')/u' : '/^[*(]/u', $line['digits']) : preg_match(self::TITLE, $line['digits']));
            // «مجموعه», its treatises «۱ـ …», «۲ـ …», and one description for them all
            $bundle = $format === 'dashed' && ! $starts && (preg_match('/^\W*مجموع[هۀ]\W*$/u', $line['digits'])
                || ($title && ! ($collected && ! $open) && preg_match('/^1\s*' . self::DASH . '/u', $line['digits'])));
            if ($bundle) {
                [$title, $collected] = [true, true];
            } elseif ($title && $collected && ! $open && preg_match('/^\d{1,3}\s*' . self::DASH . '/u', $line['digits'])) {
                $title = false;
            } elseif ($title) {
                $collected = false;
            }
            // «سرّ الحیاة = منتخب حیاة الحیوان», a reference between two works of Ostadi
            if ($starts || $title || ($format === 'shown' && preg_match('/^[^*=]{2,90} = [^=]{2,90}$/u', $line['digits']))) {
                $close($i);
            }
            if ($title) {
                $work = $work !== null && $format === 'ended' && ! $open ? $work : $i;
                $open = [];
            }
            if ($starts && ($work !== null || str_starts_with($line['digits'], 'مجموع'))) {
                $open[] = $i;
                $work ??= $i;
                $copy = ['from' => $work, 'split' => $i, 'at' => $i, 'first' => $lines[$work]['page'], 'part' => null, 'listed' => true, 'works' => $open[0]];
                if ($collected) {
                    $copy['listed'] = false;
                } elseif (preg_match('/^مجموع[هۀ]/u', $line['digits'])) {
                    $copy = ['from' => $i, 'first' => $line['page'], 'listed' => false] + $copy;
                }
                if ($format !== 'ended') {
                    $copy += ['number' => (int) $m['number']];
                    $copy['part'] = isset($m['part']) && $m['part'] !== '' ? (int) $m['part'] : null;
                }
            }
            if ($format === 'ended') {
                $closed = (bool) preg_match(self::MARKS['ended'], $line['digits'], $m) && ($copy || $closed);
                if ($closed && $copy && ! $copy['listed']) {
                    // «مجموعه : نسخ … (۹۵)» and its treatises below it
                    $copy = ['number' => (int) $m['number'], 'part' => null] + $copy;
                    $copy['split'] = $i + 1;
                } elseif ($closed && $copy) {
                    $copy = ['number' => (int) $m['number'], 'part' => isset($m['part']) && $m['part'] !== '' ? (int) $m['part'] : null] + $copy;
                    $close($i + 1);
                }
            }
        }
        $close(count($lines));

        return $copies;
    }
}
