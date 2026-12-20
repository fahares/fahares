<?php

namespace App\Suggestions;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The public record of approved corrections (backlog items 39 and 63): which suggestions are shown,
 * how each reads as one line of change, and whose name stands beside it. Used by the contributions
 * page and meant for the correction history of each record page.
 *
 * Never shown: pending, rejected, withdrawn or converted suggestions, site feedback, a general report
 * without a public summary, and a reviewer's own typo fixes (direct-edit makes no suggestion row).
 * A name and an avatar appear only where the submitter allowed the name (credit_name).
 */
class Contributions
{
    // @i18n
    public const STAFF_LABEL = 'ویراستار فهارس';

    // @i18n
    public const ANONYMOUS_LABEL = 'یک پژوهشگر';

    /** Kinds of correction for the filter: kind => label (the page prints it through __). */
    // @i18n
    public const KINDS = [
        'field' => 'اصلاح فیلد',
        'note' => 'یادداشت پژوهشی',
        'relation' => 'رابطه و اصلاح ساختاری',
    ];

    /** The researchers' corrections: approved and public, without the readings a merge kept on its own (step 14.74). */
    public static function publicQuery(): Builder
    {
        return self::recordQuery()->whereNot(fn ($q) => self::machineReadings($q));
    }

    /** What a record page lists: the public corrections and the readings a merge kept («قول دیگر» with no submitter). */
    private static function recordQuery(): Builder
    {
        return FieldSuggestion::query()
            ->where('status', 'approved')
            ->ofThisLanguage()
            ->whereNotNull('suggestable_type')
            ->where(fn ($q) => $q->whereIn('kind', array_keys(self::KINDS))
                ->orWhere(fn ($g) => $g->where('kind', 'general')->whereNotNull('public_note')->where('public_note', '!=', '')));
    }

    /** COALESCE: under whereNot a NULL would drop every guest's correction without a resolution too. */
    private static function machineReadings($q)
    {
        return $q->whereNull('user_id')->whereIn(\Illuminate\Support\Facades\DB::raw("COALESCE(JSON_VALUE(resolution, '$.origin'), '')"), array_keys(FieldSuggestion::MACHINE_ORIGINS));
    }

    /** Suggestions credited to one user under their name; anonymous ones stay unlinked from them. */
    public static function creditedTo(User $user): Builder
    {
        return self::publicQuery()->where('user_id', $user->id)->whereNotNull('credit_name')->where('credit_name', '!=', '');
    }

    /**
     * Who is shown beside a correction.
     *
     * @return array{kind: string, name: string, user: ?User, url: ?string}
     */
    public static function contributor(FieldSuggestion $s): array
    {
        $name = trim((string) $s->credit_name);
        if ($s->machineOrigin()) {
            // no one sent it: the other catalogue or record whose value a merge kept
            return ['kind' => 'machine', 'name' => $name !== '' ? $name : __($s->machine_label), 'user' => null, 'url' => null];
        }
        if ($name !== '' && $s->user) {
            return ['kind' => 'credited', 'name' => $name, 'user' => $s->user, 'url' => route('contributors.show', $s->user)];
        }
        if ($name !== '') {
            // A guest's suggestion credited by a reviewer: the name, but no page or picture
            return ['kind' => 'credited', 'name' => $name, 'user' => null, 'url' => null];
        }
        if ($s->user?->canAccessAdmin()) {
            return ['kind' => 'staff', 'name' => __(self::STAFF_LABEL), 'user' => null, 'url' => null];
        }

        return ['kind' => 'anonymous', 'name' => __(self::ANONYMOUS_LABEL), 'user' => null, 'url' => null];
    }

    /**
     * The corrections as the public reads them, one summary per suggestion, with the audit log read
     * once for the structural ones whose earlier state the resolution does not keep.
     *
     * @param  iterable<FieldSuggestion>  $suggestions
     * @return Collection<int, array>
     */
    public static function summarize(iterable $suggestions): Collection
    {
        $suggestions = collect($suggestions);
        $logs = self::relationLogs($suggestions);

        return self::joinConverted($suggestions->map(fn (FieldSuggestion $s) => self::summary($s, $logs[$s->id] ?? null)));
    }

    /**
     * Field edits converted from one suggestion (death year unknown, century 4) read as one correction,
     * in the place of the first of them; the original itself may be approved too, so it groups by its own id.
     */
    private static function joinConverted(Collection $summaries): Collection
    {
        $key = fn (array $item) => $item['suggestion']->kind === 'field' && ! $item['suggestion']->review_queue
            ? $item['suggestion']->suggestable_type . ':' . $item['suggestion']->suggestable_id . ':' . ($item['suggestion']->payload['derived_from'] ?? $item['suggestion']->id)
            : 'item:' . $item['suggestion']->id;
        $lines = fn ($group, string $side) => $group->every(fn ($i) => $i[$side] === null) ? null
            : ['label' => $group->map(fn ($i) => __(':action: :value', ['action' => $i['action'], 'value' => $i[$side]['label'] ?? __('نامشخص')]))->implode('؛ '), 'url' => null];

        return $summaries->groupBy($key)->map(fn (Collection $group) => $group->count() === 1 ? $group->first() : array_merge($group->first(), [
            'action' => $group->pluck('action')->reduce(fn ($all, $action) => $all === null ? $action : __(':first و :second', ['first' => $all, 'second' => $action])),
            'before' => $lines($group, 'before'),
            'after' => $lines($group, 'after'),
        ]))->values();
    }

    /**
     * @return array{suggestion: FieldSuggestion, date: mixed, action: string, record: ?array, type: string,
     *     before: ?array, after: ?array, text: ?string, evidence: ?string, standing: ?string, contributor: array}
     */
    public static function summary(FieldSuggestion $s, ?AuditLog $log = null): array
    {
        $summary = [
            'suggestion' => $s,
            'date' => $s->reviewed_at ?? $s->updated_at,
            'action' => self::actionLabel($s),
            'record' => $s->suggestable ? self::link($s->suggestable) : null,
            'type' => __(SuggestionRegistry::typeLabel($s->suggestable_type)),
            'before' => null,
            'after' => null,
            'text' => null,
            // What the researcher wrote beside a field's reading, a note or a relation (steps 14.409 and 14.410); an answer of
            // «تصحیح جمعی» and a general message keep theirs for the reviewer
            'evidence' => in_array($s->kind, ['field', 'note', 'relation'], true) && ! $s->review_queue ? $s->groundsShown() : null,
            'standing' => $s->kind === 'field' && $s->standing_label ? __($s->standing_label) : null,
            'contributor' => self::contributor($s),
        ];

        // An answer of «تصحیح جمعی» that a reviewer agreed with reads as the answer, not as a field's before and after
        if ($s->review_queue && ($queue = \App\Review\CollectiveReview::queue($s->review_queue))) {
            return array_merge($summary, [
                'action' => __(':review: :queue', ['review' => __(config('contributions.review_title')), 'queue' => __($queue->title())]),
                'standing' => null,
                'text' => $queue->describe($s),
            ]);
        }

        return match ($s->kind) {
            'field' => array_merge($summary, [
                // a name corrected in both languages reads in the page's own (step 14.658)
                'before' => self::plain($s->formsOfThisLanguage()[0]),
                'after' => self::plain($s->formsOfThisLanguage()[1]),
            ]),
            'note' => array_merge($summary, [
                'text' => self::short(is_array($s->payload) ? NoteTypes::summary((string) $s->field_name, $s->payload) ?: $s->suggested_value : $s->suggested_value),
            ]),
            'general' => array_merge($summary, ['text' => self::short($s->public_note)]),
            'relation' => array_merge($summary, self::relationSummary($s, $log)),
            default => $summary,
        };
    }

    /** The parts of a structural correction's summary: what it was, what it became, and the record it now lives on. */
    private static function relationSummary(FieldSuggestion $s, ?AuditLog $log): array
    {
        $relation = $s->relationDefinition();
        $resolution = $s->resolution ?? [];
        $old = $log?->old_values ?? [];
        $target = $relation['target'] ?? null;

        return match ($relation['apply'] ?? null) {
            // Earlier work: kept in the resolution since backlog item 63, before that only in the audit log
            'move' => [
                'before' => self::recordLink('work', $resolution['from_work_id'] ?? $old['work_id'] ?? null),
                'after' => self::recordLink('work', $resolution['work_id'] ?? null),
            ],
            'merge', 'merge_library', 'merge_people' => [
                'record' => self::recordLink(SuggestionRegistry::typeKey($s->suggestable_type), $resolution['kept_id'] ?? null) ?? self::link($s->suggestable),
                'text' => __('رکورد تکراری «:name» در این رکورد ادغام شد.', ['name' => self::snapshotLabel($old['source_snapshot'] ?? null, $resolution['removed_id'] ?? null)]),
            ],
            'contributor_set' => [
                'before' => self::recordLink('person', $resolution['previous_id'] ?? null),
                'after' => self::recordLink('person', $resolution['person_id'] ?? null),
            ],
            'contributor_add' => ['after' => self::recordLink('person', $resolution['person_id'] ?? null)],
            'alias' => ['after' => self::plain($resolution['alias'] ?? $s->suggested_value)],
            'person_period' => ['after' => self::plain($resolution['text'] ?? $s->suggested_value)],
            'person_period_fix' => ['before' => self::plain($resolution['text'] ?? null)],
            'person_role' => [
                (! empty($resolution['removed']) ? 'before' : 'after') => self::recordLink('person', $resolution['person_id'] ?? null) ?? self::plain($resolution['name'] ?? $s->payload['name'] ?? null),
                'text' => ($role = $resolution['role'] ?? $s->payload['role'] ?? null)
                    ? self::roleText(__(SuggestionRegistry::personRoles($s->suggestable_type)[$role] ?? $role), ! empty($resolution['removed']))
                    : null,
            ],
            'record_relation' => self::recordRelation($s, $resolution, $target),
            // a wrong relation taken away (step 14.689)
            'remove_relation' => ['before' => self::recordLink($target, $resolution['to'] ?? $s->payload['target_id'] ?? null)],
            'remove_text_relation' => ['before' => self::plain($resolution['text'] ?? null)],
            // a source's library or the source it is a printing of (step 14.689)
            'source_link' => [
                'before' => self::recordLink($target, $old[$column = $s->relationDefinition()['column'] ?? ''] ?? null),
                'after' => self::recordLink($target, $resolution[$column] ?? null),
            ],
            // the other work has no record: its title and author as text (step 14.280)
            'text_relation' => [
                'after' => self::plain($resolution['text'] ?? $s->suggested_value),
                'text' => RecordRelations::displayOptions($s->suggestable_type)[(($resolution['side'] ?? null) === 'children' ? '~' : '') . ($resolution['type'] ?? '')] ?? null,
            ],
            'relocate' => [
                'before' => self::plain(self::location($old['library'] ?? null, $old['shelfmark'] ?? null)),
                'after' => self::plain(self::location($log?->new_values['library'] ?? null, $log?->new_values['shelfmark'] ?? null))
                    ?? self::recordLink('library', $resolution['library_id'] ?? null),
            ],
            // a source's volumes got a cataloger (step 14.58)
            'volume_cataloger' => [
                'after' => self::recordLink('cataloger', $resolution['cataloger_id'] ?? null) ?? self::plain($s->payload['name'] ?? null),
                'text' => ($role = $resolution['role'] ?? $s->payload['role'] ?? null) ? __('نقش در جلد: :role', ['role' => __(\App\Suggestions\VolumeCatalogers::ROLES[$role] ?? $role)]) : null,
            ],
            'rename_library' => [
                'before' => self::plain($old['name'] ?? null),
                'after' => self::plain($resolution['name'] ?? $s->suggested_value),
            ],
            'remove' => [
                'record' => null,
                'text' => __('رکورد زائد «:name» حذف شد.', ['name' => self::snapshotLabel($old['snapshot']['attributes'] ?? null, $resolution['removed_id'] ?? $s->suggestable_id)]),
            ],
            'split' => [
                'after' => self::recordLink(SuggestionRegistry::typeKey($s->suggestable_type), $resolution['created_id'] ?? null),
                'text' => match (SuggestionRegistry::typeKey($s->suggestable_type)) {
                    'work' => __('رکورد تازه‌ای برای اثر دوم ساخته شد.'),
                    'person' => __('رکورد تازه‌ای برای شخص دوم ساخته شد.'),
                    default => __('رکورد تازه‌ای ساخته شد.'),
                },
            ],
            default => [],
        };
    }

    /**
     * The correction history of one record page (backlog item 39): its own approved corrections and those
     * made elsewhere that changed it, a copy moved to or from this work, a duplicate merged into it, a relation
     * from the other side, a person or library given a work or a copy. Newest first, one entry per correction.
     *
     * @return Collection<int, array> summaries with 'line', the sentence read from this record's side
     */
    public static function forRecord(Model $record, int $limit = 200): Collection
    {
        $type = $record::class;
        $id = (int) $record->getKey();
        $json = fn ($q, string $path) => $q->orWhereRaw("JSON_VALUE(resolution, '$.{$path}') = ?", [$id]);
        $names = fn (string $on, array $applies) => array_keys(array_filter(
            SuggestionRegistry::RELATIONS[$on] ?? [], fn ($r) => in_array($r['apply'] ?? null, $applies, true)));

        $query = self::recordQuery()->where(function ($q) use ($type, $id, $json, $names, $record) {
            $q->where(fn ($own) => $own->where('suggestable_type', $type)->where('suggestable_id', $id));
            $key = SuggestionRegistry::typeKey($type);
            // a duplicate merged into this record, a record split off from it, a relation from the other side
            $q->orWhere(fn ($same) => $same->where('suggestable_type', $type)->where('kind', 'relation')->where(function ($r) use ($json, $names, $key) {
                $json($json($r, 'kept_id'), 'created_id');
                $r->orWhere(fn ($rel) => $rel->whereIn('field_name', $names($key, ['record_relation']) ?: ['-'])
                    ->where(fn ($ends) => $json($json($ends, 'from'), 'to')));
            }));
            if ($record instanceof \App\Models\Work) {
                $q->orWhere(fn ($moved) => $moved->where('suggestable_type', \App\Models\Manuscript::class)
                    ->whereIn('field_name', $names('manuscript', ['move']))
                    ->where(fn ($ends) => $json($json($ends, 'work_id'), 'from_work_id')));
            }
            if ($record instanceof \App\Models\Library) {
                $q->orWhere(fn ($moved) => $moved->where('suggestable_type', \App\Models\Manuscript::class)
                    ->whereIn('field_name', $names('manuscript', ['relocate']))
                    ->where(fn ($ends) => $json($json($ends, 'library_id'), 'from_library_id')));
            }
            if ($record instanceof \App\Models\Person) {
                foreach (['work', 'manuscript'] as $on) {
                    $q->orWhere(fn ($linked) => $linked->where('suggestable_type', SuggestionRegistry::modelClass($on))
                        ->whereIn('field_name', $names($on, ['contributor_set', 'contributor_add', 'person_role']))
                        ->where(fn ($ends) => $json($json($ends, 'person_id'), 'previous_id')));
                }
            }
        });

        $suggestions = $query->with(['user', 'suggestable'])
            ->orderByDesc('reviewed_at')->orderByDesc('id')->limit($limit)->get();

        $items = self::summarize($suggestions)->map(fn (array $item) => $item + ['line' => self::line($item, $record), 'children' => []]);

        $items = self::withMergeLogs($items, $record);

        return $record instanceof \App\Models\Manuscript ? self::withCopyMerges($items, $record) : $items;
    }

    /**
     * What each merge into this record brought (backlog item 100, part 2), read from its audit log entry and from the
     * later fills of it (merges:lost-values): the names it added, the works and copies that came over, the fields it
     * filled, and the readings it kept, which go under it instead of standing as lines of their own. A merge made from
     * a suggestion gets these under its own line; one made in the panel or by a command gets a line of its own.
     */
    private static function withMergeLogs(Collection $items, Model $record): Collection
    {
        $logs = AuditLog::where('auditable_type', $record::class)->where('auditable_id', $record->getKey())->where('action', 'merge')
            ->orderBy('id')->get()->reject(fn (AuditLog $log) => $log->isRolledBack());
        if ($logs->isEmpty()) {
            return $items;
        }
        $fills = AuditLog::where('auditable_type', $record::class)->where('auditable_id', $record->getKey())->where('action', 'update')
            ->whereNotNull('new_values->merge_log_id')->get()->reject(fn (AuditLog $log) => $log->isRolledBack())
            ->groupBy(fn (AuditLog $log) => (int) $log->new_values['merge_log_id']);
        $labels = [];
        foreach (MergeComparison::specs($record::class) as $spec) {
            foreach ($spec['columns'] as $column) {
                // the form's hint in brackets is not part of the field's name
                $labels[$column] ??= Str::before($spec['label'], ' (');
            }
        }
        $isReading = fn (array $item, $removed) => $item['suggestion']?->machineOrigin() === 'merge'
            && (int) ($item['suggestion']->resolution['merged_id'] ?? 0) === (int) $removed;
        $claimed = [];
        $events = [];

        foreach ($logs as $log) {
            $old = (array) $log->old_values;
            $new = (array) $log->new_values;
            $removed = $old['source_id'] ?? ($old['source_snapshot']['id'] ?? null);
            $children = [];
            $names = array_merge((array) ($new['added_aliases'] ?? []), (array) ($old['added_aliases'] ?? []));
            if ($names) {
                $children[] = [__('نام دیگر شد: :names', ['names' => '«' . implode('»، «', array_unique($names)) . '»'])];
            }
            if ($wrong = (array) ($new['added_wrong_names'] ?? [])) {
                $children[] = [__('صورت نادرست نام، فقط برای جست‌وجو: :names', ['names' => '«' . implode('»، «', $wrong) . '»'])];
            }
            $works = count((array) ($old['transferred_work_ids'] ?? []));
            $copies = count((array) ($old['transferred_manuscript_ids'] ?? $old['moved_manuscript_ids'] ?? $old['manuscripts'] ?? []));
            if ($works) {
                $children[] = [trans_choice(':count اثر از آن به این رکورد رسید.', $works, ['count' => \App\Support\Num::num($works)])];
            }
            if ($copies) {
                $children[] = [trans_choice(':count نسخه از آن به این رکورد رسید.', $copies, ['count' => \App\Support\Num::num($copies)])];
            }
            $filled = (array) ($old['fields']['after'] ?? []);
            foreach ($fills[$log->id] ?? [] as $fill) {
                $filled += array_diff_key((array) $fill->new_values, array_flip(['reason', 'merge_log_id', 'removed_id', 'reading_ids']));
            }
            foreach ($filled as $column => $value) {
                if (isset($labels[$column]) && ! is_array($value) && trim((string) $value) !== '') {
                    $children[] = [__(':field از آن آمد: «:value»', ['field' => __($labels[$column]), 'value' => \App\Support\Num::digits((string) $value)])];
                }
            }
            foreach ($items as $key => $item) {
                if ($removed && $isReading($item, $removed)) {
                    $children[] = [__('قول دیگر برای «:field»: «', ['field' => $item['action']]), $item['after']['label'] ?? '', '»'];
                    $claimed[] = $key;
                }
            }

            // a merge made from a suggestion already has its line: these go under it
            $own = $items->search(fn ($item) => in_array($item['suggestion']?->relationDefinition()['apply'] ?? null, ['merge', 'merge_library', 'merge_people'], true)
                && (int) ($item['suggestion']->resolution['removed_id'] ?? 0) === (int) $removed);
            if ($own !== false) {
                $items = $items->put($own, ['children' => array_merge($items[$own]['children'] ?? [], $children)] + $items[$own]);

                continue;
            }
            $by = $log->user;
            $events[] = [
                'suggestion' => null,
                'key' => 'merge-' . $log->id,
                'date' => $log->created_at,
                'contributor' => $by?->canAccessAdmin()
                    ? ['kind' => 'staff', 'name' => self::STAFF_LABEL, 'user' => null, 'url' => null]
                    : ['kind' => 'machine', 'name' => FieldSuggestion::MACHINE_ORIGINS['merge'], 'user' => null, 'url' => null],
                'line' => [__('رکورد تکراری «:name» در این رکورد ادغام شد.', ['name' => self::snapshotLabel($old['source_snapshot'] ?? null, $removed)])],
                'children' => $children,
            ];
        }

        return $items->except($claimed)->concat($events)->sortByDesc(fn ($i) => $i['date']?->timestamp ?? 0)->values();
    }

    /**
     * A copy two catalogues describe was made one record by fahares:link-copy-references (step 14.16), with no
     * suggestion of its own: its former location (note «همان نسخه بالا») reads as one line, and the readings that merge
     * kept go under it instead of standing as lines of their own (step 14.78).
     */
    private static function withCopyMerges(Collection $items, \App\Models\Manuscript $copy): Collection
    {
        $merges = collect((array) ($copy->metadata['former_locations'] ?? []))
            ->filter(fn ($f) => is_array($f) && empty($f['suggestion_id']) && str_contains((string) ($f['note'] ?? ''), 'همان نسخه'))
            ->values();
        if ($merges->isEmpty()) {
            return $items;
        }
        $isReading = fn (array $item) => $item['suggestion']?->machineOrigin() === 'copy_merge';
        $readings = $items->filter($isReading);
        $events = $merges->map(function (array $f) use ($readings, $merges) {
            $catalog = trim((string) ($f['catalog'] ?? ''));
            // the readings cite «فهرست {catalog}»; with one merge on the copy they are all its own
            $own = $readings->filter(fn ($r) => $merges->count() === 1 || trim((string) $r['suggestion']->credit_name) === 'فهرست ' . $catalog);
            $place = trim(implode('، ', array_filter([$f['library'] ?? null, isset($f['shelfmark']) ? __('ش :shelfmark', ['shelfmark' => \App\Support\ShownShelfmark::text($f['shelfmark'], $f['library'] ?? null, $f['city'] ?? null)]) : null])));
            $extent = \App\Support\FormerLocation::extent($f);

            return [
                'suggestion' => null,
                'key' => 'copy-merge-' . md5(json_encode($f)),
                'date' => $own->min('date'),
                'contributor' => ['kind' => 'machine', 'name' => __(FieldSuggestion::MACHINE_ORIGINS['copy_merge']), 'user' => null, 'url' => null],
                // with the leaves it had in the former volume, when it was one treatise of a collection (step 14.80)
                'line' => self::flatten([
                    self::sentence(__('در یکی شدن دو معرفی این نسخه، معرفی :intro در این رکورد ادغام شد.'), ['intro' => self::sentence(match (true) {
                        $extent && $catalog !== '' => __('«:place»، :extent (:catalog)'),
                        (bool) $extent => __('«:place»، :extent'),
                        $catalog !== '' => __('«:place» (:catalog)'),
                        default => __('«:place»'),
                    }, ['place' => $place ?: __('نامشخص'), 'extent' => $extent, 'catalog' => $catalog])]),
                    ' ',
                    __('مأخذ دربارۀ آن نوشته است: «همان نسخه بالا».'),
                ]),
                'children' => $own->map(fn ($r) => self::sentence(__('قول :name برای «:action»: «:value»'), ['name' => $r['contributor']['name'], 'action' => $r['action'], 'value' => $r['after']['label'] ?? '']))->values()->all(),
                'claimed' => $own->keys()->all(),
            ];
        });
        $claimed = $events->pluck('claimed')->flatten()->all();

        return $items->except($claimed)->concat($events->map(fn ($e) => \Illuminate\Support\Arr::except($e, 'claimed')))
            ->sortByDesc(fn ($i) => $i['date']?->timestamp ?? 0)->values();
    }

    /**
     * One correction as a sentence on a record's page, after «به پیشنهاد …،»: a list of parts, each a string
     * or a link (label, url). The record itself reads «این اثر», «این نسخه»…
     *
     * Every sentence is one key with its values as placeholders (sentence()); the leading «نسخه «…»،» that names
     * another record is the one clause put before it.
     *
     * @return array<int, string|array{label: string, url: ?string}>
     */
    public static function line(array $item, Model $record): array
    {
        $s = $item['suggestion'];
        $self = self::thisRecord($record::class);
        $own = $s->suggestable_type === $record::class && (int) $s->suggestable_id === (int) $record->getKey();
        $resolution = $s->resolution ?? [];
        $quote = fn (?array $part) => $part ? ['label' => $part['label'], 'url' => $part['url']] : __('نامشخص');
        $apply = $s->relationDefinition()['apply'] ?? null;
        // the record the correction was made on, as a link, when it is not this one
        $other = $own || ! $item['record'] ? null : ['label' => '«' . $item['record']['label'] . '»', 'url' => $item['record']['url']];
        $workRef = fn ($id, ?array $link) => $record instanceof \App\Models\Work && (int) $id === (int) $record->getKey()
            ? __('این اثر')
            : self::sentence(__('اثر :work'), ['work' => $link ? ['label' => '«' . $link['label'] . '»', 'url' => $link['url']] : __('نامشخص')]);
        // «نسخه «…»،» before the sentence
        $where = $other ? [self::sentence(__(':type :record،'), ['type' => __(SuggestionRegistry::typeLabel($s->suggestable_type)), 'record' => $other]), ' '] : [];
        $copy = fn () => self::sentence(__('نسخۀ :record'), ['record' => ['label' => '«' . ($item['record']['label'] ?? __('نامشخص')) . '»', 'url' => $item['record']['url'] ?? null]]);

        if ($apply === 'move') {
            $subject = $own ? $self : $copy();

            return self::sentence(__(':subject از :from به :to منتقل شد.'), [
                'subject' => $subject,
                'from' => $workRef($resolution['from_work_id'] ?? null, $item['before']),
                'to' => $workRef($resolution['work_id'] ?? null, $item['after']),
            ]);
        }
        if ($apply === 'relocate') {
            $values = ['subject' => $own ? $self : $copy(), 'from' => $item['before']['label'] ?? '', 'to' => $item['after'] ? $quote($item['after']) : ''];

            return self::sentence(match (true) {
                (bool) $item['before'] && (bool) $item['after'] => __(':subject از «:from» به «:to» منتقل شد.'),
                (bool) $item['before'] => __(':subject از «:from» به جای تازه منتقل شد.'),
                (bool) $item['after'] => __(':subject به «:to» منتقل شد.'),
                default => __(':subject به جای تازه منتقل شد.'),
            }, $values);
        }
        if (in_array($apply, ['merge', 'merge_library', 'merge_people'], true)) {
            return [$item['text']];
        }
        if ($apply === 'split' && ! $own) {
            return self::sentence(__(':self از تفکیک :record ساخته شد.'), ['self' => $self, 'record' => $other ?? __('رکورد دیگری')]);
        }
        if ($apply === 'remove_text_relation') {
            return self::flatten([$where, self::sentence(__('رابطه با «:text» حذف شد.'), ['text' => $item['before']['label'] ?? __('اثری بیرون از فهارس')])]);
        }
        if ($apply === 'source_link') {
            $library = ($s->relationDefinition()['column'] ?? '') === 'library_id';

            return self::sentence(match (true) {
                (bool) $item['after'] => $library ? __('کتابخانۀ منبع «:to» شد.') : __('این منبع یکی از چاپ‌های «:to» ثبت شد.'),
                default => $library ? __('منبع از کتابخانۀ «:from» جدا شد.') : __('این منبع دیگر از چاپ‌های «:from» نیست.'),
            }, ['to' => $item['after'] ? $quote($item['after']) : '', 'from' => $item['before'] ? $quote($item['before']) : '']);
        }
        if ($apply === 'remove_relation') {
            return self::flatten([$where, self::sentence(__('رابطه با «:record» حذف شد.'), ['record' => $item['before'] ? $quote($item['before']) : __('رکورد دیگری')])]);
        }
        if ($apply === 'record_relation') {
            $relation = self::recordRelation($s, $resolution, $s->relationDefinition()['target'] ?? null, (int) $record->getKey());

            return self::sentence($relation['after'] ? __('رابطه ثبت شد: :text «:record»') : __('رابطه ثبت شد: :text'), ['text' => $relation['text'] ?? '', 'record' => $relation['after'] ? $quote($relation['after']) : '']);
        }
        if ($s->kind === 'note' || $s->kind === 'general' || $s->review_queue) {
            return self::flatten([$where, $s->kind === 'note' ? self::sentence(__(':action: :text'), ['action' => $item['action'], 'text' => $item['text'] ?? '']) : ($item['text'] ?? '')]);
        }
        if ($origin = $s->machineOrigin()) {
            $kept = self::sentence(__('قول :name برای «:action» نگه داشته شد: «:value»'), ['name' => $item['contributor']['name'], 'action' => $item['action'], 'value' => $item['after']['label'] ?? '']);

            return self::flatten([$where, self::sentence(match (true) {
                $origin === 'copy_merge' && $own => __('در یکی شدن دو معرفی :self، :kept'),
                $origin === 'copy_merge' => __('در یکی شدن دو معرفی آن، :kept'),
                $own => __('در ادغام رکورد تکراری در :self، :kept'),
                default => __('در ادغام رکورد تکراری در آن، :kept'),
            }, ['self' => $self, 'kept' => $kept])]);
        }
        if ($s->kind === 'field') {
            $values = ['field' => $item['action'], 'before' => $item['before']['label'] ?? '', 'value' => $item['after']['label'] ?? ''];
            if ($s->standing && $s->standing !== 'adopted' && $s->standing !== 'edit') {
                return self::flatten([$where, self::sentence(__('برای «:field» :standing ثبت شد: «:value»'), $values + ['standing' => $item['standing'] ?? __('قول دیگر')])]);
            }
            if (! $item['before']) {
                return self::flatten([$where, self::sentence(__('«:field» با «:value» تکمیل شد.'), $values)]);
            }

            return self::flatten([$where, self::sentence(__('«:field» از «:before» به «:value» اصلاح شد.'), ['value' => $item['after']['label'] ?? __('خالی')] + $values)]);
        }

        // contributors, roles, aliases, renames, the relation on its own page
        $after = $item['after'] ? $quote($item['after']) : '';
        $before = $item['before'] ? $quote($item['before']) : '';
        $values = ['action' => $item['action'], 'text' => $item['text'] ?? '', 'after' => $after, 'before' => $before];

        return self::flatten([$where, self::sentence(match (($item['text'] ? 1 : 0) | ($after ? 2 : 0) | ($before ? 4 : 0)) {
            0 => __(':action.'),
            1 => __(':action: :text'),
            2 => __(':action: «:after»'),
            3 => __(':action: :text «:after»'),
            4 => __(':action:  (پیشین: «:before»)'),
            5 => __(':action: :text (پیشین: «:before»)'),
            6 => __(':action: «:after» (پیشین: «:before»)'),
            default => __(':action: :text «:after» (پیشین: «:before»)'),
        }, $values)]);
    }

    /**
     * A translated sentence as a flat list of parts: its text, with each :placeholder replaced by the part given for
     * it (a string, a link of label and url, or a list of those). Another language orders the placeholders as it needs.
     *
     * @param  array<string, mixed>  $parts
     * @return array<int, string|array{label: string, url: ?string}>
     */
    private static function sentence(string $translated, array $parts): array
    {
        $out = [];
        foreach (preg_split('/(:[A-Za-z_]+)/', $translated, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $piece) {
            $name = substr($piece, 1);
            $out[] = $piece[0] === ':' && array_key_exists($name, $parts) ? $parts[$name] : $piece;
        }

        return self::flatten($out);
    }

    /** Lists inside lists made one list; a link (it has a label) stays one part; empty parts go. */
    private static function flatten(array $parts): array
    {
        $flat = [];
        foreach ($parts as $part) {
            if (is_array($part) && ! isset($part['label'])) {
                array_push($flat, ...self::flatten($part));
            } elseif ($part !== '' && $part !== null) {
                $flat[] = $part;
            }
        }

        return $flat;
    }

    /** «این اثر», «این نسخه»…: the record the history is on, as a whole phrase of the page's language */
    private static function thisRecord(string $class): string
    {
        return match (SuggestionRegistry::typeKey($class)) {
            'manuscript' => __('این نسخه'),
            'work' => __('این اثر'),
            'person' => __('این شخص'),
            'library' => __('این کتابخانه'),
            'cataloger' => __('این فهرست‌نگار'),
            'subject' => __('این موضوع'),
            'source' => __('این منبع'),
            default => __('این رکورد'),
        };
    }

    /** What the correction changed, as the page shows it: a field's label by its display path, a relation's action, a note's type. */
    private static function actionLabel(FieldSuggestion $s): string
    {
        $field = $s->fieldDefinition();

        return $field ? SuggestionRegistry::displayLabel(['name' => $s->field_name] + $field) : __($s->field_label);
    }

    private static function roleText(string $role, bool $removed): string
    {
        return $removed ? __('نقش: :role (حذف شد)', ['role' => $role]) : __('نقش: :role', ['role' => $role]);
    }

    /** @return array<int, AuditLog> by suggestion id */
    private static function auditLogs(array $ids, ?array $records = null): array
    {
        if (! $ids) {
            return [];
        }
        $ids = array_map('intval', $ids);

        return AuditLog::whereRaw("JSON_VALUE(new_values, '$.suggestion_id') IN (" . implode(',', $ids) . ')')
            // the indexed record ids first: the JSON alone reads the whole table (step 14.781)
            ->when($records !== null, fn ($q) => $q->whereIn('auditable_id', $records ?: [0]))
            ->orderBy('id')
            ->get()
            ->keyBy(fn ($log) => (int) $log->new_values['suggestion_id'])
            ->all();
    }

    /**
     * The audit log entries of the structural corrections among these: a correction's entry is on its record or on
     * a record its resolution names (the work a copy went to, the record a duplicate went into).
     *
     * @return array<int, AuditLog> by suggestion id
     */
    private static function relationLogs(iterable $suggestions): array
    {
        $relations = collect($suggestions)->where('kind', 'relation');
        $records = $relations->flatMap(fn (FieldSuggestion $s) => [(int) $s->suggestable_id,
            ...array_map('intval', array_filter(array_merge(array_values((array) $s->resolution), array_values((array) $s->payload)), fn ($v) => is_int($v) || (is_string($v) && ctype_digit($v))))])
            ->filter()->unique()->values()->all();

        return self::auditLogs($relations->pluck('id')->all(), $records);
    }

    private static function link(?Model $record): ?array
    {
        if (! $record) {
            return null;
        }
        $described = SuggestionRegistry::describe($record);

        return ['label' => $described['label'], 'url' => $described['url']];
    }

    private static function recordLink(?string $type, $id): ?array
    {
        $class = $type ? SuggestionRegistry::targetClass($type) : null;
        if (! $class || ! $id) {
            return null;
        }
        $record = $class::find($id);

        return $record ? self::link($record) : ['label' => __(':type #:id (دیگر وجود ندارد)', ['type' => __(SuggestionRegistry::typeLabel($type)), 'id' => \App\Support\Num::digits((string) $id)]), 'url' => null];
    }

    private static function plain(?string $text): ?array
    {
        $text = self::short($text);

        return $text === null ? null : ['label' => $text, 'url' => null];
    }

    private static function short(?string $text, int $limit = 160): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text));

        return $text === '' ? null : Str::limit($text, $limit);
    }

    private static function snapshotLabel(?array $snapshot, $id): string
    {
        // a work's snapshot keeps its columns under «attributes» (RecordMerger)
        $snapshot = $snapshot['attributes'] ?? $snapshot;

        return $snapshot['primary_title'] ?? $snapshot['name'] ?? ($id ? '#' . \App\Support\Num::digits((string) $id) : __('نامشخص'));
    }

    private static function location(?string $library, ?string $shelfmark): ?string
    {
        // not trim($text, '، '): trim cuts bytes, and the first byte of «،» is also that of «د», «ا»… (step 14.66)
        $text = preg_replace('/^[،\s]+|[،\s]+$/u', '', ($library ?? '') . ($shelfmark ? '، ' . __('ش :shelfmark', ['shelfmark' => \App\Support\ShownShelfmark::text($shelfmark, $library)]) : ''));

        return $text === '' ? null : $text;
    }

    /** «این اثر شرحی است بر اثر انتخاب‌شده» read from the record's side: the resolution keeps from/to, not the option picked. */
    private static function recordRelation(FieldSuggestion $s, array $resolution, ?string $target, ?int $viewer = null): array
    {
        $viewer ??= (int) $s->suggestable_id;
        $forward = (int) ($resolution['from'] ?? $s->suggestable_id) === $viewer;
        $other = $forward ? ($resolution['to'] ?? null) : ($resolution['from'] ?? null);
        $type = $resolution['type'] ?? ltrim((string) ($s->payload['role'] ?? ''), '~');
        // the other record reads «زیر» (the record listed below), where the form says «انتخاب‌شده»
        $below = SuggestionRegistry::typeKey($s->suggestable_type) === 'manuscript' ? __('نسخۀ زیر') : __('اثر زیر');
        $option = $type === '' ? null : (RecordRelations::displayOptions($s->suggestable_type, false, $below)[($forward || in_array($type, RecordRelations::SYMMETRIC, true) ? '' : '~') . $type] ?? null);

        return [
            'after' => self::recordLink($target, $other ?? $s->payload['target_id'] ?? null),
            'text' => $option,
        ];
    }
}
