<?php

namespace App\Support;

/** One former place of a copy (metadata.former_locations), as the copy's page and its correction history read it. */
class FormerLocation
{
    /**
     * The place of a copy that goes into another record (step 14.713): its library, shelfmark, leaves and the
     * citation of its catalogue, so older catalogues and studies that cite it still find it on the kept record.
     */
    public static function of(\App\Models\Manuscript $copy, ?string $note = null): array
    {
        return array_filter([
            'library_id' => $copy->library_id,
            'library' => $copy->libraryRecord?->name ?? $copy->library,
            'city' => $copy->city,
            'shelfmark' => $copy->shelfmark,
            'range_from' => $copy->range_from,
            'range_to' => $copy->range_to,
            'folios' => $copy->folios,
            'catalog' => trim((string) $copy->catalog_citation, '[] ') ?: null,
            'note' => $note,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Adds a former place to the copy's metadata (unsaved). */
    public static function add(\App\Models\Manuscript $copy, array $former): void
    {
        $meta = $copy->metadata ?? [];
        $meta['former_locations'] = array_values(array_merge((array) ($meta['former_locations'] ?? []), [$former]));
        $copy->metadata = $meta;
    }

    /** Takes that place away again (unsaved), as the undo of a merge does. */
    public static function remove(\App\Models\Manuscript $copy, array $former): void
    {
        $meta = $copy->metadata ?? [];
        $meta['former_locations'] = array_values(array_filter((array) ($meta['former_locations'] ?? []), fn ($l) => $l != $former));
        if (! $meta['former_locations']) {
            unset($meta['former_locations']);
        }
        $copy->metadata = $meta ?: null;
    }

    /**
     * Where the copy sat in the former volume (step 14.80): «برگ ۲۱۳پ تا ۲۴۶پ (۳۴ برگ)», or the leaf count alone.
     * A copy that two catalogues described was often one treatise of a collection the present library split up.
     */
    public static function extent(array $former): ?string
    {
        $from = trim((string) ($former['range_from'] ?? ''));
        $to = trim((string) ($former['range_to'] ?? ''));
        $folios = (int) ($former['folios'] ?? 0);
        $count = $folios > 0 ? trans_choice(':count برگ', $folios, ['count' => Num::num($folios)]) : null;
        if ($from !== '' && $to !== '') {
            return __('برگ :from تا :to', ['from' => Num::digits(CopyTerms::folio($from)), 'to' => Num::digits(CopyTerms::folio($to))]) . ($count ? ' (' . $count . ')' : '');
        }

        return $count;
    }
}
