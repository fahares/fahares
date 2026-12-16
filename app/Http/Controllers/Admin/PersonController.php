<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Helpers\TextNormalizer;
use App\Models\Person;
use App\Services\PersonMerger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PersonController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->query('q');
        $role = $request->query('role');
        $century = $request->query('century');

        $query = Person::query();

        if ($search) {
            // normalized_name is kept in the forms of TextNormalizer: what is typed is brought to them too
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('normalized_name', 'like', '%' . addcslashes(TextNormalizer::normalize($search), '%_\\') . '%'));
        }

        if ($role === 'author') {
            $query->where('is_author', true);
        } elseif ($role === 'scribe') {
            $query->where('is_scribe', true);
        }

        if ($century) {
            Person::whereInCentury($query, (int) $century);
        }

        $people = $query->orderByDesc('works_count')
            ->orderByDesc('manuscripts_count')
            ->paginate(25)
            ->withQueryString();

        return view('admin.people.index', compact('people', 'search', 'role', 'century'));
    }

    /**
     * «شخص تازه» (backlog item 161, step 14.381): the fields of the edit form, with the source the person was read
     * from. The namesakes the site has are shown first, and the person is made only when told again.
     */
    public function create()
    {
        return view('admin.people.create', [
            'picked' => ['source_id' => ($id = (int) old('source_id')) && ($source = \App\Models\Source::find($id)) ? \App\Suggestions\SuggestionRegistry::describe($source) : null],
            'duplicates' => session('duplicates') ? Person::whereIn('id', session('duplicates'))->orderByDesc('works_count')->get() : collect(),
        ]);
    }

    public function store(Request $request, \App\Suggestions\RecordCreator $creator)
    {
        $data = $request->validate(self::personRules() + [
            'source_id' => 'nullable|integer|exists:sources,id',
            'source_place' => 'nullable|required_with:source_id|string|max:60',
            'source_text' => 'nullable|string|max:300',
        ]);

        $duplicates = $creator->personDuplicates($data['name'], self::nameLines(self::withoutTransliterations($data['aliases'] ?? null)) ?? []);
        if ($duplicates->isNotEmpty() && ! $request->boolean('confirm_duplicate')) {
            return back()->withInput()->with('duplicates', $duplicates->pluck('id')->all());
        }

        try {
            $person = $creator->createPerson($data, $request->user()->id, $request->ip());
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.people.edit', $person)
            ->with('success', 'رکورد شخص ساخته شد.'
                . ($duplicates->isNotEmpty() ? ' اگر با یکی از هم‌نام‌ها یک شخص است، از «ادغام با شخص دیگر» ادغامش کنید.' : '')
                . ' از لاگ ممیزی بازگرداندنی است.');
    }

    /** The person's own fields, as the edit form and the new-person form take them. */
    private static function personRules(): array
    {
        return [
            'name' => 'required|string|max:600',
            'birth_year_hijri' => 'nullable|integer',
            'death_year_hijri' => 'nullable|integer',
            'century_hijri' => 'nullable|integer|between:1,15',
            'century_from' => 'nullable|integer|between:1,15|lte:century_hijri',
            'death_year_gregorian' => 'nullable|integer',
            'transliteration' => 'nullable|string',
            'bio_notes' => 'nullable|string',
            'aliases' => 'nullable|string|max:20000',
            'wrong_names' => 'nullable|string|max:20000',
            'name_ar' => 'nullable|string|max:600',
            'aliases_ar' => 'nullable|string|max:20000',
        ];
    }

    public function edit(Person $person)
    {
        return view('admin.people.edit', compact('person'));
    }

    public function update(Request $request, Person $person)
    {
        $validated = $request->validate(self::personRules());

        $oldValues = $person->toArray();

        $person->update([
            'name' => $validated['name'],
            'normalized_name' => preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $validated['name']),
            'birth_year_hijri' => $validated['birth_year_hijri'] ?? null,
            'death_year_hijri' => $validated['death_year_hijri'] ?? null,
            'century_hijri' => $validated['century_hijri'] ?? null,
            // with a birth year the model derives it (step 14.247)
            ...(empty($validated['birth_year_hijri']) ? ['century_from' => $validated['century_from'] ?? null] : []),
            'death_year_gregorian' => $validated['death_year_gregorian'] ?? null,
            'transliteration' => $validated['transliteration'] ?? null,
            'bio_notes' => $validated['bio_notes'] ?? null,
            // One name a line; a misspelt form stays searchable but is not listed (backlog item 90)
            // «نام | آوانگاری»: the name goes to the list, its transliteration to the map beside it (step 14.299)
            'aliases' => self::nameLines(self::withoutTransliterations($validated['aliases'] ?? null)),
            'alias_transliterations' => self::transliterations($validated['aliases'] ?? null),
            'wrong_names' => self::nameLines($validated['wrong_names'] ?? null),
            ...self::arabicNames($person, $validated),
        ]);

        if (method_exists($person, 'searchable')) {
            $person->searchable();
        }

        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Person::class,
            'auditable_id' => $person->id,
            'action' => 'update',
            'old_values' => $oldValues,
            'new_values' => $person->toArray(),
            'ip_address' => $request->ip(),
        ]);

        return redirect()->route('admin.people.index')
            ->with('success', "مشخصات پدیدآور [{$person->name}] با موفقیت به‌روزرسانی شد.");
    }

    /**
     * The Arabic name and the Arabic of the other names as the form sent them (step 14.642). A name written here is
     * «manual» and no draft replaces it; an untouched draft keeps its source; an emptied one is left to the drafts.
     */
    private static function arabicNames(Person $person, array $validated): array
    {
        $out = [];
        $name = trim((string) ($validated['name_ar'] ?? ''));
        if ($name !== (string) $person->name_ar) {
            $out = ['name_ar' => $name ?: null, 'name_ar_source' => $name === '' ? null : Person::NAME_MANUAL];
        }
        $aliases = [];
        foreach (self::nameLines($validated['aliases_ar'] ?? null) ?? [] as $line) {
            [$persian, $arabic] = array_map('trim', explode('=', $line, 2) + [1 => '']);
            if ($persian !== '' && $arabic !== '') {
                $aliases[$persian] = $arabic;
            }
        }

        // a line written or changed here is a person's: no draft replaces it (step 14.658)
        $before = (array) ($person->aliases_ar ?? []);
        $manual = array_values(array_filter(array_keys($aliases), fn ($persian) => ($before[$persian] ?? null) !== $aliases[$persian]
            || in_array($persian, (array) ($person->aliases_ar_manual ?? []), true)));

        return $out + ['aliases_ar' => $aliases ?: null, 'aliases_ar_manual' => $manual ?: null];
    }

    public function search(Request $request)
    {
        $q = trim($request->input('q', ''));
        if (empty($q)) {
            return response()->json([]);
        }

        // Exact match by numeric ID
        if (is_numeric($q)) {
            $person = Person::find((int) $q);
            if ($person) {
                return response()->json([
                    $this->formatPersonResult($person),
                ]);
            }
        }

        // Full-text search via Meilisearch with database fallback and merging
        $scoutHits = collect();
        try {
            $scoutHits = Person::search(TextNormalizer::normalize($q))->take(12)->get();
        } catch (\Throwable $e) {
            // Meilisearch offline or unreachable
        }

        $dbMatches = Person::where(function ($query) use ($q) {
            $query->where('name', 'like', "%{$q}%")
                  ->orWhere('normalized_name', 'like', '%' . addcslashes(TextNormalizer::normalize($q), '%_\\') . '%');
        })
        ->orderByDesc('works_count')
        ->take(12)
        ->get();

        $people = $scoutHits->concat($dbMatches)->unique('id')->take(12);

        return response()->json($people->map(fn($p) => $this->formatPersonResult($p))->values());
    }

    public function merge(Request $request)
    {
        if ($request->isMethod('GET')) {
            $preloadedSource = $preloadedTarget = $source = $target = null;
            // Opened from the namesake queue (backlog item 100): its people, one at a time into the kept one
            $review = $this->reviewMerge($request);
            if ($review) {
                $request->query->set('source_id', $review['remaining'][0] ?? null);
                $request->query->set('target_id', $review['target_id']);
            }

            if ($request->filled('source_id')) {
                $source = Person::find($request->query('source_id'));
                if ($source) {
                    $preloadedSource = $this->formatPersonResult($source);
                }
            }

            if ($request->filled('target_id')) {
                $target = Person::find($request->query('target_id'));
                if ($target) {
                    $preloadedTarget = $this->formatPersonResult($target);
                }
            }

            $suggestionId = $request->integer('suggestion_id') ?: null;
            // Both people known: the fields to decide before the merge (backlog items 46 and 90)
            $comparison = $source && $target && ! $source->is($target)
                ? \App\Suggestions\MergeComparison::rows($source, $target) : null;

            return view('admin.people.merge', compact('preloadedSource', 'preloadedTarget', 'suggestionId', 'comparison', 'review'));
        }

        $validated = $request->validate([
            'source_id' => 'required|integer|exists:people,id|different:target_id',
            'target_id' => 'required|integer|exists:people,id',
            'fields' => 'nullable|array',
        ], [
            'source_id.required' => 'شناسه شخص مبدأ الزامی است.',
            'target_id.required' => 'شناسه شخص مقصد الزامی است.',
            'source_id.different' => 'شخص مبدأ و مقصد نمی‌توانند یکسان باشند.',
            'source_id.exists' => 'شخص مبدأ یافت نشد.',
            'target_id.exists' => 'شخص مقصد یافت نشد.',
        ]);

        $source = Person::findOrFail($validated['source_id']);
        $target = Person::findOrFail($validated['target_id']);

        // Opened from a "same person" suggestion: the merge closes it, whichever record is kept
        $suggestion = FieldSuggestion::where('id', (int) $request->input('suggestion_id'))
            ->where('status', 'pending')->where('kind', 'relation')->where('suggestable_type', Person::class)->first();
        if ($suggestion && ! in_array($suggestion->suggestable_id, [$source->id, $target->id], true)) {
            $suggestion = null;
        }

        // From the namesake queue: only a pair of the review's own people
        $review = $this->reviewMerge($request);
        if ($review && ($review['target_id'] !== $target->id || ! in_array($source->id, $review['remaining'], true))) {
            $review = null;
        }

        DB::transaction(function () use ($source, $target, $request, $suggestion, $review) {
            // The comparison posts its choices for the pair it was drawn for; another pair takes the defaults
            $compared = $request->input('compared') === $source->id . '-' . $target->id;
            app(PersonMerger::class)->merge($source, $target, auth()->id(), $request->ip(),
                $review ? ['reason' => 'person review', 'review_id' => $review['model']->id] : ($suggestion ? ['suggestion_id' => $suggestion->id] : []),
                keepPrintedNames: (bool) $review, fields: $compared ? (array) $request->input('fields', []) : null);

            $suggestion?->update([
                'status' => 'approved',
                'resolution' => ['applied' => true, 'kept_id' => $target->id, 'removed_id' => $source->id],
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]);
        });

        $done = 'شخص تکراری «' . $source->name . '» (#' . \App\Support\Fa::digits($source->id) . ') در «' . $target->name . '» (#' . \App\Support\Fa::digits($target->id) . ') ادغام شد.';
        if ($review) {
            $left = array_values(array_diff($review['remaining'], [$source->id]));
            if ($left) {
                return redirect()->route('admin.people.merge', ['person_review' => $review['model']->id, 'merge_ids' => $review['ids'], 'target_id' => $target->id])
                    ->with('success', $done . ' ' . \App\Support\Fa::num(count($left)) . ' رکورد دیگر مانده است.');
            }
            app(PersonReviewController::class)->decide($review['model'], 'merged', ['merge_ids' => $review['ids'], 'target_id' => $target->id], null);

            return redirect()->route('admin.person-reviews.index')->with('success', $done);
        }

        return redirect()->route('admin.people.index')
            ->with('success', 'شخص تکراری «' . $source->name . '» (#' . \App\Support\Fa::digits($source->id) . ') در «' . $target->name . '» (#' . \App\Support\Fa::digits($target->id) . ') ادغام شد.');
    }

    /**
     * A merge opened from an open namesake review: its people the admin marked, the kept one, and those of them
     * still standing apart from it.
     *
     * @return array{model: \App\Models\PersonReview, ids: list<int>, target_id: int, remaining: list<int>}|null
     */
    private function reviewMerge(Request $request): ?array
    {
        $model = $request->integer('person_review') ? \App\Models\PersonReview::find($request->integer('person_review')) : null;
        if (! $model || $model->type !== 'duplicate' || ! $model->isOpen()) {
            return null;
        }
        $ids = array_values(array_intersect(array_map('intval', (array) $request->input('merge_ids', [])), $model->person_ids));
        $targetId = $request->integer('target_id');
        if (count($ids) < 2 || ! in_array($targetId, $ids, true)) {
            return null;
        }
        $remaining = Person::whereIn('id', array_diff($ids, [$targetId]))->orderBy('id')->pluck('id')->all();

        return $remaining ? ['model' => $model, 'ids' => $ids, 'target_id' => $targetId, 'remaining' => $remaining] : null;
    }

    /** The lines of the other names without what follows «|». */
    public static function withoutTransliterations(?string $text): string
    {
        return implode("\n", array_map(fn ($line) => trim(explode('|', $line, 2)[0]), preg_split('/\R/u', (string) $text)));
    }

    /** name => transliteration, from the lines written «نام | آوانگاری». */
    public static function transliterations(?string $text): ?array
    {
        $map = [];
        foreach (preg_split('/\R/u', (string) $text) as $line) {
            [$name, $transliteration] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            if ($name !== '' && $transliteration !== '') {
                $map[$name] = $transliteration;
            }
        }

        return $map ?: null;
    }

    private static function nameLines(?string $text): ?array
    {
        $names = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/u', (string) $text)), 'strlen')));

        return $names ?: null;
    }

        protected function formatPersonResult(Person $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'century_hijri' => $p->century_hijri,
            'centuries_text' => $p->centuriesText('قرن', ''),
            'death_year_hijri' => $p->death_year_hijri,
            'works_count' => (int) ($p->works_count ?? 0),
            'manuscripts_count' => (int) ($p->manuscripts_count ?? 0),
            'is_author' => (bool) $p->is_author,
            'is_scribe' => (bool) $p->is_scribe,
            'url' => route('people.show', $p),
        ];
    }
}
