<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\LinkNamedAuthorsCommand;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Person;
use App\Models\PersonReview;
use App\Models\Work;
use App\Suggestions\ContributorRelations;
use App\Suggestions\RecordCreator;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The panel's «پدیدآور بی‌شخص» (step 14.477, backlog item 179): a name the catalogue gives as a work's author with no
 * person of the site, one item for each name (PersonReview type author_name), with its works and any person it may
 * be (person_ids: namesakes, or near names). The reviewer ties the works picked to a person of the site, or to a new
 * one made from the name, or keeps the name as it is. A name with one person of exactly that name is in «پیوند
 * پدیدآور» instead. Every tie is in the audit log («verify» of the work, «create» of a person), undoable there.
 * Filled by reviews:queue-leftovers.
 */
class AuthorNameController extends Controller
{
    public function index(Request $request)
    {
        $view = in_array($request->query('view'), ['open', 'deferred', 'done'], true) ? $request->query('view') : 'open';
        $statuses = ['open' => ['open'], 'deferred' => ['deferred'], 'done' => ['linked', 'kept', 'gone']][$view];
        $q = trim((string) $request->query('q'));
        $reviews = PersonReview::where('type', 'author_name')->whereIn('status', $statuses)
            ->when($q !== '', fn ($query) => $query->where('key', 'like', '%' . LinkNamedAuthorsCommand::key($q) . '%'))
            ->when($request->query('candidates') === '1', fn ($query) => $query->whereRaw('JSON_LENGTH(person_ids) > 0'))
            ->with('decider:id,name')
            // the names of the most works first: one decision settles more
            ->orderByRaw("JSON_LENGTH(JSON_EXTRACT(suggestion, '$.work_ids')) DESC")->orderBy('id')
            ->paginate(20)->withQueryString();
        $counts = PersonReview::where('type', 'author_name')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status');
        $cards = $reviews->getCollection()->mapWithKeys(fn ($r) => [$r->id => $this->card($r)]);

        return view('admin.author-names.index', compact('reviews', 'counts', 'cards', 'view', 'q'));
    }

    /** The works picked are tied to a person of the site: one of the candidates, or any picked by name or id. */
    public function link(Request $request, PersonReview $review, ContributorRelations $relations)
    {
        abort_unless($review->type === 'author_name' && $review->isOpen(), 404);
        $data = $request->validate(['person_id' => 'required|integer', 'work_ids' => 'required|array|min:1', 'work_ids.*' => 'integer']);
        $person = Person::find($data['person_id']);
        if (! $person) {
            return back()->withErrors(['link' => 'این شخص در سایت نیست.']);
        }
        $works = $this->open($review)->whereIn('id', $data['work_ids']);
        if ($works->isEmpty()) {
            return back()->withErrors(['link' => 'هیچ‌یک از این آثار دیگر بی‌پدیدآور نیست.']);
        }
        try {
            DB::transaction(fn () => $this->tie($review, $works, $person, $relations, $request, false));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['link' => $e->getMessage()]);
        }

        return back()->with('success', \App\Support\Fa::num($works->count()) . " اثر به {$person->name} پیوند خورد.");
    }

    /** A new person made from the name (and the dates the reviewer adds), and the works picked tied to it. */
    public function create(Request $request, PersonReview $review, RecordCreator $creator, ContributorRelations $relations)
    {
        abort_unless($review->type === 'author_name' && $review->isOpen(), 404);
        abort_unless($request->user()->can('people.edit'), 403);
        $data = $request->validate([
            'name' => 'required|string|max:600',
            'death_year_hijri' => 'nullable|integer|min:1|max:1500',
            'century_hijri' => 'nullable|integer|min:1|max:15',
            'work_ids' => 'required|array|min:1', 'work_ids.*' => 'integer',
        ]);
        $works = $this->open($review)->whereIn('id', $data['work_ids']);
        if ($works->isEmpty()) {
            return back()->withErrors(['create' => 'هیچ‌یک از این آثار دیگر بی‌پدیدآور نیست.']);
        }
        try {
            $person = DB::transaction(function () use ($review, $works, $data, $creator, $relations, $request) {
                $person = $creator->createPerson(array_intersect_key($data, array_flip(['name', 'death_year_hijri', 'century_hijri'])), $request->user()->id, $request->ip());
                $this->tie($review, $works, $person, $relations, $request, true);

                return $person;
            });
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['create' => $e->getMessage()]);
        }

        return back()->with('success', "شخص «{$person->name}» ساخته شد و " . \App\Support\Fa::num($works->count()) . ' اثر به او پیوند خورد.');
    }

    /** «نام بماند»: the works keep the name alone. «بعداً» sets the name aside, still open. */
    public function status(Request $request, PersonReview $review)
    {
        abort_unless($review->type === 'author_name' && $review->isOpen(), 404);
        $status = $request->validate(['status' => 'required|in:kept,deferred,open'])['status'];
        $review->update($status === 'kept'
            ? ['status' => 'kept', 'decided_by' => auth()->id(), 'decided_at' => now(), 'decision' => ['kept_work_ids' => $this->open($review)->pluck('id')->all()]]
            : ['status' => $status]);

        return back()->with('success', $status === 'kept' ? 'ثبت شد: نام پدیدآور همان‌طور که هست می‌ماند.' : ($status === 'deferred' ? 'برای بعد کنار گذاشته شد.' : 'به صف بازگشت.'));
    }

    /** The item's works still under the name and with no person, as the queue saw them. */
    public static function openWorks(PersonReview $review): Collection
    {
        $spellings = (array) ($review->suggestion['spellings'] ?? [$review->suggestion['name'] ?? '']);

        return Work::whereIn('id', (array) ($review->suggestion['work_ids'] ?? []))->whereNull('author_id')
            ->whereIn(DB::raw('TRIM(author_name)'), $spellings)->orderBy('id')->get();
    }

    private function open(PersonReview $review): Collection
    {
        return self::openWorks($review);
    }

    private function tie(PersonReview $review, Collection $works, Person $person, ContributorRelations $relations, Request $request, bool $made): void
    {
        foreach ($works as $work) {
            $result = $relations->set($work, $person);
            AuditLog::create(['user_id' => auth()->id(), 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'verify',
                'old_values' => $result['old'] + ['author_id' => null], 'new_values' => $result['new'] + ['review' => 'author_name:' . $review->id],
                'ip_address' => $request->ip()]);
        }
        $decision = (array) ($review->decision ?? []);
        $decision['links'][] = ['person_id' => $person->id, 'work_ids' => $works->pluck('id')->all(), 'made' => $made];
        $left = $this->open($review)->isNotEmpty();
        $review->update(['decision' => $decision] + ($left ? [] : ['status' => 'linked', 'decided_by' => auth()->id(), 'decided_at' => now()]));
    }

    private function card(PersonReview $review): array
    {
        $works = self::openWorks($review);
        $name = (string) ($review->suggestion['name'] ?? '');
        $copies = $works->isEmpty() ? collect() : DB::table('manuscripts')->whereIn('work_id', $works->pluck('id'))
            ->selectRaw('work_id, COUNT(*) n, MIN(COALESCE(copy_date_hijri_year, copy_date_from)) earliest')->groupBy('work_id')->get()->keyBy('work_id');

        return [
            'name' => $name,
            'works' => $works->map(fn (Work $w) => [
                'work' => $w,
                'copies' => (int) ($copies[$w->id]->n ?? 0),
                'earliest' => $copies[$w->id]->earliest ?? null,
                'context' => self::context((string) $w->fankhaText(), trim((string) $w->author_name)),
            ]),
            'all' => count((array) ($review->suggestion['work_ids'] ?? [])),
            'profiles' => app(\App\Services\PersonReviewQueue::class)->profiles(array_map('intval', (array) $review->person_ids), false),
            'near' => ($review->suggestion['candidates'] ?? null) === 'near',
            'decision' => $review->decision,
        ];
    }

    /** The entry's words around the name, to tell who is meant */
    private static function context(string $text, string $name): ?string
    {
        // without the page marks of the print («<!-- page: 169 -->»)
        $text = trim(preg_replace(['/<!--.*?-->/us', '/\s+/u'], [' ', ' '], $text));
        if ($text === '') {
            return null;
        }
        $at = $name === '' ? false : mb_strpos($text, $name);
        $start = $at === false ? 0 : max(0, $at - 80);
        $snippet = mb_substr($text, $start, 260);

        return ($start > 0 ? '…' : '') . trim(preg_replace('/\s+/u', ' ', $snippet)) . (mb_strlen($text) > $start + 260 ? '…' : '');
    }
}
