<?php

namespace App\Http\Controllers;

use App\Models\EntityRedirect;
use App\Models\Manuscript;
use App\Support\RecordSources;
use Illuminate\Http\Request;

class ManuscriptController extends Controller
{
    public function show(Request $request, $id)
    {
        $numericId = (int) $id;

        $manuscript = Manuscript::with([
            'fankhaEntry.source:id,code',
            'citedEntry.cataloger',
            'citedEntry.catalogVolume.catalogers',
            'work.author',
            'scribe',
            'scribeEntries.person',
            'work.subjects',
            'work.languages',
            'libraryRecord',
            ...(\App\Models\CatalogVolumePart::ready() ? ['citedEntry.catalogVolumePart.catalogers'] : []),
            'scripts',
            'notes',
            ...RecordSources::RELATIONS,
            'fieldSuggestions' => fn($q) => $q->where('status', 'approved'),
        ])->find($numericId);

        if (! $manuscript) {
            $targetId = EntityRedirect::resolveTargetId('manuscripts', $numericId);
            $target = $targetId ? Manuscript::find($targetId) : null;
            if ($target) {
                return redirect()->route('manuscripts.show', array_merge(['id' => $target->getRouteKey()], $request->query()), 301);
            }
            // A record removed as redundant (or a merged one that pointed at it)
            if ($gone = \App\Suggestions\RecordRemover::goneResponse(Manuscript::class, $targetId ?: $numericId)) {
                return $gone;
            }
            abort(404);
        }

        $canonicalKey = (string) $manuscript->getRouteKey();
        if ($id !== $canonicalKey && urldecode($id) !== $canonicalKey) {
            return redirect()->route('manuscripts.show', array_merge(['id' => $canonicalKey], $request->query()), 301);
        }

        // who catalogued a copy Fankha does not cite is on its own entry in the library catalogue (step 14.967)
        if (! $manuscript->citedEntry && \App\Models\CatalogVolumePart::ready()) {
            $manuscript->load(['firstHandEntry.cataloger', 'firstHandEntry.catalogVolume.catalogers', 'firstHandEntry.catalogVolumePart.catalogers']);
        }

        return view('manuscripts.show', compact('manuscript'));
    }
}
