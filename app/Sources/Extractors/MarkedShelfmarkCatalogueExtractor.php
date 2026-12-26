<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * The volumes of the Majlis catalogue whose shelfmark is not a heading of its own (backlog item 147), read for
 * ShelfmarkHeadedCatalogueExtractor, which asks this class when a volume's pages show one of its three formats:
 *
 * - closing (vols 10, 17, 19, 22 and 23): the work or the treatises first, then the shelfmark, «[۶۳۰۲]» or «۷۷۵ :», and
 *   the copy's description down to «شماره ثبت …». What follows is the next copy, whose shelfmark comes after it.
 * - leading (vol 9): the shelfmark and the description first, then the work. A treatise of a volume another part of the
 *   catalogue describes stands by itself: «[۱۸۰۳]», «نسخه شمارۀ ۲۹ (ص ۲۹۱ - ۳۰۱ دفتر) است.», then its title.
 * - titled (vols 8, 15 and 16): one line with the title, «۵۳۵۲ - الحاشیة …» or «دیوان منوچهری ۲۵۰۷».
 *
 * The entry text is the work's part, with the one treatise a shelfmark names; the copy text is the description.
 */
class MarkedShelfmarkCatalogueExtractor implements EntryTextExtractor
{
    /** «[ ۵۷۸۱ ]», «[۲۸۱۹ - مجموعه] :», «[مجموعه ۳۹۳۱]». */
    private const BRACKETED = '/^[\[(]{1,2}\s*(?:مجموع[هۀ]|جنگ)?[\s\-_ـ–—]*(\d{3,5})[\s\-_ـ–—\x{200c}]*(?:مجموع[هۀ]|جنگ)?\s*[\])]{1,2}\s*[:.]?\s*$/u';

    /** «۷۷۵ : مجموعه‌ایست به قلم …», «: ۸۳۸», «۳۷۸ نسخه‌ای است به خط …». */
    private const COLON = '/^[•*]?\s*(?::\s*(\d{1,5})\s*$|(\d{1,5})\s*:|(\d{1,5})\s*[-ـ–—.]*\s*(?:این\s*)?(?:دفتر|مجموعه|نسخه|جنگ))/u';

    /** «۵۳۵۲ - الحاشیة علی شرح التجرید (عربی)». */
    private const NUMBER_TITLE = '/^(\d{4})\s*(?:[-ـ–—]|\.\.)\s*\S/u';

    /** «دیوان منوچهری ۲۵۰۷», «روشنائی‌نامه (۲۳۴۶)». */
    private const TITLE_NUMBER = '/^(?!\d)[^:]{2,75}?[^\d\/:.،\-ـ]\s*\d?\s*\(?\s*(\d{4})\s*\)?\s*\.?$/u';

    /** A treatise: «۲ - مسائل خمسه (ص ۱۳۷ - ۱۴۰ دفتر)». */
    private const ITEM = '/^(\d{1,3})\s*[-ـ–—.]*\s*(?![\d\s:])/u';

    /** What tells a treatise's title from a line of a list: its leaves or its language in brackets. */
    private const TITLE_SIGN = '/\(\s*(?:ص|گ|برگ|حاشی|عربی|فارسی|ترکی|از|\d+\s*(?:تا|[-ـ–—]))|(?:عربی|فارسی|ترکی)\s*\)|\)\s*\(/u';

    private const LANGUAGE = '/\((?:[^()]*\s)?(?:عربی|فارسی|ترکی)[^()]*\)\s*\.?\s*$/u';

    /** «نسخه شمارۀ ۲۹ (ص ۲۹۱ - ۳۰۱ دفتر) است .», «این نسخه ش ۳ (ص …) دفتر است». */
    private const TREATISE_COPY = '/^(?:این\s*)?نسخ[هۀ]\s*\x{200c}?\s*(?:رسال[هۀ]\s*)?(?:شمار[هۀ]|ش)\s*:?\s*(\d{1,3})(?!\d)/u';

    private const REGISTER = '/ثبت\D{0,30}\d|شمار[هۀ]\s*دفتر\D{0,12}\d/u';

    /** @var array<string, ?array> */
    private static array $read = [];

    /** The volume's format, or null when its shelfmarks are headings of their own. */
    public static function format(array $pages): ?string
    {
        $text = Format::digits(implode("\n", $pages));
        $count = fn (string $pattern) => preg_match_all($pattern . 'm', $text);
        $marks = $count('/^\[\s*(?:مجموعه)?[\s\-ـ–—]*\d{1,5}[\s\-ـ–—]*(?:مجموعه)?\s*\][^\n]{0,8}\n\s*[^\n]*(?:نسخ|دفتر)/u');
        if ($marks >= 3) {
            // a mark for each treatise is what tells vol 9
            return $count('/^(?:این\s*)?نسخ[هۀ]\s*(?:شمار[هۀ]|ش)\s*\d{1,3}\s*(?:دفتر\s*)?\(\s*ص/u') >= $marks / 4 ? 'leading' : 'closing';
        }
        if ($count('/^\d{2,5}\s*:\s*(?:این\s*)?(?:دفتر|مجموعه|نسخه)/u') >= 3) {
            return 'colon';
        }
        if ($count('/^شمار[هۀ]\s*دفتر\D{0,6}\d{4,}/u') >= 3 && $count('/^\d{4}\s*[-ـ–—]\s*\S/u') >= 3) {
            return 'number_title';
        }

        return $count('/^\p{L}[^\d\n:]{2,60}\s\d{4}$/u') >= 3 && $count('/^خط\s.*[-ـ]\s*(?:رقم|تاریخ|اندازه|کاغذ)/u') >= 3 ? 'title_number' : null;
    }

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if (! $pages || ! preg_match('/(\d+)(?:\s*\/\s*(\d+))?/', Format::digits($shelfmark), $m)) {
            return null;
        }
        // «5/3296/2» is a part of 3296/5
        if (preg_match('/^\s*(\d+)\s*\/\s*(\d+)\s*\/\s*\d+/', Format::digits($shelfmark), $sub) && (int) $sub[2] > (int) $sub[1]) {
            $m = [$sub[0], $sub[2], $sub[1]];
        }
        $key = md5(implode(',', array_keys($pages)) . '|' . array_sum(array_map('strlen', $pages)));
        $read = self::$read[$key] ??= self::read($pages);
        $part = isset($m[2]) ? (int) $m[2] : null;
        $own = collect($read['entries'][(int) $m[1]] ?? [])->values();
        $here = $own->filter(fn ($e) => $e['page_start'] <= $page && $e['page_last'] >= $page);
        // a treatise that stands by itself
        $entry = ($part !== null ? self::treatise($read['lines'], $here->whereNotNull('part'), $part, $hints) : null)
            ?? $here->first(fn ($e) => $e['part'] === null && ($part === null || isset($e['items'][$part]) && $read['lines'][$e['items'][$part]['from']]['page'] <= $page && $read['lines'][max($e['items'][$part]['from'], $e['items'][$part]['to'] - 1)]['page'] >= $page))
            ?? $here->firstWhere('part', null)
            ?? ($here->count() === 1 ? $here->first() : null);
        if (! $entry || (! empty($hints['strict_part']) && $part !== null && $entry['part'] !== $part && $entry['items'] && ! isset($entry['items'][$part]))) {
            return null;
        }
        $lines = $read['lines'];
        [$from, $to] = $entry['body'];
        $body = $from < $to ? range($from, $to - 1) : [];
        // the page cited is kept for a treatise the print does not number, or a work named in a volume's description
        $start = $page - $entry['page_start'] > 1 ? $page : $entry['page_start'];
        $last = max($body ? $lines[end($body)]['page'] : 0, $entry['page_last']);
        $at = $entry['page_start'];
        if ($entry['items'] && $part !== null) {
            $first = min(array_column($entry['items'], 'from'));
            $head = $first > $from ? range($from, $first - 1) : [];
            // what the description of the volume says stands in the copy text
            $head = array_values(array_filter($head, fn ($i) => $i < $entry['copy'][0] || $i >= $entry['copy'][1]));
            $item = $entry['items'][$part] ?? null;
            if ($item && ($lines[$item['from']]['page'] > $page + 1 || $lines[$item['to'] - 1]['page'] < $page - 2)) {
                // a line of a list, or of a first part numbered apart (2665): the treatise is on the page cited
                $item = self::itemOn($lines, $from, $to, $part, $page);
                $body = $item ? $body : $head;
            }
            if ($item) {
                $body = [...$head, ...range($item['from'], $item['to'] - 1)];
                $at = $start = $lines[$item['from']]['page'];
                $last = $lines[$item['to'] - 1]['page'];
            } elseif ($body === $head || count($entry['items']) > 9) {
                $body = $head;
                $last = $start = $page;
            }
        }
        $copy = $entry['copy'][0] < $entry['copy'][1] ? range(...[$entry['copy'][0], $entry['copy'][1] - 1]) : [];
        $body = array_values(array_diff($body, $copy));
        if (! $body && ! $copy) {
            return null;
        }

        return [
            'entry_text' => self::join($lines, $body) ?? self::join($lines, $copy),
            'copy_text' => $body ? self::join($lines, $copy) : null,
            'page_start' => $start,
            'page_end' => $last > $start ? $last : null,
            'shelfmark_page' => $at,
            'entry_number' => null,
        ];
    }

    /**
     * Of a volume's treatises that stand by themselves on a page, the one of the number cited, unless its first lines
     * have none of the title's words and another's do: Fankha counts those of 1805 and 1822 anew. Without that number,
     * the one with the most of the title's words, else the one nearest to the number in their order.
     *
     * @param  \Illuminate\Support\Collection<int, array>  $entries
     */
    private static function treatise(array $lines, $entries, int $part, array $hints): ?array
    {
        $own = $entries->firstWhere('part', $part);
        if (! empty($hints['strict_part']) || $entries->count() < 2) {
            return $own ?? (empty($hints['strict_part']) ? $entries->first() : null);
        }
        $letters = fn (string $s) => preg_replace('/[\s\x{200c}ـ]+/u', '', strtr($s, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا']));
        $words = array_filter(preg_split('/[^\p{L}]+/u', (string) value($hints['title'] ?? null)), fn ($w) => mb_strlen($w) > 2);
        $found = function ($entry) use ($lines, $words, $letters) {
            $head = $letters(implode('', array_column(array_slice($lines, $entry['body'][0], min(4, $entry['body'][1] - $entry['body'][0])), 'text')));

            return count(array_filter($words, fn ($w) => str_contains($head, preg_replace('/^ال/u', '', $letters($w)))));
        };
        if ($own && $found($own)) {
            return $own;
        }

        return $entries->sortBy(fn ($entry, $i) => [-$found($entry), $entry['part'] === $part ? 0 : 1, abs($i - ($part - 1))])->first();
    }

    /**
     * The volume's lines and its entries by shelfmark: each with its body (from, to), its treatises, its description
     * (from, to), and the number of the treatise it is alone.
     *
     * @return array{lines: list<array>, entries: array<int, list<array>>}
     */
    public static function read(array $pages): array
    {
        $lines = [];
        $index = self::indexPages($pages);
        foreach ($pages as $page => $text) {
            if (isset($index[$page])) {
                continue;
            }
            $note = false;
            foreach (preg_split('/\R/u', (string) $text) as $line) {
                if (($line = trim($line)) !== '') {
                    $note = $note || $line === '---';
                    $lines[] = ['page' => (int) $page, 'text' => $line, 'note' => $note, 'digits' => trim(preg_replace('/\s*\[؟\]/u', '', Format::digits($line)))];
                }
            }
        }
        $format = self::format($pages);
        $marks = in_array($format, ['number_title', 'title_number'], true) ? self::titles($lines, $format) : self::marks($lines, $format);
        $entries = [];
        $before = 0;
        foreach ($marks as $k => $mark) {
            [$i, $n] = $mark;
            $next = $marks[$k + 1][0] ?? count($lines);
            $part = null;
            if (str_contains($format, 'title')) {
                $body = [$i, $next];
                $items = self::items($lines, $i + 1, $next);
                $copy = self::titledCopy($lines, $i, $next, $items);
                if ($items && $copy[0] > max(array_column($items, 'from'))) {
                    $items[array_key_last($items)]['to'] = $copy[0];
                }
            } else {
                $end = self::closed($lines, $i, $next, $format === 'leading');
                if ($format === 'leading') {
                    preg_match(self::TREATISE_COPY, $lines[$i + 1]['digits'] ?? '', $p);
                    $part = isset($p[1]) ? (int) $p[1] : null;
                    $body = [$end, $next];
                } else {
                    $body = [$before, $i];
                    // the footnotes under a description are not the next work's
                    for ($before = $end; $before < $next && $lines[$before]['note']; $before++);
                }
                $copy = [$i, $end];
                $items = $part === null ? self::items($lines, ...$body) : [];
            }
            $first = min($body[0] < $body[1] ? $body[0] : $copy[0], $copy[0]);
            $entries[$n][] = [
                'body' => $body, 'copy' => $copy, 'items' => $items, 'part' => $part,
                'page_start' => $lines[$first]['page'], 'page_last' => $lines[max($body[1], $copy[1]) - 1]['page'],
            ];
            if (isset($mark[2])) {
                $entries[$mark[2]][] = end($entries[$n]);
            }
        }

        return ['lines' => $lines, 'entries' => $entries];
    }

    /**
     * The pages of the volume's indexes, at its end and, in volume 10, at the end of each of its parts: twenty pages or
     * more, one after another, half of whose lines end with a page number.
     *
     * @return array<int, true>
     */
    private static function indexPages(array $pages): array
    {
        $runs = [];
        foreach ($pages as $page => $text) {
            $lines = array_filter(array_map(fn ($l) => trim(str_replace('[؟]', '', $l)), preg_split('/\R/u', Format::digits((string) $text))));
            if (count($lines) >= 8 && 2 * count(preg_grep('/\d\s*[\])،,.»*]*\s*$/u', $lines)) >= count($lines)) {
                $last = array_key_last($runs);
                if ($last !== null && $page - $runs[$last][1] <= 3) {
                    $runs[$last][1] = $page;
                } else {
                    $runs[] = [$page, $page];
                }
            }
        }
        $runs = array_filter($runs, fn ($run) => $run[1] - $run[0] >= 20);
        $last = max(array_keys($pages) ?: [0]);
        foreach ($runs as &$run) {
            // with the title page before them, and the corrections after the last ones
            while (preg_match('/^\s*(?:ذیل|فهرست)/u', (string) ($pages[$run[0] - 1] ?? ''))) {
                $run[0]--;
            }
            $run[1] = $run[1] >= $last - 60 ? $last : $run[1];
        }
        unset($run);

        return array_fill_keys(array_merge([], ...array_map(fn ($run) => range(...$run), array_values($runs))), true);
    }

    /** The lines that give a copy's shelfmark apart from its title: [line, number]. */
    private static function marks(array $lines, ?string $format): array
    {
        $marks = [];
        foreach ($lines as $i => $line) {
            if ($line['note']) {
                continue;
            }
            if ($format !== 'colon') {
                // «[مجموعه ۳۹۰]۳»: the bracket fell inside the number
                if (preg_match(self::BRACKETED, preg_replace('/(\d{3})\](\d)$/', '$1$2]', $line['digits']), $m)
                    || (preg_match('/^(\d{4})$/', $line['digits'], $m) && preg_match('/^(?:این\s*)?(?:نسخ[هۀ]|دفتر|مجموع[هۀ])/u', $lines[$i + 1]['digits'] ?? ''))) {
                    $marks[] = [$i, (int) $m[1]];
                }
            } elseif (preg_match(self::COLON, $line['digits'], $m, PREG_UNMATCHED_AS_NULL)) {
                // the description names the copy's format and register number below
                for ($j = $i; $j < min($i + 40, count($lines)); $j++) {
                    if ($j > $i && preg_match(self::COLON, $lines[$j]['digits'])) {
                        break;
                    }
                    if (preg_match('/^قطع|' . trim(self::REGISTER, '/u') . '/u', $lines[$j]['digits'])) {
                        $marks[] = [$i, (int) ($m[1] ?? $m[2] ?? $m[3])];

                        break;
                    }
                }
            }
        }

        return self::withMisprints($marks);
    }

    /**
     * The marks with the number a misprint stands for as well: the shelfmarks rise through a volume, so one that does
     * not is the number its neighbours leave out, «۳۳۵۵», «۳۳۵۹», «۳۳۵۷».
     */
    private static function withMisprints(array $marks): array
    {
        if (count($marks) < 3) {
            return $marks;
        }
        // the longest run that never falls; what is off it is misprinted
        $length = $prev = [];
        foreach ($marks as $k => [, $n]) {
            [$length[$k], $prev[$k]] = [1, null];
            for ($j = max(0, $k - 400); $j < $k; $j++) {
                if ($marks[$j][1] <= $n && $n - $marks[$j][1] <= 200 && $length[$j] + 1 > $length[$k]) {
                    [$length[$k], $prev[$k]] = [$length[$j] + 1, $j];
                }
            }
        }
        $true = [];
        for ($k = $length ? array_search(max($length), $length) : null; $k !== null; $k = $prev[$k]) {
            $true[$k] = true;
        }
        ksort($true);
        $keys = array_keys($true);
        foreach ($keys as $q => $k) {
            $next = $keys[$q + 1] ?? null;
            // one number printed twice: the first is the one before it, or the second is the one after it
            if ($next !== null && $marks[$k][1] === $marks[$next][1]) {
                $n = $marks[$k][1];
                if ($q > 0 && $marks[$keys[$q - 1]][1] === $n - 2) {
                    $marks[$k][2] = $n - 1;
                } elseif (($marks[$keys[$q + 2] ?? -1][1] ?? null) === $n + 2) {
                    $marks[$next][2] = $n + 1;
                }
            }
            if ($next === null || $next === $k + 1) {
                continue;
            }
            $off = range($k + 1, $next - 1);
            $left = $marks[$next][1] - $marks[$k][1] > 1 ? range($marks[$k][1] + 1, $marks[$next][1] - 1) : [];
            foreach ($off as $o => $j) {
                $number = (string) $marks[$j][1];
                $near = array_values(array_filter($left, fn ($n) => strlen((string) $n) === strlen($number) && (levenshtein((string) $n, $number) === 1 || count_chars((string) $n, 1) == count_chars($number, 1))));
                if (count($off) === count($left)) {
                    $marks[$j][2] = $left[$o];
                } elseif (count($near) === 1) {
                    $marks[$j][2] = $near[0];
                } elseif (count($off) < count($left) && count($left) <= 3) {
                    $marks[$j][2] = $left[$o];
                } elseif ($marks[$k][1] === $marks[$next][1] || (! $left && levenshtein((string) $marks[$k][1], $number) === 1)) {
                    // one treatise of several of the same volume
                    $marks[$j][2] = $marks[$k][1];
                }
            }
        }

        // volume 9 has two rising series, 2701 to 2780 and then 1690 to 2000
        return [
            ...self::withMisprints(array_slice($marks, 0, $keys[0])),
            ...array_slice($marks, $keys[0], end($keys) - $keys[0] + 1),
            ...self::withMisprints(array_slice($marks, end($keys) + 1)),
        ];
    }

    /** The lines that give a shelfmark with the title. */
    private static function titles(array $lines, string $format): array
    {
        $found = [];
        foreach ($lines as $i => $line) {
            if ($line['note']) {
                continue;
            }
            if ($format === 'number_title') {
                if (preg_match(self::NUMBER_TITLE, $line['digits'], $m)) {
                    $found[] = [$i, (int) $m[1]];
                }
            } elseif (mb_strlen($line['digits']) <= 90 && (preg_match(self::TITLE_NUMBER, $line['digits'], $m) || preg_match('/^(\d{4})\s+\p{L}[^\d:.]{2,50}$/u', $line['digits'], $m))
                && ! preg_match('/(?:سال|سن[هۀ]|تاریخ|تحریر|شمار[هۀ]|صفح[هۀ]|متوفی|درگذشته|چاپ|بیت|ریاض|ذریعه|(?<!\p{L})[قمصج])\s*\(?\d{4}/u', $line['digits'])) {
                $found[] = [$i, (int) $m[1]];
            }
        }
        // a year or a number of a list is not a shelfmark of the volume
        $numbers = array_column($found, 1);
        sort($numbers);
        $middle = $numbers[intdiv(count($numbers), 2)] ?? 0;

        $found = array_values(array_filter($found, fn ($f) => abs($f[1] - $middle) <= 400));

        return $format === 'number_title' ? self::withMisprints($found) : $found;
    }

    /** The line after a copy's description: its register number closes it. */
    private static function closed(array $lines, int $from, int $next, bool $leading): int
    {
        if ($leading && preg_match(self::TREATISE_COPY, $lines[$from + 1]['digits'] ?? '')) {
            return min($from + 2, $next);
        }
        $size = null;
        for ($i = $from; $i < min($next, $from + 40); $i++) {
            $digits = $lines[$i]['digits'];
            if ($i > $from && ! $lines[$i]['note'] && (preg_match(self::LANGUAGE, $digits) && mb_strlen($digits) < 130 || preg_match('/^(?:مجموع[هۀ]\s*(?:$|[\d(—–-])|1\s*[-ـ–—]+\s*\p{L})/u', $digits))) {
                return $i;
            }
            $size ??= preg_match('/^قطع/u', $digits) ? $i : null;
            if ($size !== null && preg_match(self::REGISTER, $digits)) {
                return $i + 1 < $next && preg_match('/^جدید\s*:?/u', $lines[$i + 1]['digits']) ? $i + 2 : $i + 1;
            }
            if ($size !== null && $i >= $size + 3) {
                break;
            }
        }

        return $size !== null ? $size + 1 : min($from + 2, $next);
    }

    /**
     * The treatises between two lines, number => from, to: they follow one another, and a line with the leaves or the
     * language in brackets goes before a line of a list inside a treatise.
     */
    private static function items(array $lines, int $from, int $to): array
    {
        $found = [];
        for ($i = $from; $i < $to; $i++) {
            if (! $lines[$i]['note'] && preg_match(self::ITEM, $lines[$i]['digits'], $m)) {
                $sign = preg_match(self::TITLE_SIGN, $lines[$i]['digits']) || (mb_strlen($lines[$i]['digits']) < 90 && preg_match('/^\((?:ص|گ|\d)/u', $lines[$i + 1]['digits'] ?? ''));
                $dash = preg_match('/^\d+\s*[-ـ–—.]/u', $lines[$i]['digits']);
                if ($sign || $dash) {
                    $found[] = [$i, (int) $m[1], (bool) $sign];
                }
            }
        }
        $items = [];
        $at = $from - 1;
        $open = 0;
        while (true) {
            $pick = null;
            for ($n = $open + 1; $n <= $open + 4 && $pick === null; $n++) {
                $after = array_filter($found, fn ($f) => $f[0] > $at && $f[1] === $n);
                $strong = array_values(array_filter($after, fn ($f) => $f[2]))[0] ?? null;
                $later = array_values(array_filter($found, fn ($f) => $f[0] > $at && $f[2] && $f[1] > $n && $f[1] <= $n + 3))[0] ?? null;
                $weak = array_values(array_filter($after, fn ($f) => ! $f[2]))[0] ?? null;
                if ($strong && (! $later || $strong[0] < $later[0])) {
                    $pick = $strong;
                } elseif ($weak && (! $later || $weak[0] < $later[0]) && ($n === $open + 1)) {
                    $pick = $weak;
                } elseif ($strong && $n === $open + 1) {
                    $pick = $strong;
                }
            }
            if ($pick === null) {
                break;
            }
            if ($open) {
                $items[$open]['to'] = $pick[0];
            }
            [$at, $open] = $pick;
            $items[$open] = ['from' => $at, 'to' => $to];
        }

        return $items;
    }

    /** The treatise of a number on a page or the one beside it, down to the next number: from, to. */
    private static function itemOn(array $lines, int $from, int $to, int $part, int $page): ?array
    {
        $item = null;
        for ($i = $from; $i < $to && $lines[$i]['page'] <= $page + ($item ? 20 : 1); $i++) {
            if ($lines[$i]['page'] < $page - 1 || $lines[$i]['note'] || ! preg_match(self::ITEM, $lines[$i]['digits'], $m)) {
                continue;
            }
            if ($item === null && (int) $m[1] === $part) {
                $item = $i;
            } elseif ($item !== null && (int) $m[1] === $part + 1) {
                return ['from' => $item, 'to' => $i];
            }
        }

        return $item === null ? null : ['from' => $item, 'to' => $to];
    }

    /** The description of a copy headed with its title: from its script, before the treatises or after them. */
    private static function titledCopy(array $lines, int $from, int $next, array $items): array
    {
        $first = $items ? min(array_column($items, 'from')) : $next;
        $hand = fn (int $i) => (bool) preg_match('/^(?:خط|شمار[هۀ]\s*دفتر)(?!\p{L})/u', $lines[$i]['digits']);
        for ($i = $from + 1; $i < $first; $i++) {
            if ($hand($i)) {
                return [$i, $first];
            }
        }
        for ($i = $next - 1; $items && $i > max(array_column($items, 'from')); $i--) {
            if ($hand($i)) {
                return [$i, $next];
            }
        }

        return [$next, $next];
    }

    private static function join(array $lines, array $ids): ?string
    {
        $text = implode("\n", array_map(fn ($i) => $lines[$i]['text'], $ids));

        return $text === '' ? null : $text;
    }
}
