<?php

namespace App\Sources;

use App\Models\CatalogVolumePart;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use Illuminate\Support\Facades\DB;

/**
 * Who catalogued a copy that Fankha does not cite (step 14.967). Such a copy (the copies of «معجم المخطوطات العراقية»)
 * stands at its library catalogue by an entry of its own: a citation the union catalogue gives, a match with the
 * printed entry, or the catalogue's own record. The entry takes the cataloger of its volume, or of the volume's part
 * the copy is in, as CatalogVolumePart::assign gives them to Fankha's citations. A copy with a citation of Fankha's is
 * left to that, so nobody's copies are counted anew; so is an entry in a union catalogue, which is second-hand.
 * SourceEntry::firstHandCatalogued reads what is written here.
 */
class FirstHandCatalogers
{
    /** The entries of a volume that take their cataloger here. */
    private static function entries(int $volumeId): \Illuminate\Database\Query\Builder
    {
        return DB::table('source_entries as e')->join('sources as s', 's.id', '=', 'e.source_id')->where('s.kind', Source::KIND_LIBRARY_CATALOGUE)
            ->where('e.source_volume_id', $volumeId)->where('e.citable_type', Manuscript::class)->where('e.role', SourceEntry::ROLE_ENTRY)
            ->whereNull('e.legacy_type')->whereIn('e.origin', SourceEntry::FIRST_HAND_ORIGINS)->where('e.status', '!=', SourceEntry::STATUS_REJECTED)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('source_entries as f')->whereColumn('f.legacy_id', 'e.citable_id')
                ->where('f.legacy_type', 'fankha_citation')->where('f.legacy_index', 0));
    }

    /**
     * Gives the entries of the volumes their part and cataloger, and counts the parts again. Safe to run again, and after
     * a volume lost its people or parts. Returns how many entries changed.
     *
     * @param  iterable<int>  $volumeIds
     */
    public static function assign(iterable $volumeIds): int
    {
        if (! SourceEntry::holdsCatalogue()) {
            return 0;
        }
        $volumeIds = collect($volumeIds)->map(fn ($id) => (int) $id)->unique()->values();
        $parts = CatalogVolumePart::with('catalogers')->whereIn('catalog_volume_id', $volumeIds)->orderBy('sort')->orderBy('id')->get()->groupBy('catalog_volume_id');
        $primary = CatalogVolumePart::primaryCatalogers($volumeIds->all());
        $changed = 0;
        $touched = [];
        foreach ($volumeIds as $volume) {
            $rows = self::entries($volume)->join('manuscripts as m', 'm.id', '=', 'e.citable_id')
                ->get(['e.id', 'e.page_start', 'e.catalog_volume_part_id as part', 'e.cataloger_id as cataloger', 'm.library_id']);
            $to = [];
            foreach ($rows as $r) {
                $part = null;
                $cataloger = $primary[$volume] ?? null;
                if (isset($parts[$volume])) {
                    [$part] = CatalogVolumePart::choose($parts[$volume], $r->library_id ? (int) $r->library_id : null, $r->page_start ? (int) $r->page_start : null);
                    // the people of a volume with parts are its editors, not the catalogers of its copies
                    $cataloger = $part?->catalogers->firstWhere('pivot.role', 'cataloger')?->id ?? $part?->catalogers->first()?->id;
                }
                if ((int) $part?->id !== (int) $r->part || (int) $cataloger !== (int) $r->cataloger) {
                    $to[(int) $part?->id . '|' . (int) $cataloger][] = $r->id;
                    array_push($touched, $part?->id, $r->part);
                }
            }
            foreach ($to as $key => $ids) {
                [$part, $cataloger] = array_map(fn ($id) => (int) $id ?: null, explode('|', $key));
                foreach (array_chunk($ids, 1000) as $chunk) {
                    DB::table('source_entries')->whereIn('id', $chunk)->update(['catalog_volume_part_id' => $part, 'cataloger_id' => $cataloger]);
                }
                $changed += count($ids);
            }
        }
        CatalogVolumePart::recount(array_filter($touched));

        return $changed;
    }

    /**
     * The catalogers of the volumes and of their parts, whose counts change with them.
     *
     * @return list<int>
     */
    public static function people(iterable $volumeIds): array
    {
        $ids = collect($volumeIds)->all();

        return DB::table('catalog_volume_cataloger')->whereIn('catalog_volume_id', $ids)->pluck('cataloger_id')
            ->merge(DB::table('catalog_volume_part_cataloger')->whereIn('catalog_volume_part_id',
                DB::table('catalog_volume_parts')->whereIn('catalog_volume_id', $ids)->select('id'))->pluck('cataloger_id'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
