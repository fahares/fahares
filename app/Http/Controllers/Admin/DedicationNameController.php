<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\QueueDedicationNamesCommand;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Person;
use App\Models\PersonReview;
use App\Models\WorkPerson;
use App\Suggestions\RecordCreator;
use App\Support\Fa;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The panel's «تقدیم‌شده بی‌شخص» (step 14.492, backlog item 35): a name the «اهدا / به درخواست» field gives as a
 * work's dedicatee or commissioner with no person of the site, one item for each name (PersonReview type
 * dedication_name), with its works and any person it may be. The reviewer ties the rows picked to a person of the
 * site, or to a new one made from the name, or keeps the name as it is. Every tie is in the audit log (an «update» of
 * the work_people row, or a «verify» of the work when the work already had that person in that role and the name row
 * went), undoable there. Filled by reviews:queue-dedications.
 */
class DedicationNameController extends Controller
{
    public function index(Request $request)
    {
        $view = in_array($request->query('view'), ['open', 'deferred', 'done'], true) ? $request->query('view') : 'open';
        $statuses = ['open' => ['open'], 'deferred' => ['deferred'], 'done' => ['linked', 'kept', 'gone']][$view];
        $q = trim((string) $request->query('q'));
        $reviews = PersonReview::where('type', 'dedication_name')->whereIn('status', $statuses)
            ->when($q !== '', fn ($query) => $query->where('key', 'like', '%' . QueueDedicationNamesCommand::key($q) . '%'))
            ->when($request->query('candidates') === '1', fn ($query) => $query->whereRaw('JSON_LENGTH(person_ids) > 0'))
            ->with('decider:id,name')
            // the names with a person they may be first, then those of the most works: one decision settles more
            ->orderByRaw('JSON_LENGTH(person_ids) > 0 DESC')
            ->orderByRaw("JSON_LENGTH(JSON_EXTRACT(suggestion, '$.row_ids')) DESC")->orderBy('id')
            ->paginate(20)->withQueryString();
        $counts = PersonReview::where('type', 'dedication_name')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status');
        $cards = $reviews->getCollection()->mapWithKeys(fn ($r) => [$r->id => $this->card($r)]);

        return view('admin.dedication-names.index', compact('reviews', 'counts', 'cards', 'view', 'q'));
    }

    /** The rows picked are tied to a person of the site: one of the candidates, or any picked by name or id. */
    public function link(Request $request, PersonReview $review)
    {
        abort_unless($review->type === 'dedication_name' && $review->isOpen(), 404);
        $data = $request->validate(['person_id' => 'required|integer', 'row_ids' => 'required|array|min:1', 'row_ids.*' => 'integer']);
        $person = Person::find($data['person_id']);
        if (! $person) {
            return back()->withErrors(['link' => 'این شخص در سایت نیست.']);
        }
        $rows = self::openRows($review)->whereIn('id', $data['row_ids']);
        if ($rows->isEmpty()) {
            return back()->withErrors(['link' => 'هیچ‌یک از این سطرها دیگر فقط نام نیست.']);
        }
        DB::transaction(fn () => $this->tie($review, $rows, $person, $request, false));

        return back()->with('success', Fa::num($rows->count()) . " اثر به {$person->name} پیوند خورد.");
    }

    /** A new person made from the name (and the dates the reviewer adds), and the rows picked tied to it. */
    public function create(Request $request, PersonReview $review, RecordCreator $creator)
    {
        abort_unless($review->type === 'dedication_name' && $review->isOpen(), 404);
        abort_unless($request->user()->can('people.edit'), 403);
        $data = $request->validate([
            'name' => 'required|string|max:600',
            'death_year_hijri' => 'nullable|integer|min:1|max:1500',
            'century_hijri' => 'nullable|integer|min:1|max:15',
            'row_ids' => 'required|array|min:1', 'row_ids.*' => 'integer',
        ]);
        $rows = self::openRows($review)->whereIn('id', $data['row_ids']);
        if ($rows->isEmpty()) {
            return back()->withErrors(['create' => 'هیچ‌یک از این سطرها دیگر فقط نام نیست.']);
        }
        try {
            $person = DB::transaction(function () use ($review, $rows, $data, $creator, $request) {
                $person = $creator->createPerson(array_intersect_key($data, array_flip(['name', 'death_year_hijri', 'century_hijri'])), $request->user()->id, $request->ip());
                $this->tie($review, $rows, $person, $request, true);

                return $person;
            });
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['create' => $e->getMessage()]);
        }

        return back()->with('success', "شخص «{$person->name}» ساخته شد و " . Fa::num($rows->count()) . ' اثر به او پیوند خورد.');
    }

    /** «نام بماند»: the rows keep the name alone. «بعداً» sets the name aside, still open. */
    public function status(Request $request, PersonReview $review)
    {
        abort_unless($review->type === 'dedication_name' && $review->isOpen(), 404);
        $status = $request->validate(['status' => 'required|in:kept,deferred,open'])['status'];
        $review->update($status === 'kept'
            ? ['status' => 'kept', 'decided_by' => auth()->id(), 'decided_at' => now(), 'decision' => array_merge((array) $review->decision, ['kept_row_ids' => self::openRows($review)->pluck('id')->all()])]
            : ['status' => $status]);

        return back()->with('success', $status === 'kept' ? 'ثبت شد: نام همان‌طور که هست می‌ماند.' : ($status === 'deferred' ? 'برای بعد کنار گذاشته شد.' : 'به صف بازگشت.'));
    }

    /** The item's rows still a name only and not a reviewer's, as the queue saw them. */
    public static function openRows(PersonReview $review): Collection
    {
        return WorkPerson::whereIn('id', (array) ($review->suggestion['row_ids'] ?? []))->whereIn('role', QueueDedicationNamesCommand::ROLES)
            ->whereNull('person_id')->whereNull('suggestion_id')->with('work:id,slug,primary_title,composition_year_hijri,author_id,author_name,dedication')
            ->orderBy('work_id')->orderBy('id')->get();
    }

    private function tie(PersonReview $review, Collection $rows, Person $person, Request $request, bool $made): void
    {
        $tag = 'dedication_name:' . $review->id;
        foreach ($rows as $row) {
            $twin = WorkPerson::where('work_id', $row->work_id)->where('role', $row->role)->where('person_id', $person->id)->exists();
            if ($twin) {
                // the work names this person in this role already: the name row goes, and comes back on undo
                $old = $row->getAttributes();
                $row->delete();
                AuditLog::create(['user_id' => auth()->id(), 'auditable_type' => \App\Models\Work::class, 'auditable_id' => $row->work_id, 'action' => 'verify',
                    'old_values' => ['removed_person_role' => $old], 'new_values' => ['person_role_removed' => $row->id, 'person_id' => $person->id, 'review' => $tag],
                    'ip_address' => $request->ip()]);
            } else {
                $old = ['person_id' => null, 'name' => $row->name];
                $row->update(['person_id' => $person->id, 'name' => null]);
                AuditLog::create(['user_id' => auth()->id(), 'auditable_type' => WorkPerson::class, 'auditable_id' => $row->id, 'action' => 'update',
                    'old_values' => $old, 'new_values' => ['person_id' => $person->id, 'name' => null, 'review' => $tag], 'ip_address' => $request->ip()]);
            }
            $row->work?->searchable();
        }
        $decision = (array) ($review->decision ?? []);
        $decision['links'][] = ['person_id' => $person->id, 'row_ids' => $rows->pluck('id')->all(), 'made' => $made];
        $left = self::openRows($review)->isNotEmpty();
        $review->update(['decision' => $decision] + ($left ? [] : ['status' => 'linked', 'decided_by' => auth()->id(), 'decided_at' => now()]));
    }

    private function card(PersonReview $review): array
    {
        $rows = self::openRows($review);
        $workIds = $rows->pluck('work_id')->unique();
        $copies = $workIds->isEmpty() ? collect() : DB::table('manuscripts')->whereIn('work_id', $workIds)
            ->selectRaw('work_id, COUNT(*) n, MIN(COALESCE(copy_date_hijri_year, copy_date_from)) earliest')->groupBy('work_id')->get()->keyBy('work_id');
        $authors = Person::whereIn('id', $rows->pluck('work.author_id')->filter()->unique())->get(['id', 'name', 'death_year_hijri'])->keyBy('id');

        return [
            'name' => (string) ($review->suggestion['name'] ?? ''),
            'rows' => $rows->map(fn (WorkPerson $r) => [
                'row' => $r,
                'work' => $r->work,
                'author' => $r->work?->author_id ? $authors[$r->work->author_id] ?? null : null,
                'copies' => (int) ($copies[$r->work_id]->n ?? 0),
                'earliest' => $copies[$r->work_id]->earliest ?? null,
            ]),
            'all' => count((array) ($review->suggestion['row_ids'] ?? [])),
            'profiles' => app(\App\Services\PersonReviewQueue::class)->profiles(array_map('intval', (array) $review->person_ids), false),
            'near' => ($review->suggestion['candidates'] ?? null) === 'near',
            'decision' => $review->decision,
        ];
    }
}
