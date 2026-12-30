<?php

namespace App\Http\Controllers;

use App\Models\EntityRedirect;
use App\Models\Person;
use Illuminate\Http\Request;

class PersonController extends Controller
{
    public function show(Request $request, $id)
    {
        $numericId = (int) $id;

        $person = Person::withCount(['works', 'scribedManuscripts'])->find($numericId);

        if (! $person) {
            $targetId = EntityRedirect::resolveTargetId('people', $numericId);
            if ($targetId) {
                $target = Person::find($targetId);
                if ($target) {
                    return redirect()->route('people.show', array_merge(['id' => $target->getRouteKey()], $request->query()), 301);
                }
            }
            // A record removed as redundant (or a merged one that pointed at it)
            if ($gone = \App\Suggestions\RecordRemover::goneResponse(Person::class, $targetId ?: $numericId)) {
                return $gone;
            }
            abort(404);
        }

        $canonicalKey = (string) $person->getRouteKey();
        if ($id !== $canonicalKey && urldecode($id) !== $canonicalKey) {
            return redirect()->route('people.show', array_merge(['id' => $canonicalKey], $request->query()), 301);
        }

        $authoredWorks = $person->works()
            ->with(['subjects', 'languages'])
            ->withCount('manuscripts')
            ->orderByDesc('manuscripts_count')
            // Ties keep the catalogue's order of the rows, so the pages do not change with the query plan
            ->orderBy('work_people.id')
            ->paginate(20, ['*'], 'works_page');

        $scribedManuscripts = $person->scribedManuscripts()
            ->with(['work.author', 'libraryRecord', 'scripts'])
            ->paginate(20, ['*'], 'manuscripts_page');

        // the copies whose scribe this person is by a saying not in effect (step 14.924); none until the scribe is live
        $otherSaid = ($ids = \App\Statements\OtherSayings::copiesOf($person)) === [] ? collect()
            : \App\Models\Manuscript::query()->whereIn('id', array_slice($ids, 0, 100))->with(['work.author', 'libraryRecord'])->orderBy('id')->get();

        return view('people.show', compact('person', 'authoredWorks', 'scribedManuscripts', 'otherSaid'));
    }
}
