<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * Catalogues arranged by title, whose copies stand under their work each on a starred line with its shelfmark,
 * «* ۱۲۹۵) نسخ سدۀ دوازدهم، …»: the Malek library catalogue, vols 1–4 (backlog item 147). Its other volumes are read by
 * SerialShelfmarkCatalogueExtractor, which hands these over, since both are one source with one extractor.
 *
 * The work's title, author and incipit are the entry text; the copy's line and the lines that go on from it are the copy
 * text. The print leaves out the star of some copies, «۲۳۶۳) نسخ …», and the bracket of some, «* ۱۹۳۴ نسخ …».
 *
 * A copy stands on every page from its work's title to the last copy of the work, since Fankha cites either page.
 */
class StarredCopyCatalogueExtractor implements EntryTextExtractor
{
    /** A copy's line, with its star: «* ۱۲۹۵) …», «* ۸۶۲ : …», «* (۱۳۴۸ …», «* ۱۰۱۰/۲) …»; one with no number is a copy too. */
    private const STARRED = '/^\*\s*(?:\(?\s*(\d{1,5})(?:\s*\/\s*(\d{1,3}))?(?!\d)|[^\s*])/u';

    /** A copy's line whose star was left out. */
    private const PLAIN = '/^(\d{1,5})\s*(?:\[؟\])?\s*\)\s*\D/u';

    /** Words of a copy's description, which no title has: its leaves, lines, paper, binding, size. */
    private const PHYSICAL = '/\d\s*گ(?!\p{L})|\d\s*س(?!\p{L})|کاغذ\s*(?:ترمه|فرنگی|فستقی|دولت)|جلد\s*(?:میشن|رویه|روغنی|ساغری|تیماج)|شنگرف|×/u';

    /** What follows a title: its author, or how the text begins. */
    private const AFTER_TITLE = '/^[(\[]?\s*(?:تالیف|از(?!\p{L})|اثر|ترجمه|ترجمۀ|ساختۀ|سرودۀ|نگارش|گردآورد|متن\s*از|بنام|چلبی|چند نسخه|اغاز|رساله)/u';

    /** A line that only announces a quotation, which stands on the lines after it: «آغاز :», «انجام (افتاده) :», «در آن آمده :». */
    private const ANNOUNCES = '/^(?:اغا[زر]|انجام)(?:[\s(:].{0,30})?$|:$/u';

    /** The letter a chapter begins with, «ب» or «ـ ر ـ». */
    private const LETTER = '/^[ـ\s]*(?:\p{L}|الف)[ـ\s]*$/u';

    /** How the description of a collection of verse goes on: «غزلیات است به ترتیب تهجی», «دارای شعرهای عربی سپس …». */
    private const GOES_ON = '/^(?:دارای|نخست|سپس|انگاه|با\s*دیباچه|در\s*این\s*نسخه|از\s*دیباچه|گزیده|در\s*مثنوی|بدینگونه)|(?<!\p{L})دارای\s*:$|^(?:هفت|غزل|قصاید|قصیده|مثنوی).*(?:\s|\x{200C})(?:است|هاست)(?!\p{L})/u';

    /** @var array<string, array> the reading of each volume's pages */
    private static array $read = [];

    /** Whether the volume is printed so: its starred copies outnumber the lines that are a number alone. */
    public static function reads(array $pages): bool
    {
        $text = Format::digits(implode("\n", $pages));

        return preg_match_all('/^\s*\*\s*\(?\s*\d/mu', $text) > preg_match_all('/^\s*\[?\d{1,4}\]?\s*(?:\[؟\])?\s*$/mu', $text);
    }

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if (! $pages || ! preg_match('/(\d+)(?:\s*\/\s*(\d+))?/', Format::digits($shelfmark), $m)) {
            return null;
        }
        $key = md5(implode(',', array_keys($pages)) . '|' . array_sum(array_map('strlen', $pages)));
        $read = self::$read[$key] ??= self::read($pages);
        $part = isset($m[2]) ? (int) $m[2] : null;
        $lines = $read['lines'];
        $found = null;
        foreach ($read['works'] as $work) {
            if ($work['page_start'] > $page || $work['page_last'] < $page) {
                continue;
            }
            foreach ($work['copies'] as $copy) {
                if ($copy['number'] !== (int) $m[1] || ($part !== null && $copy['part'] !== null && $copy['part'] !== $part)) {
                    continue;
                }
                // a number printed twice near one place: the one on the page itself
                if (! $found || ($lines[$found[1]['from']]['page'] !== $page && $lines[$copy['from']]['page'] === $page)) {
                    $found = [$work, $copy];
                }
            }
        }
        if (! $found) {
            return null;
        }
        [$work, $copy] = $found;
        $text = range($copy['from'], $copy['to'] - 1);
        $at = $lines[$copy['from']]['page'];
        $last = $lines[$copy['to'] - 1]['page'];
        if ($part !== null && $copy['part'] === null && ($item = self::item($lines, $copy, $part))) {
            $text = [...range($copy['from'], $item['first'] - 1), ...range($item['from'], $item['to'] - 1)];
            $at = $lines[$item['from']]['page'];
            $last = $lines[$item['to'] - 1]['page'];
        }

        return [
            'entry_text' => $work['copies'][0]['from'] > $work['from'] ? self::join($lines, range($work['from'], $work['copies'][0]['from'] - 1)) : null,
            'copy_text' => self::join($lines, $text),
            'page_start' => $work['page_start'],
            'page_end' => $last > $work['page_start'] ? $last : null,
            'shelfmark_page' => $at,
            'entry_number' => null,
        ];
    }

    /**
     * The volume's lines (without footnotes) and its works in order: each with its first line, its pages, and its
     * copies, a copy with its number (null where not printed), its first line and the line after its last.
     *
     * @return array{lines: list<array{page: int, text: string}>, works: list<array>}
     */
    public static function read(array $pages): array
    {
        $lines = [];
        foreach ($pages as $page => $text) {
            foreach (preg_split('/\R/u', (string) $text) as $line) {
                if (trim($line) === '---') {
                    break;
                }
                if (trim($line) !== '') {
                    $lines[] = ['page' => (int) $page, 'text' => trim($line)];
                }
            }
        }
        $plain = array_map(fn ($line) => Format::digits($line['text']), $lines);
        $works = [];
        $from = 0;
        $copies = [];
        $close = function (int $end) use (&$works, &$from, &$copies, $lines) {
            if ($copies) {
                $copies[array_key_last($copies)]['to'] = $end;
                $works[] = ['from' => $from, 'copies' => $copies, 'page_start' => $lines[$from]['page'], 'page_last' => $lines[$end - 1]['page']];
            }
            $from = $end;
            $copies = [];
        };
        foreach ($plain as $i => $text) {
            // the corrections printed after the last copy, «استدراکات», belong to no copy
            if (preg_match('/^(?:استدراک|استدراکات)$/u', $text)) {
                $close($i);

                break;
            }
            if ($head = self::copyHead($text, $plain[$i - 1] ?? '')) {
                if ($copies) {
                    $copies[array_key_last($copies)]['to'] = $i;
                }
                $copies[] = $head + ['from' => $i, 'to' => $i + 1];
            } elseif ($copies && self::isTitle($text, $plain[$i - 1], $plain[$i + 1] ?? '', self::quoted($plain, $i))) {
                $close($i);
            }
            // a page the scan lacks, noted in the text: what stands before it is of another work than what comes after
            if (preg_match('/^\[افتادگی/u', $text)) {
                $close($i + 1);

                continue;
            }
            // the letter a chapter begins with, «ب», or the part's heading, is no part of its first work
            if (! $copies && $from === $i && preg_match('/^(?:[ـ\s]*\p{L}[ـ\s]*|الف|نسخه.{0,2}های خطی|ترکی)$/u', $text)) {
                $from = $i + 1;
            }
        }
        $close(count($lines));

        return ['lines' => $lines, 'works' => $works];
    }

    /**
     * A treatise of a collected volume, whose works are told one by one under its copy, «۳ ـ اصطلاحات صوفیان (۳۳ر ـ ۹۷ر)
     * …»: its first line and the line after its last, with the first line of the list. Null where the list lacks it.
     *
     * @return array{first: int, from: int, to: int}|null
     */
    private static function item(array $lines, array $copy, int $part): ?array
    {
        $items = [];
        $last = 0;
        for ($i = $copy['from'] + 1; $i < $copy['to']; $i++) {
            // a number out of order belongs to a list inside a treatise; one may be missing or misprinted
            if (preg_match('/^(\d{1,3})\s*[-–ـ](?!\s*\d)/u', Format::digits($lines[$i]['text']), $m) && $m[1] > $last && $m[1] <= $last + 2) {
                $items[$last = (int) $m[1]] = $i;
            }
        }
        // where the next number is missing, its treatise stands unseen in this one's text: the whole list is given then
        if (count($items) < 2 || ! isset($items[$part]) || ($part < $last && ! isset($items[$part + 1]))) {
            return null;
        }

        return ['first' => reset($items), 'from' => $items[$part], 'to' => $items[$part + 1] ?? $copy['to']];
    }

    /** The number (and part) of the copy a line begins, null when it begins none. */
    private static function copyHead(string $text, string $before): ?array
    {
        if (preg_match(self::STARRED, $text, $m)) {
            return ['number' => isset($m[1]) ? (int) $m[1] : null, 'part' => isset($m[2]) ? (int) $m[2] : null];
        }
        // «(درگذشتۀ / ۹۱۱) …» closes a bracket of the line before
        if (preg_match(self::PLAIN, $text, $m) && (mb_strrpos($before, '(') ?: 0) <= (mb_strrpos($before, ')') ?: 0)) {
            return ['number' => (int) $m[1], 'part' => null];
        }

        return null;
    }

    /** Whether a line stands in a quotation announced on a line of its own, «آغاز :», with nothing but verse between. */
    private static function quoted(array $plain, int $i): bool
    {
        for ($j = $i - 1; $j >= max(0, $i - 14); $j--) {
            if (preg_match(self::ANNOUNCES, $plain[$j])) {
                return true;
            }
            if (preg_match(self::LETTER, $plain[$j]) || self::copyHead($plain[$j], $plain[$j - 1] ?? '')) {
                return false;
            }
        }

        return false;
    }

    /** Whether a line after a copy is the next work's title, not the copy's description going on. */
    private static function isTitle(string $text, string $before, string $next, bool $quoted): bool
    {
        if (preg_match(self::LETTER, $text)) {
            return true;
        }
        if (preg_match(self::GOES_ON, $text) || preg_match('/^[(.\s]*(?:اغاز(?! و ?انجام ?\()|\.)/u', $text) || ! preg_match('/\p{L}{2}/u', $text)) {
            return false;
        }
        // a verse of the quotation, not the title after it: that one has its author on the next line, or is a poet's divan,
        // or ends in a colon
        if ($quoted && ! str_ends_with($text, ':') && ! preg_match('/^(?:دیوان(?!\p{L})|کلیات(?!\p{L})|شرح\s|مثنوی$)/u', $text) && (mb_strlen($text) > 80
            || ! preg_match(self::AFTER_TITLE, $next) && ! preg_match('/^از\p{L}/u', $next) || preg_match('/^(?:اغاز|از[^(.،\d]{0,50}$)/u', $next))) {
            return false;
        }
        // «الدعاء (کتاب -) در این کتابخانه چندین …»: a title turned round, whatever goes on after it
        if (preg_match('/^[^(]{2,40}\((?:کتاب|رساله)\s*[-–ـ]\s*\)/u', $text)) {
            return true;
        }
        // a verse, an incipit before its «انجام», or what a line ending in a colon announces, «آغاز :»
        if (preg_match('/^انجام/u', $next) || preg_match('/\S {3,}\S/u', $text) || preg_match('/:$/u', $before)) {
            return false;
        }
        // «هفت اقلیم» and «از امین احمد رازی …»: the author's long line may name another copy's leaves or a page «س ۷۰۶»
        $author = mb_strlen($text) <= 60 && ! preg_match('/[.،]$/u', $text) && preg_match('/^(?:تالیف|از(?!\s*(?:ان|روی|اغاز)(?!\p{L})))/u', $next);
        if (preg_match('/^(?:اغاز(?! و ?انجام ?\()|انجام|نخستین|اخرین|(?:باب|فصل)[\s(]|[\d«×*])/u', $text) || preg_match(self::PHYSICAL, $text)
            || (! $author && preg_match(self::PHYSICAL, $next) && ! self::copyHead($next, $text))) {
            return false;
        }
        // the end of a quotation begun on a line before
        if (str_ends_with($text, '»') && ! str_contains($text, '«')) {
            return false;
        }
        $sentence = (bool) preg_match('/(?:^|[\s\x{200C}])است(?!\p{L})|^قسمتی/u', $text);
        $followed = $author || preg_match(self::AFTER_TITLE, $next);
        // an incipit's next line is a title only with its author after it
        if (! $followed && preg_match('/^اغاز/u', $before)) {
            return false;
        }
        $length = mb_strlen($text);
        if (preg_match('/[.،؛:]$/u', $text)) {
            return ! $sentence && $length <= (str_ends_with($text, ':') ? 70 : 60) && (str_ends_with($text, ':') || ($followed && ! preg_match('/^اغاز/u', $next)));
        }

        return $length <= ($followed ? 200 : 110);
    }

    /** The lines, a paragraph each. */
    private static function join(array $lines, array $ids): ?string
    {
        $text = implode("\n", array_map(fn ($i) => $lines[$i]['text'], $ids));

        return $text === '' ? null : $text;
    }
}
