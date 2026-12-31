<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * The catalogue of the Astan-e Quds-e Razavi library (step 14.869). A copy is an entry with a running number:
 *
 * - vols 7 to 26: «۹۸» alone on its line, the title under it, then the shelfmark, «(۳۷۹۰)», «(ض ۱۷۵۹۷)», «ض (۱۲۰۵۹)»,
 *   «(عربی)     (۴۹۲۵)», «عربی (۱۲۰۵۷)» (vol. 10), or «۶۴۸۱» without brackets (vol. 11); the description of the copy comes last.
 * - vols 4 and 6: «۴۴۲ جام گیتی نما», and the shelfmark ends the entry, «… وقفی نائینی « ۴۰۴ »», «(۷۳۹۰)»; two copies
 *   entered together end in «« ۲۱۸ » و « ۲۱۹ »».
 *
 * The entry text is the title and what is said of the work, the copy text the shelfmark and the copy's description. For
 * a treatise of a collected volume the entry text is its own item. The footnotes of the pages stay out of both.
 */
class RazaviCatalogueExtractor extends LinedCatalogueExtractor
{
    private const RUNNING = '/^\*?\s*(\d{1,4})\s*[.*]?$/u';

    /** A bracket is sometimes missing in the print, «۱۴۱۳۳)»; «(۸۸۰۸ ض ۸۷۸۲)» and «۸۸۸۸ (ض ۶۸۷۸)» have two numbers. */
    private const SHELFMARK = '/^(?:(?:\([^()\d]{2,40}\)|(?:عربی|فارسی|ترکی|فرانسوی|اردو|انگلیسی)(?:\s*و\s*(?:عربی|فارسی|ترکی))?)\s*)?(?=.*[()«»])(ض\s*)?[(«]?\s*(?:([ضص])\s*\.?\s*)?[(«]?\s*(\d{2,6})\s*(?:گ\s*)?(?:(ض)\s*(?:\d{2,6}\s*)?|\(ض\s*\d{2,6}\s*)?[)»]*\s*(?:ض|گ|مکرر|مکرّر|عربی|فارسی|ترکی|[(«][^()\d]{2,40}[)»])?\s*[.،]?\s*(?:(?<=[)»])\d)?$/u';

    /** Vol. 1 has them of one digit too, and «ضمیمۀ ۲۷۱», «۲۷۷ (ضمیمۀ ۲۷۶)»: known by the language in brackets below them, «(عربی)». */
    private const UNBRACKETED = '/^(?:ضمیم[هۀة]\s*)?(\d{1,6})(?:\s*[(]?\s*ضمیم[هۀة].{0,12})?$/u';

    private const LANGUAGE = '/^\(\s*(?:عربی|فارسی|ترکی|اردو)[^()]{0,25}\)$/u';

    /** Two copies entered together, «(۲۰۰۱۸ و ۲۰۰۱۹)» (vol. 18). */
    private const PAIR = '/^\(\s*(\d{3,6})\s*و\s*(\d{3,6})\s*\)$/u';

    private const HEADING = '/^\*?\s*(\d{1,4})(?:\s*(?:' . self::DASH . '|و)\s*\d{1,4})*\s+(?!' . self::DASH . ')[\p{L}(«]/u';

    /** The shelfmarks at the end of an entry of vols 4 and 6. */
    private const CLOSING = '/((?:[(«<]\s*(?:ض\s*)?\d{2,6}\s*(?:ض\s*)?[)»>]?\s*(?:و\s*|،\s*|' . self::DASH . '\s*)?)+)[.\s]*$/u';

    /** The same with its first bracket turned or lost: «وقفی نائینی ۵۰۹», «… حکمت ص ۷۵ » ۶۳۸۲ »». */
    private const CLOSING_BARE = '/(?:وقفی|خریداری|اندازه|برگ|بر[كک]|تقدیمی|اهدایی).*(?<![\d×\/])[(«»)]?\s*((?<!\d)\d{3,5}(?!\d))\s*[»«)]?[.\s]*$/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        $mark = $pages ? self::shelfmark($shelfmark) : null;
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $here = array_values(array_filter($copies[$mark['number']] ?? [], fn ($e) => $lines[$e['from']]['page'] <= $page && $lines[$e['to'] - 1]['page'] >= $page));
        if (! $here) {
            return null;
        }
        $rank = fn ($e) => [($mark['mark'] === 'ض') === $e['private'] ? 0 : 1, -self::score($hints, self::join($lines, range($e['from'], min($e['to'], $e['from'] + 3) - 1))), abs($lines[$e['from']]['page'] - $page)];
        usort($here, fn ($a, $b) => $rank($a) <=> $rank($b));
        $entry = $here[0];
        $body = $entry['body'];
        $start = $lines[$entry['from']]['page'];
        $at = $entry['shelfmark'] !== null ? $lines[$entry['shelfmark']]['page'] : $lines[$entry['to'] - 1]['page'];
        if ($mark['part'] !== null && $body) {
            $item = self::treatise($lines, $body[0], end($body) + 1, $mark['part'], $hints);
            if (! $item && ! empty($hints['strict_part'])) {
                return null;
            }
            if ($item) {
                $body = array_values(array_filter($body, fn ($i) => $i >= $item[0] && $i < $item[1]));
                $start = $lines[$body[0]]['page'];
            } elseif (count($body) > 40) {
                [$body, $start] = [array_slice($body, 0, 6), $page];
            }
        }
        [$text, $copy] = [self::join($lines, $body), self::join($lines, $entry['copy'])];
        $last = max([...$body, ...$entry['copy']]);
        if ($entry['split'] !== null) {
            $line = $lines[$entry['split'][0]]['text'];
            $text = trim(implode("\n", array_filter([$text, trim(mb_substr($line, 0, $entry['split'][1]))])));
            $copy = trim(implode("\n", array_filter([trim(mb_substr($line, $entry['split'][1])), $copy])));
            $last = max($last, $entry['split'][0]);
        }
        // the description of a collected volume may stand pages after its treatise
        $end = $mark['part'] !== null && $body ? $lines[end($body)]['page'] : $lines[$last]['page'];

        return [
            'entry_text' => $text ?: $copy,
            'copy_text' => $text ? $copy : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $at,
            'entry_number' => $entry['number'],
        ];
    }

    protected static function copies(array $lines): array
    {
        $headed = count(array_filter($lines, fn ($l) => preg_match(self::SHELFMARK, $l['digits'])));
        $alone = count(array_filter($lines, fn ($l) => preg_match('/^\d{4,5}$/', $l['digits'])));

        return max($headed, $alone) > 100 || $headed > 40 && self::numbered($lines) > 30 || max($headed, $alone) * 20 > count($lines) ? self::headed($lines, $alone > $headed * 2) : self::closed($lines);
    }

    /** How many shelfmarks have a running number two lines above, with the title between (vol. 10 has few copies). */
    private static function numbered(array $lines): int
    {
        return count(array_filter($lines, fn ($l, $i) => $i > 1 && preg_match(self::SHELFMARK, $l['digits']) && preg_match(self::RUNNING, $lines[$i - 2]['digits']), ARRAY_FILTER_USE_BOTH));
    }

    /** Vols 7 to 26: running number, title, shelfmark. */
    private static function headed(array $lines, bool $bare): array
    {
        $marks = [];
        foreach ($lines as $i => $line) {
            $found = preg_match(self::SHELFMARK, $line['digits'], $m) ? [(int) $m[3], ($m[1] ?? '') !== '' || ($m[2] ?? '') !== '' || ($m[4] ?? '') !== '']
                : (preg_match('/^(ض\s*)?(\d{2,6})(\s*ض)?$/u', $line['digits'], $m) && ($bare || strlen($m[2]) > 2) ? [(int) $m[2], $m[1] !== '' || isset($m[3])] : null);
            $sure = $i > 0 && preg_match(self::UNBRACKETED, $line['digits'], $m) && preg_match(self::LANGUAGE, $lines[$i + 1]['digits'] ?? '') && preg_match('/\p{L}/u', $lines[$i - 1]['digits']);
            if ($sure) {
                $found = [(int) $m[1], false];
            } elseif (preg_match(self::PAIR, $line['digits'], $m)) {
                $found = [(int) $m[1], false, (int) $m[2]];
            }
            $open = ! $sure && ! $bare && $found && ! preg_match('/[()«»]/u', $line['digits']);
            if (! $found) {
                continue;
            }
            // the running number, one to four lines above, with the title between
            for ($from = null, $j = $i - 2; $j >= max(0, $i - 5); $j--) {
                if (preg_match(self::RUNNING, $lines[$j]['digits'], $m) && (! $marks || $j > end($marks)['shelfmark'])) {
                    $from = $j;
                    break;
                }
            }
            // in a volume with brackets, a number without them is the next running number unless one stands above it
            if ($open && ($from === null || in_array($found[0], [(int) $m[1] + 1, (int) $m[1] + 2], true) || preg_match('/^\W*\d+\W*$/u', $lines[$i - 1]['digits']))) {
                continue;
            }
            if ($from === null) {
                $title = $lines[$i - 1]['digits'] ?? '';
                if ($bare || $i === 0 || mb_strlen($title) > 80 || preg_match('/[،:»]$|^(?:[اآ]غاز|انجام)|^\d/u', $title) || ($marks && $i - 1 <= end($marks)['shelfmark'])) {
                    continue;
                }
            }
            $marks[] = ['from' => $from ?? $i - 1, 'number' => $from === null ? null : (int) $m[1], 'shelfmark' => $i, 'mark' => $found[0], 'private' => $found[1], 'pair' => $found[2] ?? null];
        }
        $copies = [];
        foreach ($marks as $k => $mark) {
            $next = $marks[$k + 1]['from'] ?? null;
            $to = $next ?? min(count($lines), $mark['shelfmark'] + 40);
            [$from, $end] = self::description($lines, $mark['shelfmark'] + 1, $to);
            if ($next === null || $lines[$to - 1]['page'] - $lines[$end - 1]['page'] > 3) {
                $to = $end; // what follows the last copy is the volume's end matter
            }
            $title = range($mark['from'] + ($mark['number'] !== null ? 1 : 0), $mark['shelfmark'] - 1);
            $copies[$mark['mark']][] = [
                'from' => $mark['from'], 'to' => $to, 'shelfmark' => $mark['shelfmark'], 'number' => $mark['number'], 'private' => $mark['private'], 'split' => null,
                'body' => [...$title, ...($from > $mark['shelfmark'] + 1 ? range($mark['shelfmark'] + 1, $from - 1) : [])],
                'copy' => [$mark['shelfmark'], ...($to > $from ? range($from, $to - 1) : [])],
            ];
            if ($mark['pair']) {
                $copies[$mark['pair']][] = end($copies[$mark['mark']]);
            }
        }

        return $copies;
    }

    /** The copy's description, the last line of the entry that begins with the script or the paper: from, and the line after its paragraph. */
    private static function description(array $lines, int $from, int $to): array
    {
        for ($i = $to - 1; $i >= $from; $i--) {
            $text = $lines[$i]['digits'];
            if (preg_match('/^(?:(?:به\s*|ب)?خط\s*)?(?:\p{L}+\s+){0,2}?' . self::SCRIPTS . '(?!\p{L})(?=.*(?:کاتب|تاریخ|تحریر|کتابت|کاغذ|جلد|سده|قرن|مسطر|\d\s*[سگ]))/u', $text) || preg_match('/^(?:کاغذ|مختلف السط|کاتب|جلد|تاریخ (?:تحریر|کتابت))(?!\p{L})/u', $text)) {
                // its parts may stand in lines of their own: «کاغذ …», «خط …», «وقفی …»
                while ($i - 1 >= $from && preg_match('/^(?:کاغذ|خط|کاتب|تاریخ (?:تحریر|کتابت)|' . self::SCRIPTS . ')(?!\p{L})/u', $lines[$i - 1]['digits']) && ! preg_match('/^[^،.]{0,60}:\s*$/u', $lines[$i - 1]['digits'])) {
                    $i--;
                }
                for ($end = $i + 1; $end < $to && ($lines[$end]['page'] === $lines[$i]['page'] || $lines[$end]['page'] === $lines[$i]['page'] + 1 && $lines[$end - 1]['page'] < $lines[$end]['page']); $end++);

                return [$i, $end];
            }
        }

        return [$to, max($to, $from)];
    }

    /** Vols 4 and 6: the shelfmark ends the entry. */
    private static function closed(array $lines): array
    {
        $copies = [];
        $heading = null;
        foreach ($lines as $i => $line) {
            $opens = preg_match(self::HEADING, $line['digits'], $m) && mb_strlen($line['digits']) < 160;
            if ($opens && $heading === null) {
                $heading = [$i, (int) $m[1]];
            }
            if ($heading === null || ! (preg_match(self::CLOSING, $line['digits'], $m) || (preg_match(self::CLOSING_BARE, $line['digits'], $m)
                && preg_match(self::HEADING, $lines[$i + 1]['digits'] ?? '') && ! preg_match('/(?:در|سال|سنه|سنۀ|فروردین|اردیبهشت|خرداد|تیر|مرداد|شهریور|مهر|آبان|ابان|اذر|دی|بهمن|اسفند)\s*\d{3,4}\W*$/u', $line['digits'])))) {
                continue;
            }
            $after = $lines[$i + 1]['digits'] ?? '';
            // «چاپ تهران (۱۳۲۰)» in the middle of an entry
            if (preg_match('/^(?:[اآ]غاز|انجام|خط |کاتب|دارای|تاریخ|\d{1,3}\s*' . self::DASH . '\s*(?!\d))/u', $after) && ! preg_match('/وقفی|خریداری|تقدیمی|اهدایی|اندازه|برگ|برک/u', $line['digits'])) {
                continue;
            }
            preg_match_all('/(ض)?\s*(\d{2,6})\s*(ض)?/u', $m[1], $numbers, PREG_SET_ORDER);
            [$body, $copy, $split] = self::splitClosed($lines, $heading[0], $i);
            foreach ($numbers as $number) {
                $copies[(int) $number[2]][] = [
                    'from' => $heading[0], 'to' => $i + 1, 'shelfmark' => null, 'number' => $heading[1], 'private' => $number[1] !== '' || isset($number[3]),
                    'split' => $split, 'body' => $body, 'copy' => $copy,
                ];
            }
            $heading = null;
        }

        return $copies;
    }

    /**
     * Where the description begins in an entry of vols 4 and 6, often in the middle of a line, after the words quoted
     * from the end of the copy: «… انجام ( … ) خط نسخ ۱۷ سطری … وقفی نائینی « ۴۰۷ »».
     */
    private static function splitClosed(array $lines, int $from, int $to): array
    {
        for ($i = $to; $i > $from && $i > $to - 6; $i--) {
            $text = Format::digits($lines[$i]['text']);
            if (preg_match_all('/(?<!\p{L})(?:خط[\s\x{200c}]*' . self::SCRIPTS . '|کاتب\s*[:\p{L}]|نویسنده\s|تاریخ\s*(?:تحریر|کتابت|نوشتن)|سال تحریر|دارای\s*\d+\s*بر[گكک]|نسخ[ۀه]?\s*چاپی|چاپ\s*(?:سربی|سنگی))/u', $text, $all, PREG_OFFSET_CAPTURE)) {
                // not inside the quoted words
                $script = array_filter($all[0], fn ($found) => str_starts_with($found[0], 'خط'));
                foreach ([...$all[0], ...($script ? [[...end($script), true]] : [])] as $found) {
                    $before = substr($text, 0, $found[1]);
                    // the print loses a bracket here and there: then the last «خط نسخ» is taken
                    if (isset($found[2]) || substr_count($before, '(') + substr_count($before, '«') <= substr_count($before, ')') + substr_count($before, '»')) {
                        $offset = mb_strlen($before);
                        // an earlier line may open the description
                        if ($offset === 0 && $i - 1 > $from && preg_match('/(?<!\p{L})(?:خط\s*' . self::SCRIPTS . '|کاتب\s*[:\p{L}]|تاریخ\s*(?:تحریر|کتابت))/u', Format::digits($lines[$i - 1]['text']))) {
                            continue 2;
                        }

                        return [range($from, $i - 1), $i < $to ? range($i + 1, $to) : [], [$i, $offset]];
                    }
                }
            }
        }

        return [range($from, $to), [], null];
    }
}
