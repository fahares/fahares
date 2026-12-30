<?php

namespace App\Http\Controllers;

use App\Models\EntityRedirect;
use App\Models\Work;
use App\Support\RecordSources;
use Illuminate\Http\Request;

class WorkController extends Controller
{
    public function show(Request $request, $id)
    {
        $numericId = (int) $id;

        $work = Work::with([
            'author',
            'authorEntries.person',
            'subjects',
            'languages',
            'referrals',
            'scholarlyAnnotations',
            ...RecordSources::RELATIONS,
        ])
        ->withCount('manuscripts')
        ->find($numericId);

        if (! $work) {
            $targetId = EntityRedirect::resolveTargetId('works', $numericId);
            $target = $targetId ? Work::find($targetId) : null;
            if ($target) {
                return redirect()->route('works.show', array_merge(['id' => $target->getRouteKey()], $request->query()), 301);
            }
            // A record removed as redundant (or a merged one that pointed at it)
            if ($gone = \App\Suggestions\RecordRemover::goneResponse(Work::class, $targetId ?: $numericId)) {
                return $gone;
            }
            abort(404);
        }

        $canonicalKey = (string) $work->getRouteKey();
        if ($id !== $canonicalKey && urldecode($id) !== $canonicalKey) {
            return redirect()->route('works.show', array_merge(['id' => $canonicalKey], $request->query()), 301);
        }

        // The copies stand oldest first unless the reader picks another order (step 14.702)
        $sort = $request->input('sort', 'date');
        $direction = strtolower($request->input('direction', 'asc')) === 'desc' ? 'desc' : 'asc';

        // Photographs and repeated descriptions of a copy stand under it, not in the list (step 14.16)
        $copyLinks = new \App\Support\CopyLinks($work);
        $query = $work->manuscripts()->with(['fankhaEntry.source:id,code', 'citedEntry', 'libraryRecord', 'scripts', 'scribe'])->whereNotIn('manuscripts.id', $copyLinks->linkedIds());

        // Filters of the list, from the address (backlog item 79, step 14.99)
        $copyFilters = \App\Support\WorkCopyFilters::fromRequest($request, $work->id, $copyLinks->linkedIds());
        $copyFilters->apply($query);
        $copyTotal = $copyFilters->total();
        $showCopyFilters = $copyTotal > \App\Support\WorkCopyFilters::MIN_COPIES || ! $copyFilters->isEmpty();
        $copyFilterOptions = $showCopyFilters ? $copyFilters->options() : [];

        switch ($sort) {
            case 'library':
                $query->orderByRaw("ISNULL(library) ASC, library {$direction}")
                      ->orderByRaw("ISNULL(city) ASC, city {$direction}")
                      ->orderBy('shelfmark_key');
                break;
            case 'shelfmark':
                $query->orderByRaw("ISNULL(shelfmark) ASC, shelfmark_key {$direction}")
                      ->orderByFankhaColumn('entry_number');
                break;
            case 'scribe':
                $query->orderByRaw("ISNULL(scribe_name) ASC, scribe_name = '' ASC, scribe_name {$direction}")
                      ->orderByFankhaColumn('entry_number');
                break;
            case 'date':
            default:
                $sort = 'date';
                // a copy dated by a century or a range stands by its first year, among the dated ones
                $query->orderByRaw("ISNULL(COALESCE(copy_date_hijri_year, copy_date_from)) ASC, COALESCE(copy_date_hijri_year, copy_date_from) {$direction}")
                      ->orderByFankhaColumn('volume_number')
                      ->orderByFankhaColumn('page_start')
                      ->orderByFankhaColumn('entry_number');
                break;
            case 'script':
                $query->orderByRaw("ISNULL(script_names) ASC, script_names {$direction}")
                      ->orderByFankhaColumn('entry_number');
                break;
            case 'folios':
                $query->orderByRaw("ISNULL(folios) ASC, folios {$direction}")
                      ->orderByFankhaColumn('entry_number');
                break;
            case 'sequence':
                // Catalog print order: addenda printed in later volumes follow the main entry's copies
                $query->orderByFankhaColumn('volume_number', $direction)
                      ->orderByFankhaColumn('page_start', $direction)
                      ->orderByFankhaColumn('entry_number', $direction);
                break;
        }
        // copies of no Fankha place (made in the panel) last, in the order they were made (step 14.405)
        $query->orderBy('manuscripts.id');

        $manuscripts = $query->paginate(30)
            ->withQueryString()
            ->fragment('manuscripts');

        $earliest = $work->earliestDatedManuscript();
        $linkedCopies = $copyLinks->under($manuscripts->pluck('id')->all());
        $copyCounts = $copyLinks->counts();

        return view('works.show', compact('work', 'manuscripts', 'sort', 'direction', 'earliest', 'copyLinks', 'linkedCopies', 'copyCounts',
            'copyFilters', 'copyTotal', 'showCopyFilters', 'copyFilterOptions'));
    }
}
