<?php

namespace App\Sources\Extractors;

/**
 * The catalogue of the Sepahsalar school, vols 3 to 5 (step 14.869): the works in the order of their titles, each
 * with its copies under it.
 *
 * - vols 3 and 4: «(۹۲) احکام الاعوام (نجوم . فارسی)», and each copy under its shelfmark alone on a line, «۶۴۵»,
 *   «۲۲۸ صدر».
 * - vol. 5: «(۱۶۱۴) رسالۀ عرفانی : …», or without a number «روضة الازهار : …», and a copy is «۲۹۱۳ : ش۳۹ دفتر، …».
 *
 * The entry text is the work, the copy text the copy. A treatise's place in its collected volume is said by its copy,
 * «۲۵۳۳» and «ش ۴ دفتر ۱۶۱ - ۱۶۴ پ»: a shelfmark that comes under many works is told by it, and by the work's title.
 */
class SepahsalarCatalogueExtractor extends LinedCatalogueExtractor
{
    private const WORK = '/^\((\d{1,4})\s*(?:مکرر\s*)?(?:\)$|\)?\s*(?![\d)،,.:\-–ـ])\S)/u';

    private const COPY = '/^\*?\s*(\d{1,5})\s*(صدر|مشیر|مکرر|ض)?\s*(?:\(?\s*مکرر\s*\)?)?\s*(?:دوم\s*)?(?:[.*]?$|[:؛](?!\s*\d+\s*$))/u';

    /** The colon of vol. 5 is sometimes another sign or none: «۵۹۷۷ ، نسخ …», «۱۸۷۲ ش ۲ دفتر …», «۵۸۶۲ ) نسخ …», «۵۴۹د : …». */
    private const LOOSE = '/^(\d{2,5})\s*(صدر|مشیر|مکرر|د)?\s*[:،,.)=\-ـ]*\s*(?:نسخه?|نستعلیق|شکسته|تعلیق|ثلث|بخط|ش\s*\d{1,3}\s*دفتر|[اآ]غاز|از\s*[اآ]غاز|$)/u';

    private const SECOND = '/^\*?\s*(\d{1,5})\s*(?:صدر|مشیر)?\s*(?:و|،|تا|' . self::DASH . ')\s*(\d{1,5})\s*(صدر|مشیر)?\s*(?:$|[:؛])/u';

    /** A line «… :» that does not name a work. */
    private const LABEL = '/^(?:و\s|[اآا]غاز|انجام|پایان|مالک|وقف|کاغذ|جلد|عنوان|چنین|در\s|از\s|این\s|آن\s|که\s|مقدمه|خاتمه|فصل|باب|نسخ|نستعلیق|شکسته|بند|قال|بسمله|دارای|سپس|پس\s|بیت|نیز|اینک|یادداشت|تاریخ|مهر|فهرست\s(?:در|دانشگاه|مطالب|کتاب در)|رک|بنگرید|ص\s|ش\s|ج\s)/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        // vol 1, the copy of a numbered account closed with «نمرۀ کتابخانه (۱۸۹۶)» (step 14.959)
        if ($pages && VariedCatalogueExtractor::format($pages) === 'library') {
            return app(VariedCatalogueExtractor::class)->extract($pages, $shelfmark, $page, $hints);
        }
        $mark = $pages ? self::shelfmark($shelfmark) : null;
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $special = in_array($mark['mark'], ['صدر', 'مشیر'], true) ? $mark['mark'] : null;
        $here = [];
        foreach ($copies[$mark['number']] ?? [] as $copy) {
            $title = null;
            foreach ($copy['works'] as $work) {
                // «(۱۳۹۸)» with the title on the line below it
                $head = $lines[$work[0]]['digits'];
                $score = self::score($hints, mb_substr(preg_match('/\)$/u', $head) && mb_strlen($head) < 8 ? $lines[$work[0] + 1]['digits'] : $head, 0, 140));
                if ($title === null || $score > $title[2]) {
                    $title = [...$work, $score];
                }
            }
            $first = $title ? $lines[$title[0]]['page'] : $lines[$copy['from']]['page'];
            if ($copy['mark'] !== $special || $page < $first || $page > $lines[$copy['to'] - 1]['page']) {
                continue;
            }
            $here[] = $copy + ['title' => $title, 'agrees' => $mark['part'] === null || $copy['part'] === null ? 1 : ($copy['part'] === $mark['part'] ? 2 : 0)];
        }
        if (! empty($hints['strict_part']) && $mark['part'] !== null) {
            $here = array_values(array_filter($here, fn ($c) => $c['agrees'] === 2));
        }
        if (! $here) {
            return null;
        }
        // read again, the copy is on the page it was found on
        $near = $hints['shelfmark_page'] ?? $page;
        $rank = fn ($c) => [-$c['agrees'], -($c['title'][2] ?? 0), abs($lines[$c['from']]['page'] - $near)];
        usort($here, fn ($a, $b) => $rank($a) <=> $rank($b));
        $copy = $here[0];
        [$from, $to] = $copy['title'] ?? [$copy['from'], $copy['from']];
        $at = $lines[$copy['from']]['page'];
        $start = $lines[$from]['page'];
        $end = $lines[$copy['to'] - 1]['page'];
        $text = self::join($lines, $from < $to ? range($from, $to - 1) : []);
        $own = self::join($lines, range($copy['from'], $copy['to'] - 1));

        return [
            'entry_text' => $text ?? $own,
            'copy_text' => $text === null ? null : $own,
            // a work of many copies: the copy's own page, when it is far from the title
            'page_start' => $at - $start > 2 ? $at : $start,
            'page_end' => $end > ($at - $start > 2 ? $at : $start) ? $end : null,
            'shelfmark_page' => $at,
            'entry_number' => $copy['title'] && preg_match(self::WORK, $lines[$from]['digits'], $m) ? (int) $m[1] : null,
        ];
    }

    protected static function copies(array $lines): array
    {
        // vol. 5 has the copy's text on the line of its shelfmark, and works without a number
        $inline = count(array_filter($lines, fn ($l) => preg_match('/^\d{1,5}\s*(?:صدر|مشیر)?\s*:/u', $l['digits'])))
            > count(array_filter($lines, fn ($l) => preg_match('/^\d{1,5}$/', $l['digits'])));
        $copies = $works = [];
        $open = $items = $ends = [];
        $last = 0;
        $described = true;
        $fresh = true;
        $close = function (int $i) use (&$open, &$copies) {
            foreach ($open as $copy) {
                $copies[$copy['number']][] = ['to' => max($i, $copy['from'] + 1)] + $copy;
            }
            $open = [];
        };
        foreach ($lines as $i => $line) {
            $text = $line['digits'];
            // «(۱) ودر مقدمۀ آن …» is a note
            $numbered = preg_match(self::WORK, $text, $m) && ((int) $m[1] > 20 || $last < 100);
            $last = $numbered ? (int) $m[1] : $last;
            // a page the scan lacks: the title of the copies after it is not known
            if ($i && $line['page'] - $lines[$i - 1]['page'] > 1) {
                $close($i);
                $works = $items = $ends = [];
            }
            // «۲ - …» after a copy: the next of several writings entered together, «رساله‌های بهبهانی»; the title tells which work is meant
            if ($described && $works && ! $numbered && preg_match('/^\d{1,3}\s*' . self::DASH . '\s*(?=\p{L}|«)/u', $text)) {
                $items[] = $i;
            }
            if ($numbered || ($inline && $described && self::names($text, $lines[$i - 1]['digits'] ?? ''))) {
                $close($i);
                // the first line after a copy opens a new work; the next ones may be the works that have no copy here
                if ($fresh || $numbered) {
                    $works = $ends = [];
                    $fresh = false;
                }
                $works[] = $i;
                $items = [];

                continue;
            }
            // «الفراسة (رسالة فی -) در این رسالۀ عربی …»: a work whose colon the print lacks, after the measures of a copy
            if ($inline && $described && $works && preg_match('/×|^\d{2,5}.*(?:دفتر|سپه)/u', $lines[$i - 1]['digits']) && self::opens($lines, $i)) {
                $close($i);
                $items = [...$items, $i];

                continue;
            }
            $numbers = [];
            if (preg_match(self::COPY, $text, $m) && (! $inline || str_contains($text, ':') || strlen($m[1]) > 2)) {
                $numbers = [[(int) $m[1], $m[2] ?? '']];
            } elseif ($inline && preg_match(self::LOOSE, $text, $m) && (strlen($m[1]) > 2 || ($m[2] ?? '') !== '')) {
                $numbers = [[(int) $m[1], $m[2] ?? '']];
            } elseif (preg_match(self::SECOND, $text, $m) && (strlen($m[1]) > 2 || isset($m[3]))) {
                $numbers = [[(int) $m[1], $m[3] ?? ''], [(int) $m[2], $m[3] ?? '']];
            }
            if ($numbers) {
                $close($i);
                $fresh = true;
                foreach ([...$works, ...$items] as $w) {
                    $ends[$w] ??= $i;
                }
                // an item is a work of the copies after it, down to the next item
                $named = [...$works, ...array_slice($items, -1)];
                $near = implode(' ', array_map(fn ($l) => $l['digits'], array_slice($lines, $i, 3)));
                $part = preg_match('/^\D*?\d+[^\d]*?ش\s*(\d{1,3})\s*(?:از\s*)?(?:این\s*)?(?:دفتر|مجموعه)/u', $near, $m) ? (int) $m[1] : null;
                foreach ($numbers as [$number, $kind]) {
                    $open[] = ['from' => $i, 'number' => $number, 'mark' => in_array($kind, ['صدر', 'مشیر'], true) ? $kind : null, 'part' => $part,
                        'works' => array_map(fn ($w) => [$w, max($w + 1, $ends[$w])], $named)];
                }
                $described = false;
            }
            $described = $described || (bool) preg_match('/×|دفتر|سپه|\d\s*گ(?!\p{L})|جلد/u', $text);
        }
        $close(min(count($lines), isset($i, $open[0]) ? $open[0]['from'] + 12 : count($lines)));

        return $copies;
    }

    /** A line that is followed by the first words of a work, and then by a copy. */
    private static function opens(array $lines, int $i): bool
    {
        if (preg_match(self::LABEL, $lines[$i]['digits']) || ! preg_match('/^\p{L}/u', $lines[$i]['digits'])) {
            return false;
        }
        for ($j = $i + 1, $quoted = false; $j < min(count($lines), $i + 12); $j++) {
            $quoted = $quoted || preg_match('/^[اآ]غاز/u', $lines[$j]['digits']);
            if (preg_match(self::COPY, $lines[$j]['digits'])) {
                return $quoted;
            }
        }

        return false;
    }

    /** «روضة الازهار : در علم بدیع است …»: a work of vol. 5 without a number. */
    private static function names(string $text, string $before): bool
    {
        // «فتح الابواب ، این رسالۀ عرفانی …», right after a copy
        if (preg_match('/×|^\d{2,5}.*(?:دفتر|سپه)/u', $before) && ! preg_match(self::LABEL, $text)
            && preg_match('/^\p{L}[^:،\d]{2,90}\s*،\s*(?:و?از|و?در|این|رسال|شرح|متن|ترجم|کتاب|فارسی|عربی|منظوم|ت[اأ]لیف|به|بنام|که|نظم|دو|چند|پاسخ|پرسش|بند)/u', $text)) {
            return true;
        }

        return preg_match('/^(?![\d\[(])[^:\d«»؟]{3,110}?(?:\([^():]{1,60}\)\s*)?:/u', $text) && ! preg_match(self::LABEL, $text) && ! preg_match('/:\s*$/u', $before);
    }
}
