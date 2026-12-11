<?php

namespace App\Support;

use App\Models\Source;

/**
 * The text of a note carried from an online catalogue (vHMML, Fihrist; `typed_by=catalogue`) as HTML, with its
 * links (step 14.661, backlog item 190, bullet 4):
 *  - a web address is a link that opens elsewhere;
 *  - a reference to a printed page of a source the site holds, «الذریعه 13/339» or «فهرستواره دست‌نوشته‌های ایران -
 *    دنا 8/1093» as the Mumtaz al-Ulama records write it, links that page of the source.
 *
 * Everything else is escaped. Digits are the page's in a note of a right-to-left language, as before; a web address
 * keeps its own.
 */
class CatalogueNoteText
{
    /** a reference to a printed page: the whole note, the source's code by the name the catalogue gives it */
    private const PRINTED = [
        'dharia' => '/^(الذریعه|الذريعة|الذریعة) ([0-9]+)\/([0-9]+)$/u',
        'dena' => '/^(فهرستواره دست‌نوشته‌های ایران - دنا) ([0-9]+)\/([0-9]+)$/u',
    ];

    /** @var array<string, array<int, array{0:int,1:int}>>|null the volumes' first and last pages, by source code */
    private static ?array $volumes = null;

    public static function html(string $text, bool $ltr): string
    {
        $plain = fn (string $s) => e($ltr ? $s : Num::digits($s));

        foreach (self::PRINTED as $code => $pattern) {
            if (preg_match($pattern, $text, $m) && self::holds($code, (int) $m[2], (int) $m[3])) {
                return '<a href="' . e(route('source-pages.show', [$code, (int) $m[2], (int) $m[3]])) . '" class="text-cinnabar hover:underline">'
                    . $plain($text) . '</a>';
            }
        }

        $out = '';
        $parts = preg_split('~(https?://[^\s<>"]+[^\s<>".,;:)\]])~u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $i => $part) {
            $out .= $i % 2
                ? '<a href="' . e($part) . '" target="_blank" rel="noopener nofollow" class="text-cinnabar hover:underline break-all" dir="ltr">' . e($part) . '</a>'
                : $plain($part);
        }

        return $out;
    }

    /** whether the site holds that printed page of the source */
    private static function holds(string $code, int $volume, int $page): bool
    {
        // a volume whose pages' text the site holds; one without (دنا ۵) is not linked
        self::$volumes ??= Source::whereIn('code', array_keys(self::PRINTED))
            ->with(['volumes' => fn ($q) => $q->whereExists(
                fn ($e) => $e->from('source_pages')->whereColumn('source_pages.source_volume_id', 'source_volumes.id')
            )])->get()
            ->mapWithKeys(fn ($s) => [$s->code => $s->volumes->mapWithKeys(
                fn ($v) => [(int) $v->volume_number => [(int) ($v->page_first ?? 1), (int) $v->page_last]]
            )->all()])->all();
        [$first, $last] = self::$volumes[$code][$volume] ?? [1, 0];

        return $page >= $first && $page <= $last;
    }

    /** for the tests: forget the volumes read */
    public static function forget(): void
    {
        self::$volumes = null;
    }
}
