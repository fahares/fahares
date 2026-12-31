<?php

namespace App\Sources\Extractors;

/**
 * The catalogue of the Marashi library from its volume 28 on: every copy is an entry of its own, closed by its
 * shelfmark on a line alone, «شمارۀ ۱۱۰۷۰/۴ مجموعه» or شمارۀ: «۱۴۳۷۳/۲». A treatise of a collected volume is described
 * whole, with its own leaves. In volume 37 the shelfmark may end the line of references above it. The entry text runs from the numbered title to «گزارش نسخه», the copy text from there.
 * Volumes 1 to 27 are read by MarashiHeadedCatalogueExtractor.
 */
class MarashiCatalogueExtractor extends LinedCatalogueExtractor
{
    private const MARK = '/(?:^|[.*]\s*)(?:[«"]?\s*شمار[هۀة]\s*(?:نسخه)?\s*:?\s*[«"]?|^«(?:\s*نسخ[هۀة])?)\s*(\d{4,6})(?:\s*\/\s*(\d{1,3}))?\s*(?:مجموعه)?\s*[»"]*\s*(?:مجموعه)?\s*[».]*$/u';

    /** «۱۳۰ رساله تهلیلیّه», «۱۹۳. الکلمات الرائقة». */
    private const TITLE = '/^[(«]?\s*(\d{1,4})\s*[).»]?\s*' . self::DASH . '?\s*[«(]?\s*\p{L}/u';

    /** What follows a title. */
    private const AUTHOR = '/^(?:از|مو?[ؤو]لف|گرد|مترجم|شارح|نویسنده|سراینده|[اآ]غاز|انجام|بنگرید)(?!\p{L})/u';

    private const COPY = '/^(?:گزارش\s*نسخه|نسخه\s*شناسی|\W{0,3}نوع\s*خط)/u';

    /** @var array{0: array, 1: bool}|null the pages last read, and whether they are of volumes 1 to 27 */
    private static ?array $headed = null;

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if ((self::$headed[0] ?? null) !== $pages) {
            self::$headed = [$pages, MarashiHeadedCatalogueExtractor::reads($pages)];
        }
        if (self::$headed[1]) {
            return app(MarashiHeadedCatalogueExtractor::class)->extract($pages, $shelfmark, $page, $hints);
        }
        $mark = self::shelfmark($shelfmark);
        if (! $mark) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        $found = array_filter($copies[$mark['number']] ?? [], fn ($c) => $page >= $c['first'] && $page <= $c['last']);
        $exact = array_filter($found, fn ($c) => $c['part'] === $mark['part']);
        if (! $exact) {
            // the print counts no treatises, or Fankha names none: the title tells
            $words = self::score($hints, (string) value($hints['title'] ?? null));
            $exact = array_filter($found, fn ($c) => ($c['part'] === null || $mark['part'] === null)
                && ($hints['strict_part'] ?? false ? false : $words && self::score($hints, $lines[$c['from']]['digits']) * 2 >= $words));
        }
        if (! $exact) {
            return null;
        }
        $score = fn ($c) => [isset($hints['shelfmark_page']) && $hints['shelfmark_page'] === $c['last'], self::score($hints, $lines[$c['from']]['digits'])];
        usort($exact, fn ($a, $b) => $score($b) <=> $score($a) ?: $a['from'] <=> $b['from']);
        $copy = $exact[0];
        $ids = array_values(array_filter(range($copy['from'], $copy['to']), fn ($i) => preg_match('/[\p{L}\d]/u', $lines[$i]['digits'])));
        $split = count($ids);
        foreach ($ids as $k => $i) {
            if ($k > 0 && preg_match(self::COPY, $lines[$i]['digits'])) {
                $split = $k;
                break;
            }
        }

        return [
            'entry_text' => self::join($lines, array_slice($ids, 0, $split)),
            'copy_text' => self::join($lines, array_slice($ids, $split)),
            'page_start' => $copy['first'],
            'page_end' => $copy['last'] > $copy['first'] ? $copy['last'] : null,
            'shelfmark_page' => $copy['last'],
            'entry_number' => $copy['entry'],
        ];
    }

    protected static function copies(array $lines): array
    {
        $copies = [];
        $from = $entry = $number = 0;
        foreach ($lines as $i => $line) {
            if (! preg_match(self::MARK, $line['digits'], $m)) {
                continue;
            }
            // «۱۱۱۲۰۱» between ۱۱۲۰۰ and ۱۱۲۰۲ has a digit too many
            if (strlen($m[1]) === 6 && $number) {
                foreach (range(0, 5) as $k) {
                    $short = (int) substr_replace($m[1], '', $k, 1);
                    if ($short >= $number && $short <= $number + 2) {
                        $m[1] = $short;
                        break;
                    }
                }
            }
            $number = (int) $m[1];
            // The last title since the mark above: an entry whose own mark is lost may stand before it. The entries are
            // counted through the volume, which tells a title from a numbered line of the text.
            $start = $from;
            $found = null;
            foreach ([true, false] as $counted) {
                for ($k = $from; $k < $i; $k++) {
                    if (preg_match(self::TITLE, $lines[$k]['digits'], $n) && (! $counted || $n[1] > ($found ?? $entry) && $n[1] <= ($found ?? $entry) + 4)
                        && array_filter(array_slice($lines, $k + 1, 3), fn ($l) => preg_match(self::AUTHOR, self::plain($l['digits'])))) {
                        $start = $k;
                        $found = (int) $n[1];
                    }
                }
                if ($found !== null) {
                    break;
                }
            }
            $entry = $found ?? $entry + 1;
            if ($i > $start) {
                $copies[(int) $m[1]][] = [
                    'part' => isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null,
                    'from' => $start, 'to' => $i, 'first' => $lines[$start]['page'], 'last' => $line['page'],
                    'entry' => self::entry($lines[$start]['digits']),
                ];
            }
            $from = $i + 1;
        }

        return $copies;
    }

    private static function entry(string $line): ?int
    {
        return preg_match('/^\D{0,2}(\d{1,4})/u', $line, $m) ? (int) $m[1] : null;
    }

    private static function plain(string $text): string
    {
        return preg_replace('/\p{M}+/u', '', $text);
    }
}
