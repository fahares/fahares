<?php

namespace App\Http\Controllers\Admin;

use App\Auth\Permissions;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Person;
use App\Models\Manuscript;
use App\Models\SourceEntry;
use App\Notifications\SuggestionNotifier;
use App\Review\CollectiveReview;
use App\Suggestions\RecordMerger;
use App\Suggestions\NoteTypes;
use App\Suggestions\RelationInput;
use App\Suggestions\LocalForms;
use App\Suggestions\SuggestionApplier;
use App\Suggestions\SuggestionRegistry;
use App\Support\HijriYear;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SuggestionController extends Controller
{
    /** How long the edit mode offers to take back one's own direct edit (backlog item 67). */
    public const UNDO_MINUTES = 15;

    public function index(Request $request)
    {
        $status = $request->query('status', 'pending');
        $type = $request->query('type');

        $query = FieldSuggestion::with(['user', 'reviewer']);

        // the suggestions written on the pages of one language (step 14.658)
        if (($locale = $request->query('locale')) && isset(\App\Support\Locales::active()[$locale])) {
            $locale === config('locales.default') ? $query->whereNull('locale') : $query->where('locale', $locale);
        }
        // Pending ones asked about wait in their own tab until the submitter answers (backlog item 91). The votes of
        // «تصحیح جمعی» wait beside their items in the panel's queues (step 14.417): only the filter of that kind lists them
        $kind = $request->query('kind');
        match ($status) {
            'all' => null,
            'pending' => $kind === 'collective' ? $query->where('status', 'pending')->whereNull('awaiting_reply_since') : $query->inQueue(),
            'awaiting' => $query->where('status', 'pending')->whereNotNull('awaiting_reply_since'),
            default => $query->where('status', $status),
        };

        if ($type === 'feedback') {
            $query->where('kind', 'feedback');
        } elseif ($type) {
            $query->where('suggestable_type', 'like', "%{$type}%");
        }

        // From the dashboard's queue; field suggestions include the general ones
        if (in_array($kind, ['field', 'relation', 'note', 'feedback'], true)) {
            $query->whereIn('kind', $kind === 'field' ? ['field', 'general'] : [$kind]);
        }
        // The answers of «تصحیح جمعی» (backlog item 80)
        if ($kind === 'collective') {
            $query->whereNotNull('field_suggestions.review_queue');
        }

        // Agreeing opinions of «تصحیح جمعی» move their item up: by the weight of its best-supported answer (any other
        // suggestion counts as one), the opinions on one item together, newest first
        if ($status === 'pending') {
            $query->leftJoinSub(CollectiveReview::agreement(), 'agreement', fn ($j) => $j->on('agreement.review_queue', '=', 'field_suggestions.review_queue')
                ->on('agreement.review_item_id', '=', 'field_suggestions.review_item_id'))
                ->select('field_suggestions.*')
                ->orderByRaw('COALESCE(agreement.agreement, 1) DESC')
                ->orderByRaw('field_suggestions.review_queue IS NULL, field_suggestions.review_queue, field_suggestions.review_item_id');
        }
        $suggestions = $query->latest('field_suggestions.id')->paginate(20)->withQueryString();
        // Each row names its record (step 14.72)
        $suggestions->getCollection()->loadMorph('suggestable', [Manuscript::class => ['work', 'libraryRecord']]);
        $opinions = CollectiveReview::opinionsFor($suggestions->getCollection());

        $stats = [
            'pending' => FieldSuggestion::inQueue()->count(),
            'awaiting' => FieldSuggestion::where('status', 'pending')->whereNotNull('awaiting_reply_since')->count(),
            'approved' => FieldSuggestion::where('status', 'approved')->count(),
            'rejected' => FieldSuggestion::where('status', 'rejected')->count(),
            'total' => FieldSuggestion::count(),
        ];
        // The votes kept off the desk, per queue, for the line that sends the reviewer to them
        $votes = $status === 'pending' && $kind !== 'collective' ? FieldSuggestion::where('status', 'pending')->whereNotNull('review_queue')
            ->whereNotIn('id', CollectiveReview::onDesk(FieldSuggestion::query())->select('id'))
            ->groupBy('review_queue')->selectRaw('review_queue, COUNT(DISTINCT review_item_id) n')->pluck('n', 'review_queue')->all() : [];

        return view('admin.suggestions.index', compact('suggestions', 'stats', 'status', 'type', 'opinions', 'votes'));
    }

    public function show(FieldSuggestion $suggestion)
    {
        $suggestion->load(['user', 'reviewer', 'thread.messages.author']);
        $suggestion->thread?->update(['staff_read_at' => now()]);
        $target = $suggestion->suggestable;
        $field = $suggestion->fieldDefinition();

        $people = ['candidates' => collect(), 'suggested' => null, 'current' => null];
        if ($field && $field['input'] === 'person') {
            $people['suggested'] = Person::find($suggestion->payload['person_id'] ?? null);
            $people['current'] = $target ? Person::find($target->{$field['id_column']}) : null;
            $people['candidates'] = $this->personCandidates($suggestion->suggested_value)
                ->reject(fn (Person $p) => in_array($p->id, [$people['suggested']?->id, $people['current']?->id], true));
        }

        // A suggestion saved without the value then on the record (one converted before step 14.60) shows the value now
        $currentValue = $suggestion->current_value;
        $currentIsLive = false;
        if (($currentValue === null || $currentValue === '') && $field && $target && $suggestion->status === 'pending') {
            $currentValue = SuggestionRegistry::currentValue($target, $field);
            $currentIsLive = $currentValue !== null;
        }

        $parsedYear = $field && $field['input'] === 'hijri_date' ? HijriYear::parse($suggestion->applied_value ?? $suggestion->suggested_value) : null;

        // The adopted reading an approval here would replace
        $previousAdopted = $field && $suggestion->standing !== 'adopted'
            ? FieldSuggestion::adoptedFor($suggestion->suggestable_type, $suggestion->suggestable_id, $suggestion->field_name)->whereKeyNot($suggestion->id)->first()
            : null;

        $relation = $suggestion->relationDefinition();
        $relationTarget = $suggestion->relationTarget();

        // Taking back the adoption of an alternative leaves it an alternative (see reopen)
        $wasPromoted = $suggestion->standing === 'adopted'
            && ! empty(AuditLog::activeForSuggestion($suggestion->id)?->new_values['promoted']);

        // The review desk's context and the submitter's record (step 14.72)
        $recordInfo = $target ? SuggestionRegistry::describe($target) : null;
        $printedPage = $target ? $this->printedPage($target, $field) : null;
        $submitterStats = $this->submitterStats($suggestion);
        $fieldHistory = $suggestion->kind === 'field' && $suggestion->suggestable_id
            ? FieldSuggestion::where('suggestable_type', $suggestion->suggestable_type)->where('suggestable_id', $suggestion->suggestable_id)
                ->where('kind', 'field')->where('field_name', $suggestion->field_name)->whereKeyNot($suggestion->id)
                ->latest('id')->take(10)->get()
            : collect();

        return view('admin.suggestions.show', compact('suggestion', 'target', 'field', 'people', 'currentValue', 'currentIsLive', 'parsedYear', 'relation', 'relationTarget', 'previousAdopted', 'wasPromoted',
            'recordInfo', 'printedPage', 'submitterStats', 'fieldHistory'));
    }

    /**
     * How many of the submitter's suggestions were approved, rejected or wait (this one included): by account, else by
     * the guest's email. Null for a guest who left no email.
     *
     * @return array{approved: int, rejected: int, pending: int}|null
     */
    private function submitterStats(FieldSuggestion $suggestion): ?array
    {
        $query = match (true) {
            (bool) $suggestion->user_id => FieldSuggestion::where('user_id', $suggestion->user_id),
            (bool) $suggestion->guest_email => FieldSuggestion::whereNull('user_id')->where('guest_email', $suggestion->guest_email),
            default => null,
        };
        if (! $query) {
            return null;
        }
        $counts = $query->whereIn('status', ['approved', 'rejected', 'pending'])
            ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return ['approved' => (int) ($counts['approved'] ?? 0), 'rejected' => (int) ($counts['rejected'] ?? 0), 'pending' => (int) ($counts['pending'] ?? 0)];
    }

    /**
     * The printed catalogue page of the record, for the desk's context strip: the entry the field is about if it has
     * one, else the first entry with a page image or a page text.
     *
     * @return array{label: string, viewer?: array, url?: string}|null
     */
    private function printedPage(Model $target, ?array $field): ?array
    {
        if (! in_array(class_basename($target), ['Manuscript', 'Work'], true)) {
            return null;
        }
        $entries = SourceEntry::with(['source', 'sourceVolume'])
            ->where('citable_type', $target->getMorphClass())->where('citable_id', $target->getKey())
            ->whereNotNull('source_volume_id')->where('status', '!=', SourceEntry::STATUS_REJECTED)
            ->when($field['entry_id'] ?? null, fn ($q, $id) => $q->orderByRaw('id = ? DESC', [$id]))
            ->orderBy('id')->take(5)->get();
        foreach ($entries as $entry) {
            if ($viewer = $entry->viewer()) {
                return ['label' => $entry->sourceName(), 'viewer' => $viewer];
            }
            if ($url = $entry->textPageUrl()) {
                return ['label' => $entry->sourceName(), 'url' => $url];
            }
        }

        return null;
    }

    /** Reviewer outcomes for a field suggestion and the standing each gives it. */
    public const OUTCOMES = [
        'adopt' => 'adopted',
        'alternative' => 'alternative',
        'ocr_fix' => 'edit',
        'parser_fix' => 'edit',
    ];

    public function approve(Request $request, FieldSuggestion $suggestion, SuggestionApplier $applier)
    {
        // An alternative reading can later be adopted; anything else is reviewed once
        $promoting = $suggestion->status === 'approved' && $suggestion->standing === 'alternative';
        abort_unless($suggestion->status === 'pending' || $promoting, 409, 'این پیشنهاد پیش‌تر داوری شده است.');
        $this->guardRevision($request, $suggestion);

        // An answer of «تصحیح جمعی» on people, or a vote on a machine's guess (step 14.417), is decided with its item in
        // the panel's queue, which settles it
        if ($suggestion->status === 'pending' && $suggestion->review_queue
            && (in_array($suggestion->review_queue, CollectiveReview::DECIDED_IN_QUEUE, true) || ! CollectiveReview::isOnDesk($suggestion))) {
            return back()->withErrors(['applied_value' => 'دربارۀ این مورد در صف بررسی آن تصمیم بگیرید؛ این پاسخ با همان تصمیم بسته می‌شود.']);
        }

        if ($suggestion->kind === 'relation') {
            $this->authorizeTool($request, $suggestion);

            return $this->approveRelation($request, $suggestion, app(RecordMerger::class));
        }

        $field = $suggestion->fieldDefinition();
        $target = $suggestion->suggestable;

        // The reviewer form offers one radio group: "p:<id>", "manual" (typed id), "create" or "text"
        $pick = (string) $request->input('person_pick', '');
        if ($pick !== '') {
            $request->merge(match (true) {
                str_starts_with($pick, 'p:') => ['person_action' => 'link', 'person_id' => (int) substr($pick, 2)],
                $pick === 'manual' => ['person_action' => 'link', 'person_id' => (int) $request->input('person_manual_id')],
                default => ['person_action' => $pick],
            });
        }

        $validated = $request->validate([
            'applied_value' => 'nullable|string',
            'revision_category' => 'nullable|string|in:scholarly_correction,parser_fix,ocr_fix',
            'admin_notes' => 'nullable|string|max:1000',
            'hijri_year' => 'nullable|integer|min:' . HijriYear::MIN . '|max:' . HijriYear::MAX,
            'person_action' => ['nullable', Rule::in(SuggestionApplier::PERSON_ACTIONS)],
            'person_id' => 'nullable|integer',
            'outcome' => ['nullable', Rule::in(array_keys(self::OUTCOMES))],
            'previous_standing' => ['nullable', Rule::in(['alternative', 'superseded'])],
            'public_note' => 'nullable|string|max:2000',
            // the transliteration that goes with a title (step 14.286)
            'pair_value' => 'nullable|string|max:600',
            // a subject or a language the site lacks is made, not refused (step 14.682)
            'create_terms' => 'nullable|boolean',
            // a name with a form in each language: which of them change, and the other language's final value
            'forms' => ['nullable', Rule::in(['own', 'both'])],
            'other_value' => 'nullable|string|max:20000',
            // the entries whose printed text is taken again at the corrected place (step 13.6)
            'retext' => 'nullable|array',
            'retext.*' => 'integer',
        ]);

        // Older forms send only the category: a scholarly correction is adopted, the others are edits
        $outcome = $promoting ? 'adopt' : ($validated['outcome'] ?? match ($validated['revision_category'] ?? null) {
            'ocr_fix', 'parser_fix' => $validated['revision_category'],
            default => 'adopt',
        });
        $standing = self::OUTCOMES[$outcome];
        $publicNote = trim($validated['public_note'] ?? '') ?: null;

        $previous = $field && $target && $standing === 'adopted'
            ? FieldSuggestion::adoptedFor($suggestion->suggestable_type, $suggestion->suggestable_id, $suggestion->field_name)->whereKeyNot($suggestion->id)
                // a name's reading in one language does not stand against its reading in another (step 14.658)
                ->when(LocalForms::isName($target, $field) || LocalForms::isTranslation($target, $field), fn ($q) => $suggestion->locale ? $q->where('locale', $suggestion->locale) : $q->whereNull('locale'))
                ->first()
            : null;
        if ($previous && empty($validated['previous_standing'])) {
            return back()->withInput()->withErrors(['previous_standing' => 'وضعیت مقدار منتخب پیشین را تعیین کنید: «قول دیگر» یا «منسوخ».']);
        }
        if ($field && ($standing === 'alternative' || $previous) && ! $publicNote) {
            return back()->withInput()->withErrors(['public_note' => $standing === 'alternative'
                ? 'برای «قول دیگر» یادداشت عمومی بنویسید: چرا این قول ترجیح داده نشد.'
                : 'یادداشت عمومی بنویسید: چرا این قول بر مقدار منتخب پیشین ترجیح داده شد.']);
        }

        try {
            DB::transaction(function () use ($suggestion, $validated, $request, $field, $target, $applier, $standing, $publicNote, $previous, $promoting) {
                $result = ['old' => [], 'new' => [], 'resolution' => ['applied' => false]];
                // A rollback returns a promoted alternative to its old standing, not to the queue
                $logExtra = $promoting ? ['promoted' => true] : [];
                $appliedValue = $field && ($validated['person_action'] ?? null) !== 'clear' ? (trim(str_replace(["\r\n", "\r"], "\n", (string) ($validated['applied_value'] ?? ''))) ?: null) : null;

                // General reports and retired fields are handled by hand; approving only records the decision.
                // An alternative reading is kept with its evidence and leaves the record as it is.
                // A name with a form in each language (steps 14.657, 14.658): the suggestion's own form, and the other
                // language's when the reviewer chose both
                // A suggestion written against a translation that the page no longer shows (the text changed since, or
                // translations were turned off) would put its Arabic in the text itself: it is not approved (step 14.669)
                $norm = fn ($text) => trim(str_replace(["\r\n", "\r"], "\n", (string) $text));
                if ($field && $target && $standing !== 'alternative' && $suggestion->locale && $suggestion->locale !== config('locales.default')
                    && LocalForms::isTranslation($target, $field) && ! LocalForms::applies($target, $field, $suggestion->locale)
                    && $norm($suggestion->current_value) !== $norm(SuggestionRegistry::currentValue($target, $field))) {
                    throw new \InvalidArgumentException('این پیشنهاد دربارۀ ترجمه‌ای نوشته شده که دیگر در صفحه نیست (متن فارسی پس از آن عوض شده یا نمایش ترجمه خاموش است). آن را رد کنید یا متن را با ویرایش مستقیم اصلاح کنید.');
                }
                $before = $field && $target ? LocalForms::snapshot($target) : [];
                $forms = $field && $target && $standing !== 'alternative'
                    ? LocalForms::approve($applier, $target, $field, $suggestion->locale, $appliedValue, $validated, auth()->id()) : null;
                if ($forms) {
                    $result = $forms;
                    $result['resolution']['applied'] = true;
                    $renamed = $result['resolution']['field_name'] ?? null;
                    unset($result['resolution']['field_name']);
                    if ($renamed !== null && $renamed !== $suggestion->field_name) {
                        $result['resolution']['field_was'] = $suggestion->field_name;
                        $suggestion->field_name = $renamed;
                    }
                    if ($previous) {
                        $logExtra['demoted'] = ['id' => $previous->id, 'standing' => 'adopted'];
                        $previous->update(['standing' => $validated['previous_standing'], 'superseded_by' => $suggestion->id]);
                    }
                } elseif ($field && $target && $standing !== 'alternative') {
                    $result = $applier->apply($target, $field, $validated);
                    $result['resolution']['applied'] = true;
                    // another title keeps the suggestion under its own field, whatever it was called before (step 14.286)
                    $renamed = $result['resolution']['field_name'] ?? null;
                    unset($result['resolution']['field_name']);
                    if ($renamed !== null && $renamed !== $suggestion->field_name) {
                        $result['resolution']['field_was'] = $suggestion->field_name;
                        $suggestion->field_name = $renamed;
                    }
                    if (isset($field['pair']) && array_key_exists('pair_value', $validated)) {
                        $result['resolution']['pair'] = trim((string) $validated['pair_value']);
                    }
                    // An emptied value clears the field; without the mark the reading would fall back to the suggested text
                    if ($appliedValue === null) {
                        $result['resolution']['cleared'] = true;
                    }
                    if ($retexts = self::retext($target->fresh(), $field, $validated['retext'] ?? [])) {
                        $result['old']['retexts'] = $retexts;
                        $result['new']['retexts'] = array_column($retexts, 'id');
                    }

                    if ($previous) {
                        $logExtra['demoted'] = ['id' => $previous->id, 'standing' => 'adopted'];
                        $previous->update(['standing' => $validated['previous_standing'], 'superseded_by' => $suggestion->id]);
                    }
                    // A typo fixed in an adopted reading's value is fixed in the reading too
                    if ($standing === 'edit') {
                        $logExtra += self::editAdoptedReading($suggestion->suggestable_type, $suggestion->suggestable_id, $suggestion->field_name, $appliedValue);
                    }

                }

                // the Arabic names a change of the Persian one rewrote are part of it, and go back with it
                if ($before && $target && ! empty($result['resolution']['applied'])) {
                    $result = LocalForms::withSnapshot($result, $target->fresh() ?? $target, $before);
                }

                AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => $suggestion->suggestable_type,
                    'auditable_id' => $suggestion->suggestable_id,
                    'action' => 'verify',
                    'old_values' => $result['old'] ?: null,
                    'new_values' => ($result['new'] ?: []) + $logExtra + ['suggestion_id' => $suggestion->id],
                    'ip_address' => $request->ip(),
                ]);

                $suggestion->update([
                    'status' => 'approved',
                    'standing' => $field ? $standing : null,
                    'applied_value' => $appliedValue,
                    'superseded_by' => null,
                    // Promoting an alternative keeps its earlier notes unless the reviewer writes new ones
                    'admin_notes' => ($validated['admin_notes'] ?? null) ?: ($suggestion->standing ? $suggestion->admin_notes : null),
                    'public_note' => $publicNote ?? ($suggestion->standing ? $suggestion->public_note : null),
                    'resolution' => $result['resolution'],
                    'reviewed_by' => auth()->id(),
                    'reviewed_at' => now(),
                ]);

                // An answer of «تصحیح جمعی» decides its item: the other opinions on it are settled with it (backlog item 80)
                if ($suggestion->review_queue && $standing !== 'alternative') {
                    CollectiveReview::settle($suggestion->review_queue, (int) $suggestion->review_item_id, (string) $suggestion->review_answer, $request->user(), $suggestion->id);
                }
            });
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['applied_value' => $e->getMessage()]);
        }

        $message = match (true) {
            ! $field => "پیشنهاد #{$suggestion->id} به‌عنوان «رسیدگی‌شده» ثبت شد. تغییرات لازم را دستی اعمال کنید.",
            $standing === 'alternative' => "پیشنهاد #{$suggestion->id} به‌عنوان «قول دیگر» با مستندش ثبت شد. مقدار رکورد تغییر نکرد.",
            $standing === 'edit' => "ویرایش #{$suggestion->id} در شناسنامۀ رکورد اعمال شد.",
            default => "پیشنهاد اصلاحی #{$suggestion->id} به‌عنوان مقدار منتخب تأیید و در شناسنامۀ رکورد اعمال شد.",
        };

        SuggestionNotifier::reviewed($suggestion->fresh());
        if ($previous) {
            SuggestionNotifier::reviewed($previous->fresh(), 'demoted');
        }
        // the sources' text marked with the correction, in place of the field's earlier one (step 14.762)
        \App\Suggestions\TextMarks::sync($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')->with('success', $message);
    }

    /**
     * Approving a relational suggestion runs a structural tool (merge, split, removal...), and reopening it undoes
     * that tool, so both need the tool's permission of the access matrix besides suggestions.review.
     */
    private function authorizeTool(Request $request, FieldSuggestion $suggestion): void
    {
        $permission = Permissions::FOR_APPLY[$suggestion->relationDefinition()['apply'] ?? ''] ?? null;
        abort_if($permission && ! $request->user()->can($permission), 403, '«' . Permissions::label((string) $permission) . '» برای نقش شما مجاز نیست.');
    }

    /**
     * Moves or merges the records a relational suggestion names. Person duplicates go through
     * the people merge tool instead (see PersonController::merge), which closes the suggestion.
     */
    private function approveRelation(Request $request, FieldSuggestion $suggestion, RecordMerger $merger)
    {
        $validated = $request->validate([
            'keep' => 'nullable|in:target,source',
            'fields' => 'nullable|array',
            'keep_place' => 'nullable|boolean',
            'place_note' => 'nullable|string|max:500',
            'admin_notes' => 'nullable|string|max:1000',
            'public_note' => 'nullable|string|max:2000',
        ]);

        $relation = $suggestion->relationDefinition();
        $record = $suggestion->suggestable;
        if ($relation && in_array($relation['apply'] ?? null, ['contributor_set', 'contributor_add', 'alias', 'person_role', 'record_relation', 'remove_relation', 'remove_text_relation', 'text_relation', 'source_link'], true)) {
            return $this->approveContributor($request, $suggestion, $relation, $record);
        }
        if ($relation && ($relation['apply'] ?? null) === 'person_period') {
            return $this->approvePersonPeriod($request, $suggestion, $relation, $record);
        }
        if ($relation && ($relation['apply'] ?? null) === 'person_period_fix') {
            return $this->approvePeriodFix($request, $suggestion, $relation, $record);
        }
        if ($relation && ($relation['apply'] ?? null) === 'relocate') {
            return $this->approveRelocation($request, $suggestion, $relation, $record);
        }
        if ($relation && ($relation['apply'] ?? null) === 'volume_cataloger') {
            return $this->approveVolumeCataloger($request, $suggestion, $relation, $record);
        }
        if ($relation && in_array($relation['apply'] ?? null, ['merge_library', 'rename_library'], true)) {
            return $this->approveLibrary($request, $suggestion, $relation, $record);
        }
        if ($relation && ($relation['apply'] ?? null) === 'remove') {
            return $this->approveRemoval($request, $suggestion, $relation, $record);
        }
        if ($relation && ($relation['apply'] ?? null) === 'split') {
            return $this->approveSplit($request, $suggestion, $relation, $record);
        }
        $other = $suggestion->relationTarget();
        if (! $relation || ! $record || ! $other) {
            return back()->withErrors(['applied_value' => 'یکی از دو رکورد این پیشنهاد دیگر وجود ندارد.']);
        }
        abort_if($relation['target'] === 'person', 422, 'ادغام اشخاص از ابزار ادغام اشخاص انجام می‌شود.');

        try {
            DB::transaction(function () use ($suggestion, $relation, $record, $other, $merger, $validated, $request) {
                if ($relation['key'] === 'move_to_work') {
                    $result = $merger->moveManuscript($record, $other);
                    $log = ['action' => 'verify', 'type' => $record::class, 'id' => $record->id, 'old' => $result['old'], 'new' => $result['new']];
                    // The earlier work too, for the public history of both works (backlog items 39 and 63)
                    $resolution = ['applied' => true] + $result['new'] + ['from_work_id' => $result['old']['work_id']];
                } else {
                    // The reviewer may keep either record; by default the one the suggestion points at
                    [$source, $kept] = ($validated['keep'] ?? 'target') === 'source' ? [$other, $record] : [$record, $other];
                    // The comparison table of each direction posts its own choices (backlog item 46)
                    $fields = (array) $request->input('fields.' . ($validated['keep'] ?? 'target'), []);
                    // One copy described in two catalogues, under the library it left and the one it is in now (step
                    // 14.713): the removed record's place stays on the kept one as a former location
                    // The suggestion says so (payload keep_place), or the reviewer does at the approval (step 14.910)
                    $former = null;
                    $keepPlace = array_key_exists('keep_place', $validated) && $validated['keep_place'] !== null
                        ? (bool) $validated['keep_place'] : ! empty($suggestion->payload['keep_place']);
                    if ($source instanceof Manuscript && $keepPlace && $source->is($record)
                        && (int) $source->library_id !== (int) $kept->library_id) {
                        $former = \App\Support\FormerLocation::of($source, trim((string) ($validated['place_note'] ?? '')) ?: ($suggestion->payload['place_note'] ?? null));
                        \App\Support\FormerLocation::add($kept, $former);
                        $kept->save();
                    }
                    $result = $source instanceof Manuscript ? $merger->mergeManuscript($source, $kept, $fields) : $merger->mergeWork($source, $kept, $fields);
                    $log = [
                        'action' => 'merge', 'type' => $kept::class, 'id' => $kept->id,
                        'old' => ['source_id' => $source->id] + $result,
                        'new' => ['target_id' => $kept->id] + ($former ? ['former_location' => $former] : []),
                    ];
                    $resolution = ['applied' => true, 'kept_id' => $kept->id, 'removed_id' => $source->id];
                }

                AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => $log['type'],
                    'auditable_id' => $log['id'],
                    'action' => $log['action'],
                    'old_values' => $log['old'],
                    'new_values' => $log['new'] + ['suggestion_id' => $suggestion->id],
                    'ip_address' => $request->ip(),
                ]);

                $suggestion->update([
                    'status' => 'approved',
                    'admin_notes' => $validated['admin_notes'] ?? null,
                    'public_note' => trim($validated['public_note'] ?? '') ?: null,
                    'resolution' => $resolution,
                    'reviewed_by' => auth()->id(),
                    'reviewed_at' => now(),
                ]);
            });
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['applied_value' => $e->getMessage()]);
        }

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')
            ->with('success', "پیشنهاد #{$suggestion->id} ({$relation['action']}) تأیید و اعمال شد.");
    }

    /** People whose name matches the suggested scribe/author, best match first. */
    private function personCandidates(string $name)
    {
        try {
            return Person::search($name)->take(8)->get();
        } catch (\Throwable) {
            return Person::where('name', 'like', '%' . $name . '%')->orderByDesc('manuscripts_count')->limit(8)->get();
        }
    }

    /**
     * Takes the printed text of each ticked entry of the record again at its corrected place (step 13.6): an address's
     * entry at its new page, a copy's entries for its new shelfmark. Returns each entry's earlier columns.
     */
    private static function retext($record, array $field, array $ids): array
    {
        $old = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $entry = \App\Models\SourceEntry::where('citable_type', $record::class)->where('citable_id', $record->id)->find($id);
            $page = $entry && ($field['entry_id'] ?? null) === $entry->id ? $entry->page_start : null;
            if ($entry && ($columns = \App\Sources\TextRefresh::apply($entry, $page, $record->shelfmark ?? null))) {
                $old[] = $columns;
            }
        }

        return $old;
    }

    /**
     * Keeps an adopted reading's value in step with a typo fix to the same field.
     * Returns what the audit log needs to undo it.
     */
    public static function editAdoptedReading(string $type, int $id, string $field, ?string $value): array
    {
        $adopted = FieldSuggestion::adoptedFor($type, $id, $field)->first();
        if (! $adopted || $adopted->applied_value === $value) {
            return [];
        }
        $before = $adopted->applied_value;
        $adopted->update(['applied_value' => $value]);

        return ['edited_reading' => ['id' => $adopted->id, 'applied_value' => $before]];
    }

    /**
     * A reviewer's own typo fix from the record page: applied at once, logged for rollback,
     * and not a suggestion or a reading.
     */
    public function directEdit(Request $request, SuggestionApplier $applier)
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(SuggestionRegistry::TYPES))],
            'id' => 'required|integer',
            'field_name' => 'required|string|max:100',
            'suggested_value' => 'nullable|string|max:20000',
            'person_id' => 'nullable|integer|exists:people,id',
            'pair_value' => 'nullable|string|max:600',
            // the language of the page the edit is made on: the panel's own addresses have none
            'locale' => ['nullable', Rule::in(array_keys(\App\Support\Locales::active()))],
        ]);
        $locale = $validated['locale'] ?? null;

        $record = SuggestionRegistry::modelClass($validated['type'])::find($validated['id']);
        $field = $record ? SuggestionRegistry::fieldOf($record, $validated['field_name']) : null;
        if (! $record || ! $field) {
            throw ValidationException::withMessages(['field_name' => 'رکورد یا فیلد پیدا نشد.']);
        }

        $value = trim(str_replace(["\r\n", "\r"], "\n", (string) ($validated['suggested_value'] ?? ''))) ?: null;
        $input = ['applied_value' => $value] + ($request->has('pair_value') ? ['pair_value' => $validated['pair_value'] ?? null] : []);
        if ($field['input'] === 'hijri_date') {
            $input['hijri_year'] = HijriYear::parse($value);
        }
        // a name the reviewer chose as new in the list's picker is made (step 14.682); a typed one the site lacks is refused,
        // and so is one written on a page of another language, which the Persian list would keep in Arabic
        if (! empty($field['terms']) && $request->boolean('create_terms') && in_array($locale, [null, config('locales.default')], true)) {
            $input['create_terms'] = true;
        }
        if ($field['input'] === 'person') {
            // A picked person is linked; otherwise only the name text changes and the link stays
            $input += ! empty($validated['person_id']) ? ['person_action' => 'link', 'person_id' => $validated['person_id']] : ['person_action' => 'text'];
        }

        $log = null;
        try {
            DB::transaction(function () use ($record, $field, $input, $value, $applier, $request, $locale, &$log) {
                // on a page of another language, a name's form in that language is what is edited (step 14.657)
                $local = LocalForms::applies($record, $field, $locale);
                $result = $local ? LocalForms::write($record, $field, $locale, $value, auth()->id()) : $applier->apply($record, $field, $input);
                $extra = $local ? [] : self::editAdoptedReading($record::class, $record->id, $field['name'], $value);
                $log = AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => $record::class,
                    'auditable_id' => $record->id,
                    'action' => 'verify',
                    'old_values' => $result['old'] ?: null,
                    'new_values' => ($result['new'] ?: []) + $extra + ['direct_edit' => true],
                    'ip_address' => $request->ip(),
                ]);
            });
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['suggested_value' => $e->getMessage()]);
        }

        // The edit mode of the record page (backlog item 67) puts the new value in place and offers to take the edit back
        $fresh = $record->fresh();
        $after = $fresh ? SuggestionRegistry::fieldOf($fresh, $field['name']) : null;

        return response()->json([
            'message' => 'ویرایش اعمال شد.',
            // nothing changed: no log to take back
            'log_id' => $log && $log->old_values ? $log->id : null,
            'field' => $after ? self::editState($fresh, $after, $locale) : null,
        ]);
    }

    /**
     * A documented correction from the record page's edit mode (backlog item 67, phase 2): filed as a field suggestion
     * in the reviewer's name, with its source, and adopted at once through approve(), so it is a reading of the
     * public history («ویراستار فهارس», see Contributions) and the earlier adopted reading steps back as approve()
     * has it. Undoing it leaves the row «undone», as with the structural tools (StructureController).
     */
    public function directReading(Request $request, SuggestionApplier $applier)
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(SuggestionRegistry::TYPES))],
            'id' => 'required|integer',
            'field_name' => 'required|string|max:100',
            'suggested_value' => 'nullable|string|max:20000',
            'person_id' => 'nullable|integer|exists:people,id',
            'pair_value' => 'nullable|string|max:600',
            'rationale_citation' => 'required|string|max:2000',
            'public_note' => 'nullable|string|max:2000',
            'previous_standing' => ['nullable', Rule::in(['alternative', 'superseded'])],
            'locale' => ['nullable', Rule::in(array_keys(\App\Support\Locales::active()))],
        ], ['rationale_citation.required' => 'مأخذ این اصلاح را بنویسید.']);
        $locale = ($validated['locale'] ?? null) === config('locales.default') ? null : ($validated['locale'] ?? null);

        $record = SuggestionRegistry::modelClass($validated['type'])::find($validated['id']);
        $field = $record ? SuggestionRegistry::fieldOf($record, $validated['field_name']) : null;
        if (! $record || ! $field) {
            throw ValidationException::withMessages(['field_name' => 'رکورد یا فیلد پیدا نشد.']);
        }
        $value = trim(str_replace(["\r\n", "\r"], "\n", (string) ($validated['suggested_value'] ?? ''))) ?: null;

        $user = $request->user();
        $suggestion = FieldSuggestion::create([
            'suggestable_type' => $record::class,
            'suggestable_id' => $record->id,
            'kind' => 'field',
            'locale' => $locale,
            'field_name' => $field['name'],
            'current_value' => LocalForms::applies($record, $field, $locale) ? LocalForms::current($record, $field, $locale) : SuggestionRegistry::currentValue($record, $field),
            'suggested_value' => $value ?? '',
            'rationale_citation' => trim($validated['rationale_citation']),
            'payload' => ['direct' => true] + ($request->has('pair_value') ? ['pair' => trim((string) ($validated['pair_value'] ?? ''))] : [])
                + (LocalForms::applies($record, $field, $locale) ? ['other_current' => (string) SuggestionRegistry::currentValue($record, $field)] : []),
            'user_id' => $user->id,
            'guest_name' => $user->name,
            'guest_email' => $user->email,
            'notify_submitter' => false,
            'status' => 'pending',
        ]);

        // What the reviewer's approval form would send: the value as it stands, adopted
        $request->merge(['applied_value' => $value, 'outcome' => 'adopt', 'previous_standing' => $validated['previous_standing'] ?? 'superseded']
            + ($field['input'] === 'hijri_date' ? ['hijri_year' => HijriYear::parse($value)] : [])
            + (! empty($field['terms']) && $request->boolean('create_terms') && in_array($validated['locale'] ?? null, [null, config('locales.default')], true) ? ['create_terms' => true] : [])
            + ($field['input'] === 'person' ? (! empty($validated['person_id']) ? ['person_action' => 'link', 'person_id' => $validated['person_id']] : ['person_action' => 'text']) : []));
        try {
            $this->approve($request, $suggestion, $applier);
        } catch (\Throwable $e) {
            $suggestion->delete();
            throw $e;
        }
        if ($suggestion->fresh()?->status !== 'approved') {
            // approve() refused, e.g. the value cannot be applied or the earlier reading needs a public note
            $errors = session()->pull('errors');
            $suggestion->delete();
            throw ValidationException::withMessages($errors ? collect($errors->getBag('default')->messages())->mapWithKeys(fn ($m, $k) => [$k === 'applied_value' ? 'suggested_value' : $k => $m])->all() : ['form' => 'ثبت انجام نشد.']);
        }
        $log = AuditLog::activeForSuggestion($suggestion->id);
        $log?->update(['new_values' => $log->new_values + ['direct' => true]]);

        $fresh = $record->fresh();
        $after = $fresh ? SuggestionRegistry::fieldOf($fresh, $field['name']) : null;
        session()->forget('success');

        return response()->json([
            'message' => 'اصلاح با مأخذش ثبت شد.',
            'log_id' => $log?->id,
            'field' => $after ? self::editState($fresh, $after, $locale) + ['adopted' => true] : null,
        ]);
    }

    /** What the record page's form starts from for a field: its value now, as <x-suggest.desk> gives it. */
    public static function editState(Model $record, array $field, ?string $locale = null): array
    {
        $current = LocalForms::applies($record, $field, $locale) ? LocalForms::current($record, $field, $locale) : SuggestionRegistry::currentValue($record, $field);

        return [
            'current' => $current,
            // Start the edit from the stored text, never from display stand-ins like «بی‌تاریخ»
            'prefill' => $field['input'] === 'boolean' || (! empty($field['bit_column']) && $record->{$field['name']} === null) ? '' : ($current ?? ''),
            'pair' => isset($field['pair']) ? SuggestionRegistry::pairCurrent($record, $field) : null,
        ];
    }

    /**
     * Takes back one's own direct edit from the record page's edit mode (backlog item 67): within a quarter of an
     * hour, and only while no later change touched the same fields. Older edits are undone from the audit log.
     */
    public function undoDirectEdit(Request $request, AuditLog $log, AuditLogController $audit)
    {
        // a typo fix, or a documented correction filed and adopted at once (directReading), with the permission to make it;
        // or a column outside the registry, with the permission of its section (InlineEditController, step 14.459)
        $direct = ! empty($log->new_values['direct_edit']) || (! empty($log->new_values['direct']) && ! empty($log->new_values['suggestion_id']));
        $target = \App\Support\EditMode::targetOf($log->auditable_type);
        $allowed = match ($log->action) {
            'verify' => $direct && $request->user()->can('suggestions.direct_edit'),
            'update' => $target && $request->user()->can(\App\Support\EditMode::TARGETS[$target][1]),
            default => false,
        };
        abort_unless($log->user_id === auth()->id() && $allowed, 403);
        if ($log->created_at->lt(now()->subMinutes(self::UNDO_MINUTES))) {
            return response()->json(['message' => 'زمان بازگردانی گذشته است؛ از لاگ ممیزی بازگردانید.'], 422);
        }
        try {
            DB::transaction(fn () => $audit->undo($log, $request));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        // a subject's name, back in the search documents of its works
        if ($log->auditable_type === \App\Models\Subject::class && isset($log->new_values['name']) && ($subject = \App\Models\Subject::find($log->auditable_id))) {
            \App\Jobs\ReindexWorks::dispatch($subject->works()->pluck('works.id')->all());
        }

        return response()->json(['message' => 'ویرایش بازگردانده شد.']);
    }

    /**
     * Publishes a research note, or saves a reviewer's edit of a published one. The reviewer may
     * correct the fields and drop uploaded images; the submitter's first version is kept in resolution.
     */
    public function saveNote(Request $request, FieldSuggestion $suggestion)
    {
        abort_unless($suggestion->kind === 'note' && in_array($suggestion->status, ['pending', 'approved', 'withdrawn'], true), 404);
        $this->guardRevision($request, $suggestion);
        $validated = $request->validate([
            'note' => 'nullable|array',
            'remove_files' => 'nullable|array',
            'public_note' => 'nullable|string|max:2000',
            'admin_notes' => 'nullable|string|max:1000',
        ]);

        $payload = $suggestion->payload ?? [];
        $remove = array_map('intval', (array) ($validated['remove_files'] ?? []));
        $kept = [];
        foreach ($payload['files'] ?? [] as $i => $path) {
            if (in_array($i, $remove, true)) {
                Storage::disk('public')->delete($path);
            } else {
                $kept[] = $path;
            }
        }

        try {
            $values = NoteTypes::clean($suggestion->field_name, (array) ($validated['note'] ?? []), (bool) $kept);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        $firstReview = $suggestion->status === 'pending';
        $resolution = $suggestion->resolution ?? [];
        $resolution['original_payload'] ??= $payload;
        $suggestion->update([
            'payload' => $values + ($kept ? ['files' => $kept] : []),
            'suggested_value' => NoteTypes::summary($suggestion->field_name, $values),
            'status' => 'approved',
            'resolution' => $resolution,
            'public_note' => trim($validated['public_note'] ?? '') ?: null,
            'admin_notes' => ($validated['admin_notes'] ?? null) ?: $suggestion->admin_notes,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => $firstReview ? now() : ($suggestion->reviewed_at ?? now()),
        ]);

        if ($firstReview) {
            SuggestionNotifier::reviewed($suggestion->fresh());
        }

        return redirect()->route('admin.suggestions.show', $suggestion)
            ->with('success', $firstReview ? "یادداشت #{$suggestion->id} تأیید و در صفحۀ رکورد منتشر شد." : "ویرایش یادداشت #{$suggestion->id} ذخیره شد.");
    }

    /**
     * The reviewer's own evidence, saved without a decision (step 14.242): the notes of a suggestion in any state,
     * so writing one no longer takes a conversion. Before the decision the submitter does not see the public note;
     * the approve and reject forms start from what was saved here.
     */
    public function saveReviewerNote(Request $request, FieldSuggestion $suggestion)
    {
        abort_if(in_array($suggestion->kind, ['note', 'feedback'], true), 404);
        $validated = $request->validate(['public_note' => 'nullable|string|max:2000', 'admin_notes' => 'nullable|string|max:1000']);
        $publicNote = trim($validated['public_note'] ?? '') ?: null;
        // An «قول دیگر» is shown on the public page with the reason it was not preferred
        if ($suggestion->status === 'approved' && $suggestion->standing === 'alternative' && ! $publicNote) {
            return back()->withInput()->withErrors(['public_note' => 'یادداشت عمومی «قول دیگر» را نمی‌توان خالی کرد.']);
        }
        $suggestion->update(['public_note' => $publicNote, 'admin_notes' => trim($validated['admin_notes'] ?? '') ?: null]);

        return redirect()->route('admin.suggestions.show', $suggestion)->with('success', "یادداشت‌های پیشنهاد #{$suggestion->id} ذخیره شد.");
    }

    /** Site feedback handled: the reviewer's public note is the answer the sender receives. */
    public function resolveFeedback(Request $request, FieldSuggestion $suggestion)
    {
        abort_unless($suggestion->kind === 'feedback' && $suggestion->status === 'pending', 404);
        $this->guardRevision($request, $suggestion);
        $validated = $request->validate(['public_note' => 'nullable|string|max:2000', 'admin_notes' => 'nullable|string|max:1000']);
        $suggestion->update([
            'status' => 'approved',
            'public_note' => trim($validated['public_note'] ?? '') ?: null,
            'admin_notes' => $validated['admin_notes'] ?? null,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);
        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index', ['type' => 'feedback'])->with('success', "بازخورد #{$suggestion->id} «رسیدگی‌شده» ثبت شد.");
    }

    /** Takes a published note off the record page (e.g. its link broke); it can be published again. */
    public function withdrawNote(Request $request, FieldSuggestion $suggestion)
    {
        abort_unless($suggestion->kind === 'note' && $suggestion->status === 'approved', 404);
        $validated = $request->validate(['admin_notes' => 'nullable|string|max:1000']);
        $suggestion->update(['status' => 'withdrawn', 'admin_notes' => ($validated['admin_notes'] ?? null) ?: $suggestion->admin_notes]);

        return redirect()->route('admin.suggestions.show', $suggestion)->with('success', "یادداشت #{$suggestion->id} از صفحۀ رکورد برداشته شد.");
    }

    /**
     * A period of a person's life a member suggested (item 139, step 14.219): the reviewer enters the place and the
     * years in the period's own form, and the period is made as on the person's page. Logged as "verify".
     */
    private function approvePersonPeriod(Request $request, FieldSuggestion $suggestion, array $relation, $record)
    {
        if (! $record instanceof \App\Models\Person) {
            return back()->withErrors(['applied_value' => 'شخص این پیشنهاد دیگر وجود ندارد.']);
        }
        $notes = $request->validate(['public_note' => 'nullable|string|max:2000', 'admin_notes' => 'nullable|string|max:1000']);
        $columns = PersonPeriodController::columns($request);
        DB::transaction(function () use ($suggestion, $record, $columns, $notes, $request) {
            $period = $record->periods()->create($columns + ['created_by' => auth()->id()]);
            AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => $record::class,
                'auditable_id' => $record->id,
                'action' => 'verify',
                'old_values' => null,
                'new_values' => ['person_period' => $period->toArray(), 'person_period_change' => 'create', 'suggestion_id' => $suggestion->id],
                'ip_address' => $request->ip(),
            ]);
            $suggestion->update([
                'status' => 'approved',
                'admin_notes' => $notes['admin_notes'] ?? null,
                'public_note' => trim($notes['public_note'] ?? '') ?: null,
                'resolution' => ['applied' => true, 'person_period_id' => $period->id, 'text' => trim($period->kind_label . ' ' . ($period->place_name ?? '') . ' ' . $period->date_text)],
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]);
        });

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')->with('success', "پیشنهاد #{$suggestion->id} ({$relation['action']}) تأیید و اعمال شد.");
    }

    /**
     * A wrong period of a person's life (step 14.689): the reviewer saves the period's form, corrected, or removes the
     * period. The row before goes into the log whole, so the audit log puts it back.
     */
    private function approvePeriodFix(Request $request, FieldSuggestion $suggestion, array $relation, $record)
    {
        $period = $record instanceof \App\Models\Person ? $record->periods()->find($suggestion->payload['row_id'] ?? 0) : null;
        if (! $period) {
            return back()->withErrors(['applied_value' => 'این دوره دیگر وجود ندارد؛ پیشنهاد را رد یا بایگانی کنید.']);
        }
        $notes = $request->validate(['public_note' => 'nullable|string|max:2000', 'admin_notes' => 'nullable|string|max:1000', 'period_action' => 'nullable|in:update,delete']);
        $delete = ($notes['period_action'] ?? 'update') === 'delete';
        $columns = $delete ? [] : PersonPeriodController::columns($request);
        DB::transaction(function () use ($suggestion, $record, $period, $columns, $delete, $notes, $request) {
            $old = $period->getRawOriginal();
            $text = trim($period->kind_label . ' ' . ($period->place_name ?? '') . ' ' . $period->date_text);
            if ($delete) {
                $period->delete();
            } else {
                $period->update($columns);
            }
            AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => $record::class,
                'auditable_id' => $record->id,
                'action' => 'verify',
                'old_values' => ['person_period' => $old],
                'new_values' => ['person_period' => $delete ? null : $period->fresh()->getRawOriginal(), 'person_period_change' => $delete ? 'delete' : 'update', 'suggestion_id' => $suggestion->id],
                'ip_address' => $request->ip(),
            ]);
            $suggestion->update([
                'status' => 'approved',
                'admin_notes' => $notes['admin_notes'] ?? null,
                'public_note' => trim($notes['public_note'] ?? '') ?: null,
                'resolution' => ['applied' => true, 'person_period_id' => $period->id, 'removed' => $delete, 'text' => $text],
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]);
        });

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')->with('success', "پیشنهاد #{$suggestion->id} ({$relation['action']}) تأیید و اعمال شد.");
    }

    /**
     * Who copied a manuscript or wrote a work, and another name of a person (see ContributorRelations).
     * Logged as "verify" so the audit log can undo it.
     */
    private function approveContributor(Request $request, FieldSuggestion $suggestion, array $relation, $record)
    {
        $validated = $request->validate([
            'contributor_note' => 'nullable|string|max:500',
            'alias' => 'nullable|string|max:600',
            'role' => 'nullable|string|max:30',
            'role_link' => 'nullable|in:target,manual,name',
            'role_person_id' => 'nullable|integer',
            'role_name' => 'nullable|string|max:600',
            'role_row_id' => 'nullable|integer',
            'relation_ids' => 'nullable|array',
            'relation_ids.*' => 'integer',
            'certainty' => 'nullable|in:' . implode(',', array_keys(\App\Models\WorkPerson::CERTAINTIES)),
            'public_note' => 'nullable|string|max:2000',
            'admin_notes' => 'nullable|string|max:1000',
        ]);
        $person = $suggestion->relationTarget();
        if (! $record || ($relation['target'] && empty($relation['target_optional']) && ! $person)) {
            return back()->withErrors(['applied_value' => 'یکی از دو رکورد این پیشنهاد دیگر وجود ندارد.']);
        }

        $relations = app(\App\Suggestions\ContributorRelations::class);
        try {
            DB::transaction(function () use ($suggestion, $relation, $record, $person, $relations, $validated, $request) {
                $result = match ($relation['apply']) {
                    'contributor_set' => $relations->set($record, $person),
                    'contributor_add' => $relations->add($record, $person, trim($validated['contributor_note'] ?? '') ?: null),
                    'alias' => $relations->alias($record, (string) ($validated['alias'] ?? $suggestion->suggested_value)),
                    'record_relation' => app(\App\Suggestions\RecordRelations::class)->add(
                        $record, $person, (string) ($validated['role'] ?? $suggestion->payload['role'] ?? ''),
                        trim($validated['contributor_note'] ?? '') ?: null, $suggestion->id,
                    ),
                    // a source's library or the source it is a printing of (step 14.689)
                    'source_link' => self::sourceLink($record, $relation['column'], $person),
                    // A wrong relation (step 14.689): the rows the reviewer ticked, all of them when the form sent none
                    'remove_text_relation' => app(\App\Suggestions\RecordRelations::class)->removeText($record, (int) ($suggestion->payload['row_id'] ?? 0)),
                    'remove_relation' => app(\App\Suggestions\RecordRelations::class)->remove($record, $person, $validated['relation_ids'] ?? [], $suggestion->id),
                    // The other work has no record (step 14.280): the reviewer may correct its title and author
                    'text_relation' => app(\App\Suggestions\RecordRelations::class)->addText(
                        $record, (string) ($validated['role'] ?? $suggestion->payload['role'] ?? ''),
                        (string) ($validated['alias'] ?? $suggestion->suggested_value),
                        trim($validated['contributor_note'] ?? '') ?: null, $suggestion->id,
                    ),
                    // A removal deletes the row the reviewer picked among the work's people
                    'person_role' => ! empty($relation['remove']) ? $relations->removeRole($record, (int) ($validated['role_row_id'] ?? $suggestion->payload['row_id'] ?? 0)) : $relations->addRole(
                        $record,
                        (string) ($validated['role'] ?? $suggestion->payload['role'] ?? ''),
                        match ($validated['role_link'] ?? ($person ? 'target' : 'name')) {
                            'target' => $person,
                            'manual' => \App\Models\Person::find($validated['role_person_id'] ?? 0) ?? throw new InvalidArgumentException('شخصی با این شناسه پیدا نشد.'),
                            default => null,
                        },
                        $validated['role_name'] ?? $suggestion->payload['name'] ?? null,
                        trim($validated['contributor_note'] ?? '') ?: null,
                        $suggestion->id,
                        ['certainty' => $validated['certainty'] ?? null],
                    ),
                };

                AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => $record::class,
                    'auditable_id' => $record->id,
                    'action' => 'verify',
                    'old_values' => $result['old'] ?: null,
                    'new_values' => $result['new'] + ['suggestion_id' => $suggestion->id],
                    'ip_address' => $request->ip(),
                ]);

                $suggestion->update([
                    'status' => 'approved',
                    'admin_notes' => $validated['admin_notes'] ?? null,
                    'public_note' => trim($validated['public_note'] ?? '') ?: null,
                    'resolution' => ['applied' => true] + $result['resolution'],
                    'reviewed_by' => auth()->id(),
                    'reviewed_at' => now(),
                ]);
            });
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['applied_value' => $e->getMessage()]);
        }

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')
            ->with('success', "پیشنهاد #{$suggestion->id} ({$relation['action']}) تأیید و اعمال شد.");
    }

    /**
     * A source's library_id or edition_of_id set to the record the submitter picked, or emptied when none was picked
     * (step 14.689). The log's old value is the column, which the audit log's rollback puts back.
     *
     * @return array{old: array, new: array, resolution: array}
     */
    private static function sourceLink($record, string $column, ?Model $target): array
    {
        if (! $record instanceof \App\Models\Source || ! in_array($column, ['library_id', 'edition_of_id'], true)) {
            throw new InvalidArgumentException('این پیشنهاد برای منبع است.');
        }
        $value = $target?->getKey();
        if ($column === 'edition_of_id' && $target && ((int) $value === (int) $record->id || (int) $target->edition_of_id === (int) $record->id)) {
            throw new InvalidArgumentException('یک منبع چاپی از خودش یا از چاپ خودش نیست.');
        }
        $before = $record->{$column};
        if ((int) $before === (int) $value && ($before === null) === ($value === null)) {
            throw new InvalidArgumentException('مقدار کنونی همین است؛ تغییری لازم نیست.');
        }
        $record->forceFill([$column => $value])->save();

        return ['old' => [$column => $before], 'new' => [$column => $value], 'resolution' => [$column => $value]];
    }

    /**
     * The copy moved to another library or was renumbered (see ManuscriptLocation). The reviewer picks the
     * library: the suggested one, the current one, another by id, or a new one fahares does not list yet.
     * Logged as "verify" so the audit log can undo it.
     */
    /**
     * A cataloger of the source's volumes (step 14.58): the reviewer picks the volumes (the submitter's, or all), the
     * person (the suggested cataloger, another by id, or a new one by name), the role, and whether the person replaces
     * the volume's people in that role or joins them. See VolumeCatalogers.
     */
    private function approveVolumeCataloger(Request $request, FieldSuggestion $suggestion, array $relation, $record)
    {
        $validated = $request->validate([
            'volume_ids' => 'required_without:part_ids|array',
            'volume_ids.*' => 'integer',
            'part_ids' => 'nullable|array',
            'part_ids.*' => 'integer',
            'cataloger_choice' => 'required|in:target,manual,new',
            'cataloger_id' => 'nullable|integer',
            'cataloger_name' => 'nullable|string|max:255',
            'role' => ['required', Rule::in(array_keys(\App\Suggestions\VolumeCatalogers::ROLES))],
            'mode' => 'required|in:replace,add',
            'public_note' => 'nullable|string|max:2000',
            'admin_notes' => 'nullable|string|max:1000',
        ], ['volume_ids.required_without' => 'دست‌کم یک جلد یا بخش را انتخاب کنید.']);
        if (! $record instanceof \App\Models\Source) {
            return back()->withErrors(['applied_value' => 'این منبع دیگر وجود ندارد.']);
        }

        try {
            DB::transaction(function () use ($suggestion, $record, $validated) {
                $created = null;
                $cataloger = match ($validated['cataloger_choice']) {
                    'target' => $suggestion->relationTarget() ?? throw new InvalidArgumentException('فهرست‌نگار پیشنهادی در فهارس ثبت نشده است؛ شناسۀ او را بنویسید یا فهرست‌نگار تازه بسازید.'),
                    'manual' => \App\Models\Cataloger::find($validated['cataloger_id'] ?? 0) ?? throw new InvalidArgumentException('فهرست‌نگاری با این شناسه پیدا نشد.'),
                    default => $created = \App\Suggestions\VolumeCatalogers::createCataloger((string) ($validated['cataloger_name'] ?? ''), $suggestion->id),
                };
                $result = app(\App\Suggestions\VolumeCatalogers::class)->apply($record, $validated['volume_ids'] ?? [], $cataloger, $validated['role'],
                    $validated['mode'] === 'replace', $suggestion->id, $created ? ['created_cataloger_id' => $created->id] : [], $validated['part_ids'] ?? []);

                $suggestion->update([
                    'status' => 'approved',
                    'admin_notes' => $validated['admin_notes'] ?? null,
                    'public_note' => trim($validated['public_note'] ?? '') ?: null,
                    'resolution' => ['applied' => true, 'cataloger_id' => $cataloger->id, 'role' => $validated['role'], 'mode' => $validated['mode'],
                        'volume_ids' => array_keys($result['new'])] + ($result['new_parts'] ? ['part_ids' => array_keys($result['new_parts'])] : []) + ($created ? ['created_cataloger' => true] : []),
                    'reviewed_by' => auth()->id(),
                    'reviewed_at' => now(),
                ]);
            });
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['applied_value' => $e->getMessage()]);
        }

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')
            ->with('success', "پیشنهاد #{$suggestion->id} ({$relation['action']}) تأیید و اعمال شد.");
    }

    private function approveRelocation(Request $request, FieldSuggestion $suggestion, array $relation, $record)
    {
        $validated = $request->validate([
            'library_choice' => 'required|in:target,keep,manual,new',
            'library_id' => 'nullable|integer',
            'library_name' => 'nullable|string|max:255',
            'library_city' => 'nullable|string|max:255',
            'library_country' => 'nullable|string|max:100',
            'shelfmark' => 'nullable|string|max:255',
            'public_note' => 'nullable|string|max:2000',
            'admin_notes' => 'nullable|string|max:1000',
        ]);
        if (! $record) {
            return back()->withErrors(['applied_value' => 'این نسخه دیگر وجود ندارد.']);
        }

        $location = app(\App\Suggestions\ManuscriptLocation::class);
        try {
            DB::transaction(function () use ($suggestion, $record, $location, $validated, $request) {
                $created = null;
                $library = match ($validated['library_choice']) {
                    'target' => $suggestion->relationTarget() ?? throw new InvalidArgumentException('کتابخانۀ پیشنهادی دیگر وجود ندارد.'),
                    'manual' => \App\Models\Library::find($validated['library_id'] ?? 0) ?? throw new InvalidArgumentException('کتابخانه‌ای با این شناسه پیدا نشد.'),
                    'new' => $created = $location->createLibrary((string) ($validated['library_name'] ?? ''), (string) ($validated['library_city'] ?? ''), $validated['library_country'] ?? null),
                    default => null,
                };
                $result = $location->relocate($record, $library, $validated['shelfmark'] ?? null, $suggestion->id);

                AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => $record::class,
                    'auditable_id' => $record->id,
                    'action' => 'verify',
                    'old_values' => $result['old'],
                    'new_values' => $result['new'] + ['suggestion_id' => $suggestion->id] + ($created ? ['created_library_id' => $created->id] : []),
                    'ip_address' => $request->ip(),
                ]);

                $suggestion->update([
                    'status' => 'approved',
                    'admin_notes' => $validated['admin_notes'] ?? null,
                    'public_note' => trim($validated['public_note'] ?? '') ?: null,
                    'resolution' => ['applied' => true] + $result['resolution'] + ($created ? ['created_library' => true] : []),
                    'reviewed_by' => auth()->id(),
                    'reviewed_at' => now(),
                ]);
            });
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['applied_value' => $e->getMessage()]);
        }

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')
            ->with('success', "پیشنهاد #{$suggestion->id} ({$relation['action']}) تأیید و اعمال شد.");
    }

    /**
     * Two works or people catalogued as one: the reviewer creates the second record and picks what moves
     * to it (see RecordSplitter). Logged as "split" on the original record, so the audit log can undo it.
     */
    private function approveSplit(Request $request, FieldSuggestion $suggestion, array $relation, $record)
    {
        $validated = $request->validate([
            'new_title' => 'nullable|string|max:255',
            'author' => 'nullable|in:same,none,person',
            'author_id' => 'nullable|integer',
            'copy_subjects' => 'nullable|boolean',
            'new_name' => 'nullable|string|max:600',
            'death_year_hijri' => 'nullable|integer|min:1|max:' . HijriYear::MAX,
            'manuscript_ids' => 'nullable|array',
            'manuscript_ids.*' => 'integer',
            'work_ids' => 'nullable|array',
            'work_ids.*' => 'integer',
            'role_ids' => 'nullable|array',
            'role_ids.*' => 'integer',
            'work_role_ids' => 'nullable|array',
            'work_role_ids.*' => 'integer',
            'public_note' => 'nullable|string|max:2000',
            'admin_notes' => 'nullable|string|max:1000',
        ]);
        if (! $record) {
            return back()->withErrors(['applied_value' => 'این رکورد دیگر وجود ندارد.']);
        }

        $splitter = app(\App\Suggestions\RecordSplitter::class);
        try {
            DB::transaction(function () use ($suggestion, $record, $splitter, $validated, $request) {
                $result = $record instanceof \App\Models\Work
                    ? $splitter->splitWork($record, ['title' => $validated['new_title'] ?? '', 'author' => $validated['author'] ?? 'same', 'author_id' => $validated['author_id'] ?? null, 'copy_subjects' => $request->boolean('copy_subjects')], $validated['manuscript_ids'] ?? [])
                    : $splitter->splitPerson($record, ['name' => $validated['new_name'] ?? '', 'death_year_hijri' => $validated['death_year_hijri'] ?? null], ['works' => $validated['work_ids'] ?? [], 'manuscripts' => $validated['manuscript_ids'] ?? [], 'roles' => $validated['role_ids'] ?? [], 'work_roles' => $validated['work_role_ids'] ?? []]);

                AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => $record::class,
                    'auditable_id' => $record->id,
                    'action' => 'split',
                    'old_values' => $result,
                    'new_values' => ['created_id' => $result['created_id'], 'suggestion_id' => $suggestion->id],
                    'ip_address' => $request->ip(),
                ]);

                $suggestion->update([
                    'status' => 'approved',
                    'admin_notes' => $validated['admin_notes'] ?? null,
                    'public_note' => trim($validated['public_note'] ?? '') ?: null,
                    'resolution' => ['applied' => true, 'created_id' => $result['created_id']],
                    'reviewed_by' => auth()->id(),
                    'reviewed_at' => now(),
                ]);
            });
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['applied_value' => $e->getMessage()]);
        }

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')
            ->with('success', "پیشنهاد #{$suggestion->id} ({$relation['action']}) تأیید و اعمال شد.");
    }

    /**
     * The record should not exist and is deleted (see RecordRemover); a work or person only once nothing
     * depends on it. Logged as "remove" with a full snapshot, so the audit log can restore it.
     */
    private function approveRemoval(Request $request, FieldSuggestion $suggestion, array $relation, $record)
    {
        $validated = $request->validate([
            'public_note' => 'nullable|string|max:2000',
            'admin_notes' => 'nullable|string|max:1000',
        ]);
        if (! $record) {
            return back()->withErrors(['applied_value' => 'این رکورد دیگر وجود ندارد.']);
        }

        try {
            DB::transaction(function () use ($suggestion, $record, $validated, $request) {
                $class = $record::class;
                $id = $record->id;
                $result = app(\App\Suggestions\RecordRemover::class)->remove($record);

                AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => $class,
                    'auditable_id' => $id,
                    'action' => 'remove',
                    'old_values' => $result,
                    'new_values' => ['suggestion_id' => $suggestion->id],
                    'ip_address' => $request->ip(),
                ]);

                $suggestion->update([
                    'status' => 'approved',
                    'admin_notes' => $validated['admin_notes'] ?? null,
                    'public_note' => trim($validated['public_note'] ?? '') ?: null,
                    'resolution' => ['applied' => true, 'removed_id' => $id],
                    'reviewed_by' => auth()->id(),
                    'reviewed_at' => now(),
                ]);
            });
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['applied_value' => $e->getMessage()]);
        }

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')
            ->with('success', "پیشنهاد #{$suggestion->id} ({$relation['action']}) تأیید و اعمال شد.");
    }

    /**
     * A duplicate library folded into another (the reviewer may keep either record), or a library's
     * new name; see LibraryMerger. The merge is logged as "merge" and the rename as "verify", and the
     * audit log undoes either.
     */
    private function approveLibrary(Request $request, FieldSuggestion $suggestion, array $relation, $record)
    {
        $validated = $request->validate([
            'keep' => 'nullable|in:target,source',
            'fields' => 'nullable|array',
            'name' => 'nullable|string|max:255',
            'keep_former_name' => 'nullable|boolean',
            'public_note' => 'nullable|string|max:2000',
            'admin_notes' => 'nullable|string|max:1000',
        ]);
        $other = $suggestion->relationTarget();
        if (! $record || ($relation['target'] && ! $other)) {
            return back()->withErrors(['applied_value' => 'یکی از دو کتابخانۀ این پیشنهاد دیگر وجود ندارد.']);
        }

        $merger = app(\App\Suggestions\LibraryMerger::class);
        try {
            DB::transaction(function () use ($suggestion, $relation, $record, $other, $merger, $validated, $request) {
                if ($relation['apply'] === 'merge_library') {
                    [$source, $kept] = ($validated['keep'] ?? 'target') === 'source' ? [$other, $record] : [$record, $other];
                    $result = $merger->merge($source, $kept, (array) $request->input('fields.' . ($validated['keep'] ?? 'target'), []));
                    $log = ['action' => 'merge', 'id' => $kept->id, 'old' => $result, 'new' => ['target_id' => $kept->id, 'added_aliases' => $result['added_aliases']]];
                    $resolution = ['applied' => true, 'kept_id' => $kept->id, 'removed_id' => $source->id];
                } else {
                    $result = $merger->rename($record, (string) ($validated['name'] ?? $suggestion->suggested_value), $request->boolean('keep_former_name'));
                    $log = ['action' => 'verify', 'id' => $record->id, 'old' => $result['old'], 'new' => $result['new']];
                    $resolution = ['applied' => true, 'name' => $result['new']['name']];
                }

                AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => \App\Models\Library::class,
                    'auditable_id' => $log['id'],
                    'action' => $log['action'],
                    'old_values' => $log['old'],
                    'new_values' => $log['new'] + ['suggestion_id' => $suggestion->id],
                    'ip_address' => $request->ip(),
                ]);

                $suggestion->update([
                    'status' => 'approved',
                    'admin_notes' => $validated['admin_notes'] ?? null,
                    'public_note' => trim($validated['public_note'] ?? '') ?: null,
                    'resolution' => $resolution,
                    'reviewed_by' => auth()->id(),
                    'reviewed_at' => now(),
                ]);
            });
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['applied_value' => $e->getMessage()]);
        }

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')
            ->with('success', "پیشنهاد #{$suggestion->id} ({$relation['action']}) تأیید و اعمال شد.");
    }

    /**
     * Turns a suggestion the submitter filed in the wrong place (e.g. a scribe's name sent as a note)
     * into a standard one of any kind the registry defines (backlog item 68): a field correction (the record's
     * dynamic address fields included), a research note, a general report, a relation, or site feedback, on this
     * or another record. The new suggestion keeps the submitter, their consent to be named and the date, and waits
     * for review like any other; the original is kept and can be closed as converted.
     */
    public function convert(Request $request, FieldSuggestion $suggestion)
    {
        abort_unless($suggestion->status === 'pending', 409, 'فقط پیشنهاد در انتظار داوری را می‌توان تبدیل کرد.');
        $this->guardRevision($request, $suggestion);

        return $this->compose($request, $suggestion);
    }

    /**
     * A suggestion the reviewer writes with no other one behind it (step 14.910): what the reviewer found while
     * checking the data, put in the queue to be decided like any other, with the same fields as a conversion. It has
     * no submitter; its credit is `credit_name`, or the site's.
     */
    public function raise(Request $request)
    {
        return $this->compose($request, null);
    }

    /** Builds a suggestion from the convert form's fields: out of $suggestion, or, with none, as the reviewer's own. */
    private function compose(Request $request, ?FieldSuggestion $suggestion)
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in(SuggestionRegistry::KINDS)],
            'target_type' => ['required_unless:kind,feedback', 'nullable', Rule::in(array_keys(SuggestionRegistry::TYPES))],
            'target_ref' => 'nullable|string|max:500',
            'field_name' => 'nullable|string|max:100',
            'person_id' => 'nullable|integer|exists:people,id',
            'relation_target' => 'nullable|string|max:500',
            'role' => 'nullable|string|max:30',
            'role_name' => 'nullable|string|max:600',
            'role_row_id' => 'nullable|integer',
            'shelfmark' => 'nullable|string|max:255',
            'volume_id' => 'nullable|integer',
            'suggested_value' => 'nullable|string|max:20000',
            'rationale_citation' => 'nullable|string|max:5000',
            'note' => 'nullable|array',
            'clear' => 'nullable|boolean',
            'close_original' => 'nullable|boolean',
            'credit_name' => 'nullable|string|max:120',
        ]);
        // what ties the new suggestion to its origin: the one it was made from, or the reviewer who wrote it
        $origin = $suggestion ? ['derived_from' => $suggestion->id] : ['opened_by' => auth()->id()];

        $value = trim(str_replace(["\r\n", "\r"], "\n", (string) ($validated['suggested_value'] ?? '')));
        $record = null;
        if ($validated['kind'] === 'feedback') {
            // Site feedback has no record; the original's page, if it was feedback, goes with it
            if (! array_key_exists($validated['field_name'] ?? '', SuggestionRegistry::FEEDBACK_CATEGORIES)) {
                return back()->withInput()->withErrors(['field_name' => 'دستۀ بازخورد را انتخاب کنید.']);
            }
            if ($value === '') {
                return back()->withInput()->withErrors(['suggested_value' => 'متن بازخورد را بنویسید.']);
            }
            $attributes = ['field_name' => $validated['field_name'], 'suggested_value' => $value, 'current_value' => null,
                'payload' => array_intersect_key($suggestion?->kind === 'feedback' ? (array) $suggestion->payload : [], array_flip(['url', 'title'])) + $origin];
        } else {
            $type = $validated['target_type'];
            $record = self::convertTarget($suggestion, $type, (string) ($validated['target_ref'] ?? ''));
            if (! $record) {
                return back()->withInput()->withErrors(['target_ref' => 'رکورد مقصد پیدا نشد. پیوند یا شناسۀ فهارس را بنویسید.']);
            }
            $attributes = ['current_value' => null, 'payload' => $origin];
        }

        try {
            switch ($validated['kind']) {
                case 'feedback':
                    break;
                case 'field':
                    // Any field of the record, its address in each source included, as the public form offers it
                    $field = SuggestionRegistry::fieldOf($record, $validated['field_name'] ?? null);
                    if (! $field) {
                        return back()->withInput()->withErrors(['field_name' => 'فیلد مقصد را انتخاب کنید.']);
                    }
                    // «این فیلد خالی شود»: e.g. the copy is not in the author's hand and its scribe is unknown
                    $clear = $request->boolean('clear');
                    if ($clear && ! SuggestionRegistry::clearable($field)) {
                        return back()->withInput()->withErrors(['suggested_value' => 'این فیلد را نمی‌توان خالی کرد.']);
                    }
                    if ($clear && SuggestionRegistry::currentValue($record, $field) === null) {
                        return back()->withInput()->withErrors(['suggested_value' => 'این فیلد هم‌اکنون خالی است.']);
                    }
                    if (! $clear && $value === '') {
                        return back()->withInput()->withErrors(['suggested_value' => 'مقدار پیشنهادی را بنویسید، یا «این فیلد خالی شود» را بزنید.']);
                    }
                    $personId = $field['input'] === 'person' && ! $clear ? ($validated['person_id'] ?? null) : null;
                    $attributes = ['field_name' => $field['name'], 'suggested_value' => $clear ? '' : SuggestionRegistry::submittedValue($field, $value), 'current_value' => SuggestionRegistry::currentValue($record, $field),
                        'payload' => array_filter(['person_id' => $personId, 'clear' => $clear]) + $attributes['payload']];
                    break;
                case 'note':
                    if (! NoteTypes::allowed($type, $validated['field_name'] ?? null)) {
                        return back()->withInput()->withErrors(['field_name' => 'این نوع یادداشت برای رکورد مقصد تعریف نشده است.']);
                    }
                    $values = NoteTypes::clean($validated['field_name'], (array) ($validated['note'] ?? []));
                    $attributes = ['field_name' => $validated['field_name'], 'suggested_value' => NoteTypes::summary($validated['field_name'], $values), 'current_value' => null, 'payload' => $values + $origin];
                    break;
                case 'relation':
                    // The other record of the relation: a pasted link, an id, or one picked from the lookup
                    $other = SuggestionRegistry::relation($type, $validated['field_name'] ?? null)['target'] ?? null;
                    $otherRef = trim((string) ($validated['relation_target'] ?? ''));
                    $otherId = $other && $otherRef !== '' ? self::recordId($other, $otherRef) : null;
                    if ($other && $otherRef !== '' && ! $otherId) {
                        return back()->withInput()->withErrors(['relation_target' => 'پیوند یا شناسۀ رکورد مقصد خوانا نیست.']);
                    }
                    ['relation' => $relation, 'payload' => $payload] = RelationInput::validate($type, $record, ['target_id' => $otherId, 'suggested_value' => $value] + $validated);
                    $attributes = ['field_name' => $relation['key'], 'suggested_value' => $value !== '' ? $value : $relation['label'], 'current_value' => null, 'payload' => $payload + $origin];
                    break;
                default:
                    if ($value === '') {
                        return back()->withInput()->withErrors(['suggested_value' => 'متن پیشنهاد را بنویسید.']);
                    }
                    $attributes += ['field_name' => null, 'suggested_value' => $value];
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        $derived = new FieldSuggestion($attributes + [
            'suggestable_type' => $record ? $record::class : null,
            'suggestable_id' => $record?->id,
            'kind' => $validated['kind'],
            'rationale_citation' => trim($validated['rationale_citation'] ?? '') ?: null,
            'user_id' => $suggestion?->user_id,
            'guest_name' => $suggestion?->guest_name,
            'guest_email' => $suggestion?->guest_email,
            'credit_name' => $suggestion ? $suggestion->credit_name : (trim((string) ($validated['credit_name'] ?? '')) ?: 'فهارس'),
            'notify_submitter' => $suggestion ? $suggestion->notify_submitter : false,
            'status' => 'pending',
        ]);
        // The contribution keeps its own date
        if ($suggestion) {
            $derived->created_at = $suggestion->created_at;
        }
        $derived->save();

        if (! $suggestion) {
            return redirect()->route('admin.suggestions.show', $derived)->with('success', "پیشنهاد #{$derived->id} ساخته شد و در انتظار داوری است.");
        }

        $resolution = $suggestion->resolution ?? [];
        $resolution['converted_to'] = array_values(array_unique(array_merge($resolution['converted_to'] ?? [], [$derived->id])));
        $suggestion->update(['resolution' => $resolution] + ($request->boolean('close_original')
            ? ['status' => 'converted', 'reviewed_by' => auth()->id(), 'reviewed_at' => now()]
            : []));

        return redirect()->route('admin.suggestions.show', $derived)
            ->with('success', "پیشنهاد #{$derived->id} از روی پیشنهاد #{$suggestion->id} ساخته شد" . ($request->boolean('close_original') ? ' و پیشنهاد اصلی بسته شد.' : '. پیشنهاد اصلی هنوز باز است.'));
    }

    /**
     * Closes a suggestion that was converted with «پیشنهاد اصلی بسته شود» unticked and then left open (step 14.248):
     * it becomes «تبدیل‌شده», as the tick would have made it. Nothing is applied and the submitter hears of no rejection.
     */
    public function closeConverted(FieldSuggestion $suggestion)
    {
        abort_unless($suggestion->status === 'pending', 409, 'فقط پیشنهاد در انتظار داوری را می‌توان بست.');
        abort_if(empty($suggestion->resolution['converted_to']), 422, 'از روی این پیشنهاد هنوز پیشنهادی ساخته نشده است.');
        $suggestion->update(['status' => 'converted', 'reviewed_by' => auth()->id(), 'reviewed_at' => now()]);

        return redirect()->route('admin.suggestions.show', $suggestion)->with('success', "پیشنهاد #{$suggestion->id} به‌عنوان «تبدیل‌شده» بسته شد.");
    }

    /**
     * Takes back a suggestion the reviewer made by converting another and then thought better of: it is the reviewer's
     * own making, not the submitter's, so it is removed and no rejection is recorded. The original forgets it, and if it
     * was closed as converted with nothing else made from it, it returns to the queue.
     */
    public function discardDerived(Request $request, FieldSuggestion $suggestion)
    {
        $sourceId = $suggestion->payload['derived_from'] ?? null;
        // one the reviewer wrote with nothing behind it (raise) is taken back the same way
        abort_unless($sourceId || ! empty($suggestion->payload['opened_by']), 422, 'فقط پیشنهادی را که داور خود ساخته می‌توان پس گرفت.');
        abort_unless($suggestion->status === 'pending', 409, 'فقط پیشنهاد در انتظار داوری را می‌توان پس گرفت.');
        abort_if(! empty($suggestion->resolution['converted_to']), 409, 'از روی این پیشنهاد پیشنهاد دیگری ساخته شده است.');
        abort_if((bool) $suggestion->thread?->messages()->exists(), 409, 'این پیشنهاد گفت‌وگو دارد و پس گرفته نمی‌شود.');

        $reopened = false;
        DB::transaction(function () use ($request, $suggestion, $sourceId, &$reopened) {
            if ($sourceId && ($source = FieldSuggestion::find($sourceId))) {
                $resolution = $source->resolution ?? [];
                $left = array_values(array_diff($resolution['converted_to'] ?? [], [$suggestion->id]));
                $resolution['converted_to'] = $left;
                $reopened = ! $left && $source->status === 'converted';
                $source->update(['resolution' => array_filter($resolution) ?: null]
                    + ($reopened ? ['status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null] : []));
            }
            AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => FieldSuggestion::class,
                'auditable_id' => $suggestion->id,
                'action' => 'discard',
                'old_values' => $suggestion->only(['suggestable_type', 'suggestable_id', 'kind', 'field_name', 'suggested_value', 'rationale_citation', 'payload']),
                'new_values' => array_filter(['derived_from' => $sourceId, 'opened_by' => $suggestion->payload['opened_by'] ?? null]),
                'ip_address' => $request->ip(),
            ]);
            $suggestion->thread?->delete();
            $suggestion->delete();
        });

        if (! $sourceId) {
            return redirect()->route('admin.suggestions.index')->with('success', "پیشنهاد #{$suggestion->id} پس گرفته شد.");
        }

        return redirect()->route('admin.suggestions.show', $sourceId)
            ->with('success', "پیشنهاد #{$suggestion->id} پس گرفته شد" . ($reopened ? ' و این پیشنهاد دوباره در انتظار داوری است.' : '.'));
    }

    /** The record a conversion lands on: the suggestion's own when no other is named, else a pasted link or id. */
    private static function convertTarget(?FieldSuggestion $suggestion, string $type, string $ref)
    {
        $class = SuggestionRegistry::modelClass($type);
        $ref = trim($ref);
        $id = $ref === '' && $suggestion?->suggestable_type === $class ? $suggestion->suggestable_id : self::recordId($type, $ref);

        return $id ? $class::find($id) : null;
    }

    /**
     * The fields of the record a conversion would land on, with its dynamic address fields (its entry in each
     * source, each page its bibliography cites), for the convert form once the reviewer names the record.
     */
    public function convertFields(Request $request, FieldSuggestion $suggestion)
    {
        $type = SuggestionRegistry::typeKey((string) $request->query('type'));
        abort_unless((bool) $type, 404);
        $record = self::convertTarget($suggestion, $type, (string) $request->query('ref', ''));

        return response()->json([
            'record' => $record ? SuggestionRegistry::describe($record) : null,
            'fields' => array_values(SuggestionRegistry::fieldChoices($type, $record)),
        ]);
    }

    /** A record id from a pasted fahares link (/m/12, /works/12-…, /sources/{code}) or a bare id, Persian digits included. */
    public static function recordId(string $type, string $ref): ?int
    {
        $ref = strtr($ref, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        // a subject's page (step 14.689): /subjects/12-…
        if ($type === 'subject') {
            return preg_match('~/subjects/(\d+)~u', $ref, $m) || preg_match('/^\s*#?(\d+)\s*$/u', $ref, $m) ? (int) $m[1] : null;
        }
        if ($type === 'cataloger') {
            return preg_match('~/catalogers/(\d+)~u', $ref, $m) || preg_match('/^\s*#?(\d+)\s*$/u', $ref, $m) ? (int) $m[1] : null;
        }
        if ($type === 'source') {
            // a source's page is addressed by its code (/sources/dharia); a bare code or id will do
            $code = preg_match('~/sources/([^/?#\s]+)~u', $ref, $m) ? urldecode($m[1]) : trim($ref);
            $id = $code === '' ? null : \App\Models\Source::where('code', $code)->value('id');
            if (! $id && preg_match('~/sources/~u', $ref) && ($merged = \App\Models\Source::mergedInto($code))) {
                $id = $merged->id;
            }

            return $id ?? (preg_match('/^\s*#?(\d+)\s*$/u', $ref, $m) ? (int) $m[1] : null);
        }
        $prefix = ['manuscript' => 'm|manuscripts', 'work' => 'w|works', 'person' => 'p|people', 'library' => 'l|libraries'][$type];
        if (preg_match('~/(?:' . $prefix . ')/(\d+)~u', $ref, $m) || preg_match('/^\s*#?(\d+)\s*$/u', $ref, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /** Sets or clears the public credit, e.g. once the submitter has agreed by email. */
    public function credit(Request $request, FieldSuggestion $suggestion)
    {
        $validated = $request->validate(['credit_name' => 'nullable|string|max:150']);
        $name = trim($validated['credit_name'] ?? '') ?: null;
        $suggestion->update(['credit_name' => $name]);

        return back()->with('success', $name ? "نام «{$name}» برای پیشنهاد #{$suggestion->id} ثبت شد." : "نام پیشنهاد #{$suggestion->id} از نمایش عمومی برداشته شد.");
    }

    /**
     * Takes back a decision made by mistake. A rejected suggestion returns to the queue; an approved
     * one is first undone on the record through its audit log, which also reopens it (a promoted
     * alternative goes back to being an alternative). The submitter's earlier notice is not recalled.
     */
    /**
     * The submitter edits a suggestion until it is approved (backlog item 33): a decision taken on the page of an
     * older text is refused, and the reviewer sees the new one. Forms without the field (older pages) are let through.
     */
    private function guardRevision(Request $request, FieldSuggestion $suggestion): void
    {
        if ($request->filled('revision') && (int) $request->input('revision') !== (int) $suggestion->revision) {
            $message = 'پیشنهاددهنده در این میان این پیشنهاد را ' . ($suggestion->status === FieldSuggestion::RETRACTED ? 'پس گرفته' : 'ویرایش کرده') . ' است؛ نسخۀ تازه را ببینید و دوباره تصمیم بگیرید.';
            throw new \Illuminate\Http\Exceptions\HttpResponseException($request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : redirect()->route('admin.suggestions.show', $suggestion)->with('error', $message));
        }
    }

    public function reopen(Request $request, FieldSuggestion $suggestion)
    {
        abort_unless(in_array($suggestion->status, ['approved', 'rejected'], true), 409, 'فقط پیشنهاد تأییدشده یا ردشده را می‌توان بازگرداند.');
        if ($suggestion->status === 'approved') {
            $this->authorizeTool($request, $suggestion);
        }

        $log = $suggestion->status === 'approved' ? AuditLog::activeForSuggestion($suggestion->id) : null;
        $undo = $log && ! empty($log->old_values);
        if ($suggestion->status === 'approved' && ! empty($suggestion->resolution['applied']) && ! $undo) {
            return back()->with('error', 'رخداد این تأیید در جدول رخدادها پیدا نشد یا قابل بازگردانی خودکار نیست؛ تغییر رکورد را دستی بازگردانید.');
        }

        try {
            DB::transaction(function () use ($suggestion, $log, $undo, $request) {
                if ($undo) {
                    app(AuditLogController::class)->undo($log, $request);

                    return;
                }

                // Nothing was applied to a record: only the decision is taken back
                AuditLog::create([
                    'user_id' => auth()->id(),
                    'auditable_type' => FieldSuggestion::class,
                    'auditable_id' => $suggestion->id,
                    'action' => 'reopen',
                    'old_values' => $suggestion->only(['status', 'standing', 'public_note', 'reviewed_by']) + ['reviewed_at' => $suggestion->reviewed_at?->toDateTimeString()],
                    'new_values' => ['status' => 'pending'],
                    'ip_address' => $request->ip(),
                ]);
                $suggestion->update([
                    'status' => 'pending',
                    'standing' => null,
                    'superseded_by' => null,
                    // A rejection's public note explained the rejection; an approval's stays as a draft
                    'public_note' => $suggestion->status === 'rejected' ? null : $suggestion->public_note,
                    'resolution' => $suggestion->kind === 'note' ? $suggestion->resolution : null,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                ]);
            });
        } catch (\Throwable $e) {
            return back()->with('error', 'بازگردانی انجام نشد: ' . $e->getMessage());
        }

        $fresh = $suggestion->fresh();
        $message = match ($fresh->status) {
            'pending' => "پیشنهاد #{$suggestion->id} به صف داوری بازگشت" . ($undo ? ' و تغییر آن در رکورد بازگردانده شد.' : '.'),
            'undone' => "اقدام مستقیم #{$suggestion->id} در رکورد بازگردانده شد.",
            default => "انتخاب پیشنهاد #{$suggestion->id} به‌عنوان مقدار منتخب بازگردانده شد؛ دوباره «قول دیگر» است.",
        };

        return redirect()->route('admin.suggestions.show', $suggestion)->with('success', $message);
    }

    /** Writing to the submitter (backlog item 91): a question that the pending suggestion waits for, or after the decision a plain letter */
    public function ask(Request $request, FieldSuggestion $suggestion)
    {
        abort_unless((bool) $suggestion->user_id, 422, 'پیشنهاد مهمان پیشنهاددهنده‌ای برای پرسش ندارد.');
        $validated = $request->validate(['body' => 'required|string|max:' . \App\Models\Message::MAX_LENGTH, 'client_token' => 'nullable|string|max:80']);
        $pending = $suggestion->status === 'pending';

        // A question on a pending suggestion, a plain letter on a decided one
        \App\Messaging\Conversations::toSubmitter($suggestion, $request->user(), $validated['body'], $validated['client_token'] ?? null);

        return redirect()->route('admin.suggestions.show', $suggestion)->withFragment('conversation')
            ->with('success', $pending
                ? 'پرسش فرستاده شد. پیشنهاد تا پاسخ پیشنهاددهنده در تب «منتظر پاسخ» می‌ماند.'
                : 'پیام فرستاده شد. وضعیت پیشنهاد تغییر نکرد.');
    }

    public function reject(Request $request, FieldSuggestion $suggestion)
    {
        $this->guardRevision($request, $suggestion);
        $validated = $request->validate([
            'admin_notes' => 'nullable|string|max:1000',
            'public_note' => 'nullable|string|max:2000',
        ]);

        // A rejected note's or feedback's uploads are not kept on the server
        if (in_array($suggestion->kind, ['note', 'feedback'], true) && ! empty($suggestion->payload['files'])) {
            Storage::disk('public')->delete($suggestion->payload['files']);
            $payload = $suggestion->payload;
            unset($payload['files']);
            $suggestion->payload = $payload;
        }

        $suggestion->update([
            'status' => 'rejected',
            'admin_notes' => $validated['admin_notes'] ?? null,
            'public_note' => trim($validated['public_note'] ?? '') ?: null,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        SuggestionNotifier::reviewed($suggestion->fresh());

        return redirect()->route('admin.suggestions.index')
            ->with('info', "پیشنهاد اصلاحی #{$suggestion->id} رد شد.");
    }
}
