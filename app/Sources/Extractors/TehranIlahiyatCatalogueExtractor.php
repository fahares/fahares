<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * The catalogue of the Theology Faculty of Tehran University. A single copy is a starred line below its work,
 * «* ش ۴۱۴ د ، نسخ …», as in the «نشریه», whose reader finds it. A collected volume has a place of its own: its
 * description, «مجموعه : ۶۰د، نسخ …», and then its treatises, «۱- …»; in the list of works it is only «* ش ۲ مج ۶۰ د».
 *
 * «ب», «ج» and «د» beside a number are three collections, and a number without a letter is the faculty's fourth.
 */
class TehranIlahiyatCatalogueExtractor extends LinedCatalogueExtractor
{
    /** The lists of authors and of numbers, «۵۲۹- التحفة القوامیة.», follow the last work. */
    private const LAST_PAGE = 810;

    private const HEAD = '/^\W{0,3}مجموع[هۀ]\s*[:.،]?\s*(?:ش\s*)?(\d{1,4})\s*([بجدپو])?(?:\s*\[؟\])?(?!\p{L})/u';

    /** «مجموعه :» with its number on the next line, «* ش۲۰۹ ، نسخ …». */
    private const OPEN = '/^\W{0,3}مجموع[هۀ]\s*[:.،]?$/u';

    private const STAR = '/^\W{0,3}ش\s*(\d{1,4})\s*([بجد])?(?!\p{L})/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if ($page > self::LAST_PAGE || ! preg_match('/(\d+)(?:\s*\/\s*(\d+))?\s*([بجد])?(?!\p{L})/u', Format::digits($shelfmark), $m)) {
            return null;
        }
        $letter = $m[3] ?? null;
        $part = ($m[2] ?? '') !== '' ? (int) $m[2] : null;
        if ($part !== null && ($found = self::collected($pages, (int) $m[1], $part, $letter, $page, $hints))) {
            return $found;
        }
        // «* ش ۷۱/۱ ج» is a starred line too: a volume of a work of several
        $found = (new NashriyyeCatalogueExtractor)->extract($pages, $shelfmark, $page, $hints);
        // the same number in another of the collections
        $own = Format::digits($found['copy_text'] ?? '') . "\n" . Format::digits($found['entry_text'] ?? '');
        if (! $found || $part !== null && ! preg_match('/(?<!\d)' . $m[1] . '(?!\d)/', $own) || preg_match('/ش\s*' . $m[1] . '\s*([بجد])(?!\p{L})/u', $own, $n) && $n[1] !== $letter) {
            return null;
        }

        // «مجموعه :» and «* ش ۱۹۴ ، …» below it: a volume of the collection without a letter
        if ($letter !== null && preg_match('/^\W*مجموعه\W*\n\W*ش\s*\d+\s*(?![بجد\d])/u', $own)) {
            return null;
        }

        return $found;
    }

    /** A treatise of a collected volume, with the description of the volume as the copy's text. */
    private static function collected(array $pages, int $number, int $part, ?string $letter, int $page, array $hints): ?array
    {
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        foreach ($copies[$number] ?? [] as $copy) {
            if ($copy['letter'] !== $letter || ! ($own = self::treatise($lines, $copy['body'], $copy['to'], $part, $hints))) {
                continue;
            }
            [$from, $to] = $own;
            $start = $lines[$from]['page'];
            $end = $lines[$to - 1]['page'];
            if ($page < $lines[$copy['from']]['page'] || $page > $end) {
                continue;
            }

            return [
                'entry_text' => self::join($lines, range($from, $to - 1)),
                'copy_text' => self::join($lines, range($copy['from'], $copy['body'] - 1)),
                'page_start' => $start,
                'page_end' => $end > $start ? $end : null,
                'shelfmark_page' => $lines[$copy['from']]['page'],
                'entry_number' => null,
            ];
        }

        return null;
    }

    protected static function copies(array $lines): array
    {
        $heads = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::HEAD, $line['digits'], $m)) {
                $heads[] = [$i, $i, (int) $m[1], $m[2] ?? null];
            } elseif (preg_match(self::OPEN, $line['digits']) && preg_match(self::STAR, $lines[$i + 1]['digits'] ?? '', $m)) {
                $heads[] = [$i, $i + 1, (int) $m[1], $m[2] ?? null];
            }
        }
        $copies = [];
        foreach ($heads as $k => [$i, $at, $number, $letter]) {
            $letter = ['پ' => 'ب', 'و' => 'د'][$letter] ?? $letter;
            $end = $heads[$k + 1][0] ?? count($lines);
            for ($to = $at + 1; $to < $end && ! preg_match('/^[*☆٭]\s*ش\s*\d/u', $lines[$to]['digits']) && $lines[$to]['page'] - $lines[$to - 1]['page'] < 2; $to++);
            for ($body = $at + 1; $body < $to && ! preg_match('/^\(?\s*1\s*(?:' . self::DASH . '|[.)])/u', $lines[$body]['digits']); $body++);
            $copies[$number][] = ['letter' => $letter, 'from' => $i, 'body' => $body < $to ? $body : $at + 1, 'to' => $to];
        }

        return $copies;
    }
}
