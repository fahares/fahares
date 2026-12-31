<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * The «نشریۀ نسخه‌های خطی» of Tehran University: each volume holds the lists of many libraries, each in its own form,
 * so a number says a copy only near the page it is cited at, and with the title of its work.
 *
 * - «(۴۱) المثل السائر : …», «۱۴ - شرح …», and «(۶۷۷)» alone above the title: the copy is the item of a list
 * - «* ۸۰۴ ، نستعلیق …», «* ۱۵۹- …»: a copy under the title of its work, which stands above it
 * - «حلبة الکمیت : … ، ش ۷۸۹ ، نسخ …», «… ، ش ۲ مجموعۀ ۳۵۴», «ش ۸/ ۲۴۶», «… (ش ۱۱۳)»: the copy within the line
 * - «شمارۀ ۴۰۵۹.» alone, below the copy it closes (the Vaziri library, vol. 13)
 * - no number at all: the copy is known by its title, where one work of the page has it
 *
 * The treatises of a collected volume are «۱- …», after its number or, in vol. 7, before it. The text of a treatise is
 * the entry's, and the head of the collected volume the copy's.
 */
class NashriyyeCatalogueExtractor extends LinedCatalogueExtractor
{
    private const LEAD = '/^(\(\s*)?(\d{1,4})\s*(?(1)\)|(?:' . self::DASH . '+|\)|\.(?!\d)))\s*/u';

    private const STAR = '/^(?:[*☆٭]\s*' . self::DASH . '*\s*[A-Z]{0,2}|[عف])\s*(\d{1,5})(?!\d|\/)/u';

    /** A copy whose star the print or its reading lacks: «۵۲۹،نستعلیق …», «۴۶، در دو مجلد». */
    private const BARE = '/^(\d{1,5})\s*[،,]\s*(?:(?:به|در)?\s*(?:نسخ|نستعلیق|شکسته|تعلیق|ثلث|بخط)|در\s*(?:دو|سه|چهار)\s*(?:مجلد|جلد))/u';

    private const CLOSE = '/^شماره?[هۀ]?ٔ?\s*(\d{1,5})(?:\s*(?:و|تا|،)\s*(\d{1,5}))?\s*\.?$/u';

    /** A line «… :» that does not name a work. */
    private const LABEL = '/^(?:و\s|[اآا]غاز|انجام|پایان|مالک|وقف(?! ?نامه)|کاغذ|جلد|عنوان|چنین|در(?:\s|این|ان\s|پایان|اغاز|هامش|گذشت)|از\s|این\s|ان\s|که\s|مقدمه(?! ?ال)|خاتمه|فصل(?! ?ال)|باب\s(?!حادی)|نسخه|نسخ\s|نستعلیق|شکسته|بند(?:ی|ها|\s)|قال\s|بسمله|دارای|سپس|پس\s|بیت|نیز|اینک|یادداشت|مهر\s|رک|بنگرید|ص\s|ش\s|ج\s|قطع\s|قطع:|خط\s|مورخ|بی.?تا|ناشناس|رجوع|تاریخ (?:کتابت|تحریر|نسخ)|ردیف|با\s|به\s|بر\s|تا\s|نخستین|اخرین|هامش|بخط)/u';

    private const COLLECTED = '/^(?:\(?\d+\)?\s*' . self::DASH . '*\s*)?(?:دو\s|یک\s)?(?:مجموع|جنگ|رسائل|رساله ?های|بیاض)/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if (! isset($pages[$page]) || ! preg_match('/\S/u', $shelfmark)) {
            return null;
        }
        // vol 1, the list of an exhibition (step 14.959)
        if (VariedCatalogueExtractor::format($pages) === 'exhibited') {
            return app(VariedCatalogueExtractor::class)->extract($pages, $shelfmark, $page, $hints);
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $digits = Format::digits($shelfmark);
        preg_match('/(\d+)(?:\s*\/\s*(\d+))?/', $digits, $m);
        $unnumbered = (bool) preg_match('/^\s*(?:بدو|بی)/u', $digits);
        $number = $unnumbered || ! $m ? null : (int) $m[1];
        $part = $unnumbered ? (isset($m[1]) ? (int) $m[1] : null) : (isset($m[2]) ? (int) $m[2] : null);

        $places = [];
        foreach ($number === null ? [] : $copies[$number] ?? [] as $mark) {
            $near = $lines[$mark['line']]['page'];
            // a collected volume may have opened many pages before its treatise
            if ($near < $page - ($part ? 30 : 6) || $near > $page + 12) {
                continue;
            }
            if ($place = self::place($lines, $mark, $part, $page, $hints)) {
                $places[] = $place;
            }
        }
        if (! empty($hints['strict_part']) && $part !== null) {
            $places = array_values(array_filter($places, fn ($p) => $p['part']));
        }
        if (! $places && $number !== null && preg_match('/عکس/u', $digits)) {
            $places = self::photographs($lines, $number, $page);
        }
        if (! $places) {
            $places = self::named($lines, $page, $part, $unnumbered ? null : $number, $hints);
        }
        if (! $places) {
            return null;
        }
        // read again, the copy is on the page it was found on
        $close = $hints['shelfmark_page'] ?? $page;
        // away from the page it is cited at, only the title tells the copy from another library's
        if (($hints['cited'] ?? $page) !== $page && ! ($places = array_filter($places, fn ($p) => $p['fit'] >= 0.5))) {
            return null;
        }
        $rank = fn ($p) => [-round($p['fit'], 2), -$p['weight'], abs($p['at'] - $close), $p['from']];
        usort($places, fn ($a, $b) => $rank($a) <=> $rank($b));
        $place = $places[0];
        $ids = range($place['from'], $place['to'] - 1);
        // the end of the last item of a list was not found
        if (! $place['part'] && array_sum(array_map(fn ($i) => mb_strlen($lines[$i]['text']), [...$ids, ...$place['copy']])) > 7000) {
            return null;
        }
        $start = $lines[$place['from']]['page'];
        $end = $lines[max($place['to'], $place['copy'] ? max($place['copy']) + 1 : 0) - 1]['page'];

        return [
            'entry_text' => self::join($lines, self::trimmed($lines, $ids)),
            'copy_text' => $place['copy'] ? self::join($lines, self::trimmed($lines, $place['copy'])) : null,
            'page_start' => $start,
            'page_end' => $end > $start ? $end : null,
            'shelfmark_page' => $place['at'],
            'entry_number' => $place['number'],
        ];
    }

    protected static function copies(array $lines): array
    {
        $copies = [];
        $add = function (int $number, int $line, string $kind, ?int $part = null) use (&$copies) {
            $copies[$number][] = compact('line', 'kind', 'part', 'number');
        };
        foreach ($lines as $i => $line) {
            $text = $line['digits'];
            if (preg_match(self::CLOSE, $text, $m)) {
                $add((int) $m[1], $i, 'close');
                isset($m[2]) && $add((int) $m[2], $i, 'close');

                continue;
            }
            if (preg_match(self::LEAD, $text, $m)) {
                $add((int) $m[2], $i, 'item');
            } elseif (preg_match(self::STAR, $text, $m)) {
                $add((int) $m[1], $i, 'star');
            } elseif (preg_match(self::BARE, $text, $m)) {
                $add((int) $m[1], $i, 'star');
            }
            foreach (self::inline($text) as [$number, $part]) {
                $add($number, $i, 'inline', $part);
            }
        }

        return $copies;
    }

    /** The shelfmarks within a line: number and, for «ش ۲ مجموعۀ ۳۵۴», the treatise. @return list<array{0: int, 1: ?int}> */
    private static function inline(string $text): array
    {
        $found = [];
        $sign = '(?<![\p{L}\d])ش(?:ماره?[هۀ]?ٔ?)?\s*';
        $text = preg_replace_callback('/' . $sign . '(\d{1,3}(?:\s*(?:و|،|تا|' . self::DASH . ')\s*\d{1,3})*)\s*(?:از\s*)?(?:مجموع|جنگ)[هۀ]?ٔ?\s*(?:ش\s*)?(\d{1,5})/u', function ($m) use (&$found) {
            preg_match_all('/\d+/', $m[1], $parts);
            foreach ($parts[0] as $part) {
                $found[] = [(int) $m[2], (int) $part];
            }

            return ' ';
        }, $text);
        // «ش ۸/ ۲۴۶» is printed in either order
        $text = preg_replace_callback('/' . $sign . '(\d{1,5})\s*\/\s*(\d{1,5})(?!\s*\/|\d)/u', function ($m) use (&$found) {
            $found[] = [(int) $m[1], (int) $m[2]];
            $found[] = [(int) $m[2], (int) $m[1]];

            return ' ';
        }, $text);
        preg_match_all('/' . $sign . '((?:[A-Z]{1,2}\s*)?\d{1,5}(?:\s*و\s*(?:ش\s*)?\d{1,5})*)(?![\d\/])/u', $text, $m);
        foreach ($m[1] as $numbers) {
            preg_match_all('/\d+/', $numbers, $n);
            foreach ($n[0] as $number) {
                $found[] = [(int) $number, null];
            }
        }
        // «۵ - پنج گنج : … ، با پنج سرلوح (۸۲).»
        if (preg_match('/\((\d{1,4})\)\s*\.?$/u', $text, $m)) {
            $found[] = [(int) $m[1], null];
        }
        if (preg_match('/^(?:\(?\d+\)?\s*' . self::DASH . '*\s*)?(?:مجموع|جنگ)[هۀ]?ٔ?(?:\s*[:،]?\s*(\d{1,5})(?![\d\/])|.*?[\s،](?<![A-Z.])[A-Z]\s?(\d{2,5}))/u', $text, $m)) {
            $found[] = [(int) ($m[2] ?? $m[1]), null];
        }

        return $found;
    }

    /** The copy of one mark, or its treatise, when it is on the page. */
    private static function place(array $lines, array $mark, ?int $part, int $page, array $hints): ?array
    {
        $i = $mark['line'];
        if ($mark['part'] !== null && $part !== null && $mark['part'] !== $part) {
            return null;
        }
        if ($mark['part'] !== null && $part === null) {
            return null;
        }
        [$head, $from, $to] = self::block($lines, $mark, $page, $hints, $mark['part'] === null ? $part : null);
        $lead = preg_match(self::LEAD, $lines[$head]['digits'], $m) ? (int) $m[2] : null;
        $weight = ['close' => 4, 'star' => 4, 'inline' => 3, 'item' => 2][$mark['kind']];
        if ($part !== null && $mark['part'] === null) {
            // the treatises are listed under the number, or above it (vol. 7)
            if ($mark['kind'] === 'star' && preg_match('/^1\s*(?:' . self::DASH . '|[.)])/u', $lines[$i + 1]['digits'] ?? '')) {
                $head = $i;
            }
            $own = self::treatise($lines, $head + ($mark['kind'] === 'close' && ! preg_match('/^1\s*[.\-]/u', $lines[$head]['digits']) ? 1 : ($mark['kind'] === 'item' ? 1 : 0)), $mark['kind'] === 'close' ? $i : $to, $part, $hints);
            if ($own) {
                // a star after the treatises closes the last of them
                $own[1] = $own[0] < $i ? min($own[1], $i) : $own[1];
                $fit = self::fit($hints, self::head($lines, $own[0], 220));
                // Fankha's number may be one off the print's: the one treatise that has the title
                if ($fit < 0.3 && ! self::general($hints) && ($other = self::titled($lines, $head + 1, $mark['kind'] === 'close' ? $i : $to, $hints))) {
                    $own = $other;
                    $fit = 0.66;
                }
                if ($lines[$own[0]]['page'] > $page || $lines[$own[1] - 1]['page'] < $page) {
                    return null;
                }
                if ($fit < 0.3 && $mark['kind'] === 'item' && ! preg_match('/مجموع|جنگ|رسائل|دارای|رساله/u', self::head($lines, $head, 160))) {
                    return null;
                }
                $first = self::treatise($lines, $head, $to, 1, [])[0] ?? $own[0];
                $copy = $first > $head ? range($head, $first - 1) : [];
                if ($i > $own[0]) {
                    $copy = [...$copy, ...($mark['kind'] === 'close' ? self::closing($lines, $own[0], $i) : range($i, $to - 1))];
                }

                return ['from' => $own[0], 'to' => $own[1], 'copy' => $copy, 'at' => $lines[$i]['page'], 'fit' => $fit, 'weight' => $weight + 1, 'part' => true, 'number' => $lead];
            }
            $weight -= 2;
        }
        if ($lines[$head]['page'] > $page || max($lines[$i]['page'], $lines[$head]['page']) < $page) {
            return null;
        }
        $fit = self::fit($hints, self::head($lines, $head, 220));
        if ($part !== null && $mark['part'] === null && $fit < 0.3 && preg_match(self::COLLECTED, $lines[$head]['digits'])) {
            $fit = 0.3;
        }
        // «(مجلس ش ۴۹۶)» is another library's copy; «… (ش ۱۱۳).» is the copy's own
        if ($mark['kind'] === 'inline' && preg_match('/\((?!\s*ش)[^()]*ش\s*' . $mark['number'] . '(?!\d)[^()]*\)/u', $lines[$i]['digits'])) {
            $weight -= 2;
        }
        // a number of a list, or one said in passing («مجلس ش ۱۲»), needs the title of the work
        if ($fit < 0.3 && ! in_array($mark['kind'], ['star', 'close'], true)) {
            $said = preg_replace('/\([^()]*(?:\)|$)/u', ' ', $lines[$i]['digits']);
            $own = preg_match('/^\(\d+\)$/u', $lines[$i]['digits']) || $mark['kind'] === 'inline' && preg_match('/نسخ|نستعلیق|شکسته|سده|نوشت|مورخ|مجموع/u', $said) && in_array([$mark['number'], $mark['part']], self::inline($said), true);
            if ((! $own || $mark['part'] !== null) && ! self::general($hints)) {
                return null;
            }
        }
        if ($part !== null && $mark['part'] === null && $fit < 0.5) {
            // a collected volume whose treatises are named in a row
            $all = $to - $head < 40 && preg_match(self::COLLECTED, $lines[$head]['digits']) ? implode(' ', array_map(fn ($l) => $l['digits'], array_slice($lines, $head, $to - $head))) : '';
            if ($all === '' || self::fit($hints, $all) < 0.66) {
                return null;
            }
        }
        $own = $mark['kind'] === 'star' || ($mark['kind'] === 'inline' && $head < $i);

        return ['from' => $head, 'to' => $own ? max($head + 1, $from) : $to, 'copy' => $own ? range($i, max($i + 1, $to) - 1) : [], 'at' => $lines[$i]['page'],
            'fit' => $fit, 'weight' => $weight, 'part' => $mark['part'] !== null, 'number' => $lead];
    }

    /** The one treatise of a collected volume that has the title of the work. @return array{0: int, 1: int}|null */
    private static function titled(array $lines, int $from, int $to, array $hints): ?array
    {
        $found = [];
        for ($i = $from; $i < $to; $i++) {
            if (preg_match('/^(\d{1,3})\s*(?:' . self::DASH . '+|[.)])\s*\p{L}/u', $lines[$i]['digits'], $m) && self::fit($hints, mb_substr($lines[$i]['digits'], 0, 90)) >= 0.66) {
                $found[] = [$i, (int) $m[1]];
            }
        }

        return count($found) === 1 ? self::treatise(array_slice($lines, 0, $to), $found[0][0], $to, $found[0][1], $hints) : null;
    }

    /** Where the work of a mark begins, where its first copy, and where the mark's own text ends. @return array{0: int, 1: int, 2: int} */
    private static function block(array $lines, array $mark, int $page, array $hints, ?int $part): array
    {
        $i = $mark['line'];
        if ($mark['kind'] === 'item') {
            return [$i, $i + 1, self::next($lines, $i)];
        }
        if ($mark['kind'] === 'close') {
            for ($head = $i - 1; $head > 0 && ! preg_match(self::CLOSE, $lines[$head]['digits']) && $lines[$i]['page'] - $lines[$head]['page'] < 8; $head--);

            return [min($i, $head + 1), $i, $i + 1];
        }
        $head = $i;
        if ($mark['kind'] === 'star' || preg_match('/^[*☆٭]\s*' . self::DASH . '|^(?:[*☆٭]\s*)?' . self::DASH . '*\s*ش(?:ماره)?\s*\d/u', $lines[$i]['digits'])
            // «در مکنون: برکوی افندی ، ش ۳۲۶» is a title of its own
            || (preg_match(self::LABEL, $lines[$i]['digits']) && ! preg_match('/^(?![اآ]غاز|انجام)[^:،]{3,40}:[^:]{0,60}ش\s*\d/u', $lines[$i]['digits']))) {
            [$head, $first] = self::above($lines, $i, $hints, $mark['kind'] === 'star' && $part !== null);
        }
        $collected = $mark['part'] === null && preg_match(self::COLLECTED, $lines[$head]['digits']) || ($part !== null && $mark['part'] === null && preg_match('/^1\s*' . self::DASH . '/u', $lines[$i + 1]['digits'] ?? ''));
        if ($head === $i && preg_match(self::LEAD, $lines[$i]['digits'])) {
            return [$i, $i + 1, self::next($lines, $i)];
        }
        for ($to = $i + 1; $to < min(count($lines), $i + 400); $to++) {
            $text = $lines[$to]['digits'];
            if ($lines[$to]['page'] - $lines[$to - 1]['page'] > 1 || preg_match('/^[*☆٭]/u', $text) || preg_match(self::BARE, $text) || preg_match('/^(?:' . self::DASH . '*\s*ش\s*\d|نیز\s)/u', $text)
                || preg_match('/^\p{L}{1,2}$/u', $text) || preg_match(self::COLLECTED, $text)) {
                break;
            }
            if (! $collected && (self::names($text) || preg_match(self::LEAD, $text) || (self::inline($text) && ! preg_match(self::LABEL, $text) && preg_match('/^\p{L}/u', $text)))) {
                break;
            }
            if ($collected && ! preg_match(self::LEAD, $text) && self::inline($text) && preg_match('/^\p{L}[^:]{2,80}:[^:]*ش\s*\d/u', $text)) {
                break;
            }
        }

        return [$head, $first ?? $head + 1, $to];
    }

    /** The line that names the work of the copy at $i, and the work's first copy. */
    private static function above(array $lines, int $i, array $hints, bool $treatise): array
    {
        $first = $i;
        $is = fn ($k) => preg_match(self::STAR, $lines[$k]['digits']) || preg_match(self::BARE, $lines[$k]['digits'])
            || preg_match('/^[*☆٭]\s*' . self::DASH . '*\s*(?:ش(?:ماره)?\s*\d|' . self::DASH . '|' . self::SCRIPTS . '|نسخه|بیاض|$)/u', $lines[$k]['digits']);
        for ($k = $i - 1; $k >= max(0, $i - 120); $k--) {
            if ($is($k)) {
                // the copy just above is of the same work, unless a title came between them
                if ($k === $i - 1) {
                    $first = $i = $k;

                    continue;
                }
                $head = self::heading($lines, $k + 1, $i, $hints, $treatise);
                if ($head !== null) {
                    return [$head, $first];
                }
                $first = $i = $k;
            }
        }

        return [self::heading($lines, max(0, $k + 1), $i, $hints, $treatise) ?? $i, $first];
    }

    /** Among the lines between two copies, the last that names a work. */
    private static function heading(array $lines, int $from, int $to, array $hints, bool $treatise): ?int
    {
        $best = null;
        $list = false;
        for ($k = $from; $k < $to; $k++) {
            $text = preg_replace('/^[*☆٭]\s*/u', '', $lines[$k]['digits']);
            if (preg_match(self::LABEL, $text) || preg_match('/^[\d«(]/u', $text) && ! preg_match(self::LEAD, $text)) {
                continue;
            }
            $fit = self::fit($hints, mb_substr($text, 0, 110));
            // a line after a full stop may be a title without a colon, «منشآت فارسی به نظم و نثر»; the first of such lines
            $within = $list;
            $list = $list || preg_match(self::COLLECTED, $text);
            if (preg_match(self::LEAD, $text, $m) && ($m[1] !== '' || ! $list && preg_match('/\d\D{3,}:/u', $text))) {
                $best = [$k, 1]; // the item of a numbered list the copy stands in

                continue;
            }
            if ($list && $treatise && preg_match(self::LEAD, $text)) {
                // «۱۹– جنگ :» opens the volume sought, «۱- …» is one of its treatises
                $best = $within ? $best : [$k, 1];

                continue;
            }
            $score = $fit >= 0.5 ? 2 + $fit : (preg_match(self::LEAD, $text) ? 0
                : (self::names($text) || preg_match(self::COLLECTED, $text) || $text !== $lines[$k]['digits'] ? 1
                : ($k > 0 && preg_match('/^\p{L}/u', $text) && preg_match('/[.)]\s*$/u', $lines[$k - 1]['digits'])
                    && ! preg_match('/^.{0,45}\s(?:است|دارد|ست|شده)(?!\p{L})/u', $text) ? 0.5 : 0)));
            if ($score > 0 && ($best === null || $score > $best[1] || ($score === $best[1] && $score >= 1))) {
                $best = [$k, $score];
            }
        }

        return $best[0] ?? null;
    }

    /** The next item of a list after the one at $i; the treatises of a collected volume are counted apart. */
    private static function next(array $lines, int $i): int
    {
        preg_match(self::LEAD, $lines[$i]['digits'], $m);
        [$paren, $number] = [$m[1] !== '', (int) $m[2]];
        $inner = null;
        $collected = preg_match('/مجموع|جنگ|دارای|رسائل|گنج|دو رساله/u', self::head($lines, $i, 160));
        for ($k = $i + 1; $k < min(count($lines), $i + ($collected ? 500 : 90)); $k++) {
            // the next library: «۲۲- چند نسخۀ خصوصی دیگر», or its list from «(۱)» again
            if ($lines[$k]['page'] - $lines[$k - 1]['page'] > 1
                || preg_match('/^\d{1,3}\s*' . self::DASH . '\s*(?:چند نسخ|نسخه ?های|کتابخانه|نسخ خطی|موز[هۀ]|مجموع[هۀ]ٔ? (?:اقای|شخصی))/u', $lines[$k]['digits'])
                || preg_match('/^(?:نسخه ?های (?:خطی|اقای)|کتابخان[هۀ])[^:]{0,60}$/u', $lines[$k]['digits'])) {
                return $k;
            }
            if (! preg_match(self::LEAD, $lines[$k]['digits'], $m) || ($m[1] !== '') !== $paren) {
                continue;
            }
            $here = (int) $m[2];
            if (($paren || (! $collected && $here === 1 && $number > 2)) && $here <= $number - 3) {
                return $k;
            }
            if ($here > $number && $here <= $number + 5 && ($paren || $inner === null || $inner !== $here - 1)) {
                return $k;
            }
            if (! $paren && ($here === 1 || $inner === $here - 1)) {
                $inner = $here;
            }
        }

        // the last of its list
        for ($k = $i + 1; $k < min(count($lines), $i + 12) && $lines[$k]['page'] === $lines[$i]['page']; $k++) {
            if (preg_match('/^(?:فهرست|کتابخانه)/u', $lines[$k]['digits'])) {
                break;
            }
        }

        return $k;
    }

    /** The lines of a page; the volume's lines are in the order of its pages. @return list<int> */
    private static function onPage(array $lines, int $page): array
    {
        [$low, $high] = [0, count($lines)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $lines[$middle]['page'] < $page ? $low = $middle + 1 : $high = $middle;
        }
        for ($end = $low; $end < count($lines) && $lines[$end]['page'] === $page; $end++);

        return $end > $low ? range($low, $end - 1) : [];
    }

    /** «(۱۶۴)» at the end of a line of the photographs of the National Library. */
    private static function photographs(array $lines, int $number, int $page): array
    {
        $found = [];
        foreach (self::onPage($lines, $page) as $i) {
            $line = $lines[$i];
            if (preg_match('/\(\s*' . $number . '(?:\s*(?:تا|و|' . self::DASH . ')\s*\d+)?\s*\)\s*\.?$/u', $line['digits'])) {
                for ($head = $i; $head > 0 && $head > $i - 6 && ! preg_match(self::LEAD, $lines[$head]['digits']); $head--);
                $found[] = ['from' => $head, 'to' => $i + 1, 'copy' => [], 'at' => $page, 'fit' => 1, 'weight' => 1, 'part' => false, 'number' => null];
            }
        }

        return count($found) === 1 ? $found : [];
    }

    /** A copy without a number of its own in print: the one line of the page that names its work. */
    private static function named(array $lines, int $page, ?int $part, ?int $number, array $hints): array
    {
        $found = [];
        foreach (self::onPage($lines, $page) as $i) {
            $text = preg_replace('/^[*☆٭]\s*/u', '', $lines[$i]['digits']);
            $lead = preg_match(self::LEAD, $text, $m) ? (int) $m[2] : null;
            if ($part !== null ? $lead !== $part : ($lead === null && ! preg_match('/^\p{L}/u', $text) || preg_match(self::LABEL, $text))) {
                continue;
            }
            if ($number !== null && $part === null && $lead !== null && $lead !== $number) {
                continue; // the item of another number
            }
            $name = preg_split('/(?<=.{8})[:،(]/u', preg_replace(self::LEAD, '', $text), 2)[0];
            $fit = self::fit($hints, mb_substr($name, 0, 90));
            if ($fit < ($part !== null ? 0.3 : 0.6) && ! ($part !== null && self::general($hints))) {
                continue;
            }
            if ($lead !== null) {
                $to = $part !== null ? (self::treatise($lines, $i, min(count($lines), $i + 60), $part, $hints)[1] ?? $i + 1) : self::next($lines, $i);
            } else {
                for ($to = $i + 1; $to < min(count($lines), $i + 60); $to++) {
                    $next = $lines[$to]['digits'];
                    if (preg_match('/^\p{L}{1,2}$/u', $next) || $lines[$to]['page'] - $lines[$to - 1]['page'] > 1 || self::names($next) || preg_match(self::COLLECTED, $next)) {
                        break;
                    }
                }
            }
            // a copy of another number stands under the title
            for ($k = $i, $other = false; $k < $to && $number !== null; $k++) {
                $other = $other || preg_match(self::STAR, $lines[$k]['digits']) || preg_match('/(?<![\p{L}\d(])ش\s*\d/u', $lines[$k]['digits']);
            }
            if (! $other) {
                $found[] = ['from' => $i, 'to' => $to, 'copy' => [], 'at' => $page, 'fit' => $fit, 'weight' => 0, 'part' => $part !== null, 'number' => null];
            }
        }
        usort($found, fn ($a, $b) => $b['fit'] <=> $a['fit']);

        return $found && (count($found) === 1 || $found[0]['fit'] > $found[1]['fit']) ? [$found[0]] : [];
    }

    /** «منطق : ابن سینا …», «دیوان عماد فقیه: …»: the first words of a work. */
    private static function names(string $text): bool
    {
        return preg_match('/^(?![\d\[(«])\p{L}[^:«»؟×]{2,110}?(?:\([^():]{1,60}\)\s*)?:/u', $text) && ! preg_match(self::LABEL, $text);
    }

    /** The first line of a work, with the one after it where the first is too short to name it. */
    private static function head(array $lines, int $i, int $length): string
    {
        $text = $lines[$i]['digits'];

        return mb_substr(mb_strlen($text) < 45 ? $text . ' ' . ($lines[$i + 1]['digits'] ?? '') : $text, 0, $length);
    }

    /** The date and the number below the treatises of a collected volume. @return list<int> */
    private static function closing(array $lines, int $from, int $at): array
    {
        for ($k = $at; $k > $from + 1 && preg_match('/^(?:مورّ?خ|بی.?تا|نسخه|نستعلیق|با\s)/u', $lines[$k - 1]['digits']); $k--);

        return range($k, $at);
    }

    /** What part of the words of the work's title a text has. */
    private static function fit(array $hints, string $text): float
    {
        $words = array_values(array_unique(array_filter(array_map([self::class, 'letters'], preg_split('/[^\p{L}]+/u', (string) value($hints['title'] ?? null))), fn ($w) => mb_strlen($w) > 2)));
        if (! $words) {
            return 0;
        }
        $plain = fn ($w) => strtr($w, ['ئ' => 'ی', 'ؤ' => 'و', 'ء' => '']);
        $words = array_map($plain, $words);
        $text = $plain(self::letters($text));
        $has = array_map(fn ($w) => str_contains($text, $w), $words);
        $part = count(array_filter($has)) / count($words);
        // Fankha has the whole title, the print often its first words: «السرائر», «بحار الانوار»
        $common = '/^(?:رسال|شرح|کتاب|حاشی|دیوان|مجموع|ترجم|تفسیر|مختصر|منتخب|تعلیق|جواب|اجوب|رساله|فوائد|قصید|خواص)/u';
        if ($has[0] && ($has[1] ?? false) && ! (preg_match($common, $words[0]) && preg_match($common, $words[1]))) {
            return max($part, 0.6);
        }

        if ($has[0] && ! preg_match($common, $words[0]) && mb_strlen($words[0]) > 3 && mb_strpos($text, $words[0]) < 12) {
            return max($part, 0.4);
        }
        // another form of a word: «وجودیه» and «رسالۀ وجود», «لطائف الظرائف» and «لطایف الطوایف»
        $like = array_filter($words, fn ($w) => mb_strlen($w) > 4 && ! preg_match($common, $w) && str_contains($text, mb_substr($w, 0, 4)));

        return $like ? max($part, 0.3) : $part;
    }

    /** A title that says only the kind of the text, which the print puts otherwise: «اشعار», «طبی», «ادعية». */
    private static function general(array $hints): bool
    {
        return (bool) preg_match('/^(?:اشعار|طب|ادعی|رسال[هة]|فلسف|یادداشت|عنوان|نامه|جنگ|دیوان|متفرق|حدیث|احادیث|فقه|نجوم|ریاض|عرفان|کلام|حساب|تاریخ|مکاتب|مکاتیب|منش|فوائد|مجموع|لغز|حکای|مناجات|شعر)[^\s]{0,3}\s*(?:\(.*\))?$/u',
            trim(Format::digits((string) value($hints['title'] ?? null))));
    }

    /** Without the letters that head the parts of an alphabetical list. @return list<int> */
    private static function trimmed(array $lines, array $ids): array
    {
        while (count($ids) > 1 && preg_match('/^(?:\p{L}{1,3}|الف|نسخه.?های (?:عربی|فارسی|ترکی).{0,12}|[.\s]+)$/u', $lines[end($ids)]['digits'])) {
            array_pop($ids);
        }

        return $ids;
    }
}
