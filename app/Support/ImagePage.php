<?php

namespace App\Support;

use App\Models\Source;
use App\Models\SourceVolume;

/**
 * A printed page the site has as an image only (step 14.849), at the address the page's text would have:
 * /sources/{code}/{volume}/page/{page}. It has the image in place of the text, so a reader can bookmark, note, queue and
 * cite it; when the source's text comes, the address shows the text and what readers kept stays.
 */
class ImagePage
{
    private function __construct(
        public readonly Source $source,
        public readonly SourceVolume $volume,
        public readonly int $page,
        public readonly ?string $previous,
        public readonly ?string $next,
        public readonly ?string $previousLabel,
        public readonly ?string $nextLabel,
    ) {
    }

    /** The page, or null when none of the rows of the volume (its parts, in their order) has its image. */
    public static function find(Source $source, iterable $volumes, int $page): ?self
    {
        $volume = collect($volumes)->sortBy(fn (SourceVolume $v) => [$v->partOrder(), $v->id])
            ->each->setRelation('source', $source)->first(fn (SourceVolume $v) => PageImages::has($v, $page));
        if (! $volume) {
            return null;
        }
        $label = fn (?int $p) => $p === null ? null : Num::digits(__(self::unitOf($source)) . ' ' . $p);
        $url = fn (?int $p) => $p === null ? null : $volume->pageUrl($p);
        $before = PageImages::step($volume, $page, -1);
        $after = PageImages::step($volume, $page, 1);

        return new self($source, $volume, $page, $url($before), $url($after), $label($before), $label($after));
    }

    private static function unitOf(Source $source): string
    {
        return $source->unit === 'ستون' ? 'ستون' : 'ص';
    }

    /** «ج ۵، ص ۳۳۶۶». */
    public function placeLabel(): string
    {
        return Num::digits(__('ج') . " {$this->volume->volume_number}، " . __(self::unitOf($this->source)) . " {$this->page}");
    }

    public function viewer(): array
    {
        return ['catalog' => $this->volume->facsimile_code, 'catalogName' => $this->source->shown_name,
            'volume' => (int) $this->volume->volume_number, 'page' => $this->page];
    }

    public function imageUrl(): string
    {
        return asset('storage/catalogs/' . $this->volume->facsimile_code . '/v' . str_pad($this->volume->volume_number, 2, '0', STR_PAD_LEFT)
            . '/p' . str_pad($this->page, 4, '0', STR_PAD_LEFT) . '.webp');
    }
}
