<?php

namespace App\Support;

use App\Models\Source;
use App\Models\SourceFrontPage;
use App\Models\SourceVolume;

/**
 * One page of a volume's front matter as its page shows it (step 14.759): /sources/{code}/{volume}/front/{position}.
 * The pages are read in the book's order: the volume before's last page, this volume's front pages, its printed
 * page 1. A neighbour is an array like PrintedPage's, with `front` (the place among the front pages) and `label` in
 * place of `page` when it is a front page.
 */
class FrontPage
{
    private function __construct(
        public readonly Source $source,
        public readonly SourceVolume $volume,
        public readonly SourceFrontPage $page,
        public readonly int $count,
        public readonly ?array $previous,
        public readonly ?array $next,
    ) {
    }

    /** The page, or null when the volume has no front page there. */
    public static function find(Source $source, SourceVolume $volume, int $position): ?self
    {
        if (! SourceFrontPage::ready()) {
            return null;
        }
        $pages = SourceFrontPage::where('source_volume_id', $volume->id)->orderBy('position')->get(['id', 'source_volume_id', 'position', 'kind', 'printed_page']);
        $at = $pages->search(fn ($p) => $p->position === $position);
        if ($at === false) {
            return null;
        }
        $page = SourceFrontPage::find($pages[$at]->id);

        $previous = $at > 0 ? self::neighbour($volume, $pages[$at - 1]) : null;
        if ($at === 0) {
            $before = SourceVolume::where('source_id', $source->id)->where('volume_number', $volume->volume_number - 1)->first();
            $last = $before ? PrintedPage::edge($before, 1) : null;
            $previous = $last !== null ? ['volume' => $before->volume_number, 'page' => $last] : null;
        }
        $next = $at < $pages->count() - 1 ? self::neighbour($volume, $pages[$at + 1]) : null;
        if ($at === $pages->count() - 1) {
            $first = PrintedPage::edge($volume, -1);
            $next = $first !== null ? ['volume' => $volume->volume_number, 'page' => $first] : null;
        }

        return new self($source, $volume, $page, $pages->count(), $previous, $next);
    }

    /** The volume's first or last front page as a neighbour of a printed page, or null when it has none. */
    public static function edge(SourceVolume $volume, bool $last): ?array
    {
        if (! SourceFrontPage::ready()) {
            return null;
        }
        $page = SourceFrontPage::where('source_volume_id', $volume->id)->orderBy('position', $last ? 'desc' : 'asc')
            ->first(['id', 'source_volume_id', 'position', 'kind', 'printed_page']);

        return $page ? self::neighbour($volume, $page) : null;
    }

    /** The address of the volume's front matter, its first page, or null when it has none (a volume's «پیش‌صفحه‌ها»). */
    public static function firstUrl(Source $source, SourceVolume $volume): ?string
    {
        $first = self::edge($volume, last: false);

        return $first ? route('source-front-pages.show', [$source->code, $volume->volume_number, $first['front']]) : null;
    }

    private static function neighbour(SourceVolume $volume, SourceFrontPage $page): array
    {
        return ['volume' => $volume->volume_number, 'front' => $page->position, 'label' => $page->label()];
    }

    /** «ج ۱، مقدمه، ص ۳». */
    public function placeLabel(): string
    {
        return Num::digits(__('ج') . ' ' . $this->volume->volume_number) . '، ' . $this->page->label();
    }

    /** The page's image, catalogs/{code}/vNN/front/fNN.webp, or null where the site has the page's text alone. */
    public function imageUrl(): ?string
    {
        $code = $this->source->hasPageImages() ? $this->volume->facsimile_code : null;
        $path = 'catalogs/' . $code . '/v' . str_pad($this->volume->volume_number, 2, '0', STR_PAD_LEFT)
            . '/front/f' . str_pad($this->page->position, 2, '0', STR_PAD_LEFT) . '.webp';

        return $code && is_file(storage_path('app/public/' . $path)) ? asset('storage/' . $path) : null;
    }
}
