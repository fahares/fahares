<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * The catalogues printed after the Marashi one (step 14.959): the number of the copy in brackets, «(۱۵۹)» or «﴿۱۶۶﴾», heads the
 * account, and the description comes last, with a sign of its own in some, «* نسخ ، …» and «▣ (۸۲۸۶) نستعلیق …». A book on
 * several libraries begins its numbers anew in each, so a number may head more than one copy; the page and the title tell.
 */
class BracketHeadedCatalogueExtractor extends MarashiHeadedCatalogueExtractor
{
    protected const HEAD = '/^[(«﴾﴿\[]\s*(\d[\d ]{0,6})(?:\s*[-ـ]\s*\d+)?\s*[)»﴾﴿\]]$/u';

    private const SIGNED = '/^[*▣■□◊○•]\s*[\p{L}(]/u';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        // «104عکسی و 265عکسی و 266عکسی»: one work under its numbers in each volume, and an older shelfmark, «3978 و 856عکسی»
        if (preg_match_all('/(\d+(?:\s*\/\s*\d+)?)\s*عکسی/u', Format::digits($shelfmark), $m) && (count($m[1]) > 1 || preg_match('/\sو\s/u', $shelfmark))) {
            $found = array_values(array_filter(array_map(fn ($number) => parent::extract($pages, $number, $page, $hints), $m[1])));

            return $found[0] ?? null;
        }

        return parent::extract($pages, $shelfmark, $page, $hints);
    }

    protected static function heads(array $lines): array
    {
        // the sections of the indexes are numbered «(۱)», «(۲)» too
        $end = self::lists($lines);
        $all = array_values(array_filter(self::bracketed($lines), fn ($a) => $a[0] < $end));

        return [self::runs($all), []];
    }

    /** Every run of numbers that grows: the longest one, then those before it and after it. */
    private static function runs(array $all): array
    {
        $run = self::growing($all, 40);
        if (count($run) < 4) {
            return count($all) < 4 && $all === $run ? $run : [];
        }
        $run = self::repaired($run, $all);
        [$first, $last] = [$run[0][0], end($run)[0]];

        return [
            ...self::runs(array_values(array_filter($all, fn ($a) => $a[0] < $first))),
            ...$run,
            ...self::runs(array_values(array_filter($all, fn ($a) => $a[0] > $last))),
        ];
    }

    protected static function split(array $lines, int $from, int $to): int
    {
        for ($split = $to - 1; $split >= $from && ! preg_match(self::SIGNED, $lines[$split]['digits']); $split--);

        return $split >= $from ? $split : parent::split($lines, $from, $to);
    }
}
