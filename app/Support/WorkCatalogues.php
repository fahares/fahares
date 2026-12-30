<?php

namespace App\Support;

use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use Illuminate\Support\Collection;

/**
 * The work in the printed catalogues of its copies that introduce the work itself (step 14.378,
 * config('catalogs.describe_works')): one card for each catalogue, on the page of the work's first entry there, where
 * the catalogue usually introduces it, with the other pages its copies are on. Only pages the reader can see: the
 * entries of the copies that open a page image (SourceEntry::viewer()), not rejected.
 */
class WorkCatalogues
{
    /** The other pages a card names; the rest are only counted */
    public const SHOWN = 12;

    /** What SourceEntry::viewer() and the order of the pages read; the texts of a thousand entries stay in the database */
    private const COLUMNS = ['id', 'citable_id', 'source_id', 'source_volume_id', 'volume_number', 'page_start', 'shelfmark_page', 'origin'];

    /**
     * `others` holds the first SHOWN other pages and `more` the number of the rest: the Qur'an has some 1,400 entries
     * in these catalogues (step 14.920).
     *
     * @return Collection<int, array{entry: SourceEntry, others: Collection<int, SourceEntry>, more: int, copies: int}>
     */
    public static function for(Work $work): Collection
    {
        $codes = config('catalogs.describe_works', []);
        if (! $codes) {
            return collect();
        }
        $sources = Source::whereIn('code', $codes)->pluck('id');
        if ($sources->isEmpty()) {
            return collect();
        }

        $entries = SourceEntry::with(['source', 'sourceVolume'])
            ->where('citable_type', Manuscript::class)
            ->whereIn('citable_id', Manuscript::where('work_id', $work->id)->select('id'))
            ->whereIn('source_id', $sources)
            ->where('status', '!=', SourceEntry::STATUS_REJECTED)
            ->whereNotNull('page_start')
            ->get(self::COLUMNS)
            ->filter(fn (SourceEntry $e) => $e->hasViewer());

        $groups = $entries->groupBy('source_id')
            ->map(function (Collection $group) {
                // one card for each page: two copies of the work on one page are one place
                $pages = $group->sortBy(fn (SourceEntry $e) => [$e->sourceVolume?->volume_number ?? $e->volume_number ?? 0, $e->page_start, $e->id])
                    ->unique(fn (SourceEntry $e) => $e->source_volume_id . ':' . $e->page_start)->values();

                return ['entry' => $pages->first(), 'others' => $pages->slice(1, self::SHOWN)->values(), 'more' => max(0, $pages->count() - 1 - self::SHOWN),
                    'copies' => $group->pluck('citable_id')->unique()->count()];
            })
            // within a rank, the catalogue with more copies of the work first: the page shows the first few (step 14.379)
            ->sortBy(fn (array $g) => [$g['entry']->source?->rank ?? Source::KIND_RANKS[Source::KIND_OTHER], -$g['copies'], $g['entry']->source_id])
            ->values();

        // the card's own entry whole, as its page's text is looked up from other columns too
        $whole = SourceEntry::with(['source', 'sourceVolume'])->findMany($groups->map(fn (array $g) => $g['entry']->id))->keyBy('id');

        return $groups->map(fn (array $g) => ['entry' => $whole[$g['entry']->id] ?? $g['entry']] + $g);
    }
}
