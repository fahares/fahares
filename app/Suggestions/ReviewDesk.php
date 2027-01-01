<?php

namespace App\Suggestions;

use App\Http\Controllers\Admin\PersonController;
use App\Http\Controllers\Admin\SuggestionController;
use App\Http\Controllers\Admin\WorkController;
use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Scout\EngineManager;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The panel's review of suggestions, for a reviewer who is not at the panel (step 14.887): a session on the server's
 * command line, later a connector. Every write is the panel's own action, called with the input its form would post,
 * so a decision made here does what the same decision does in the panel and is undone the same way (the audit log).
 *
 * A run is a rehearsal unless it is told to commit: the action runs inside a transaction that is rolled back, and the
 * result says what it would have changed.
 */
class ReviewDesk
{
    /**
     * The actions, each with the controller method that carries it out, the permission its route asks for, and whether
     * it is about one suggestion.
     */
    public const ACTIONS = [
        'approve' => [SuggestionController::class, 'approve', 'suggestions.review', true],
        'reject' => [SuggestionController::class, 'reject', 'suggestions.review', true],
        'ask' => [SuggestionController::class, 'ask', 'suggestions.review', true],
        'note' => [SuggestionController::class, 'saveNote', 'suggestions.review', true],
        'reviewer-note' => [SuggestionController::class, 'saveReviewerNote', 'suggestions.review', true],
        'resolve' => [SuggestionController::class, 'resolveFeedback', 'suggestions.review', true],
        'convert' => [SuggestionController::class, 'convert', 'suggestions.review', true],
        // a suggestion the reviewer writes with no other one behind it (step 14.910)
        'raise' => [SuggestionController::class, 'raise', 'suggestions.review', false],
        'close-converted' => [SuggestionController::class, 'closeConverted', 'suggestions.review', true],
        'discard-derived' => [SuggestionController::class, 'discardDerived', 'suggestions.review', true],
        'reopen' => [SuggestionController::class, 'reopen', 'suggestions.review', true],
        'direct-edit' => [SuggestionController::class, 'directEdit', 'suggestions.direct_edit', false],
        'merge-people' => [PersonController::class, 'merge', 'people.merge', false],
        // a work the site lacks, made as the panel's «اثر تازه» form makes it (step 14.981)
        'create-work' => [WorkController::class, 'store', 'manuscripts.create', false],
    ];

    /** One write at a time: two reviewers' runs do not cross */
    private const LOCK = 'review-desk';

    /**
     * Carries out one action as the reviewer, or rehearses it.
     *
     * @param  array<string, mixed>  $input  what the panel's form would post
     * @return array{ok: bool, committed: bool, action: string, messages: string[], errors: string[], suggestion: ?array, made: array, changes: array, index?: int}
     */
    public function run(User $reviewer, string $action, ?int $suggestionId, array $input, bool $commit): array
    {
        [$class, $method, $permission, $needsSuggestion] = self::ACTIONS[$action]
            ?? throw new InvalidArgumentException("Unknown action «{$action}». One of: " . implode(', ', array_keys(self::ACTIONS)));
        if (! $reviewer->can($permission)) {
            throw new InvalidArgumentException("User #{$reviewer->id} lacks the permission «{$permission}».");
        }
        $suggestion = null;
        if ($needsSuggestion) {
            $suggestion = FieldSuggestion::find((int) $suggestionId)
                ?? throw new InvalidArgumentException("Suggestion #{$suggestionId} was not found.");
        }

        $lock = Cache::lock(self::LOCK, 120);
        if (! $lock->block(30)) {
            throw new InvalidArgumentException('Another review run holds the lock; try again shortly.');
        }

        $before = $suggestion ? self::state($suggestion) : null;
        $lastLog = (int) AuditLog::max('id');
        $lastSuggestion = (int) FieldSuggestion::max('id');
        $result = ['ok' => false, 'committed' => false, 'action' => $action, 'messages' => [], 'errors' => [],
            'suggestion' => null, 'made' => [], 'changes' => []];

        // What an action does outside the database is held back until the transaction's fate is known: the search
        // index (Scout writes at once, inside the transaction), and in a rehearsal the letters and the uploaded files too
        $held = new HeldIndexEngine;
        $scoutDriver = config('scout.driver');
        // the manager keeps the engine it made: forget it, or a second run of this process would write to the first run's
        app(EngineManager::class)->forgetEngines();
        app(EngineManager::class)->extend('review-held', fn () => $held);
        config(['scout.driver' => 'review-held']);
        $mailer = Mail::getFacadeRoot();
        $notifier = Notification::getFacadeRoot();
        if (! $commit) {
            // nothing of a rehearsal leaves the server, whatever the queue's driver is
            Mail::fake();
            Notification::fake();
            // a rejected note's uploads are deleted by the action: in a rehearsal from a stand-in disk
            Storage::fake('public');
        }
        $previousUser = Auth::user();
        $previousRequest = app('request');
        // the panel's refusals are flashed by the redirector into ITS session, which on the site is the database's
        // store and not the run's own: for the run it writes to the run's, or every refusal would read as a success
        $redirector = app('redirect');
        $redirectorSession = (fn () => $this->session ?? null)->call($redirector);
        DB::beginTransaction();
        try {
            $request = self::request($reviewer, $input);
            $redirector->setSession($request->session());
            try {
                $response = app()->call([app($class), $method], ['request' => $request, 'suggestion' => $suggestion]);
                [$result['messages'], $result['errors']] = self::flashed($response, $request);
            } catch (ValidationException $e) {
                $result['errors'] = collect($e->errors())->flatten()->all();
            } catch (HttpResponseException $e) {
                [$result['messages'], $result['errors']] = self::flashed($e->getResponse(), $request);
                $result['errors'] = $result['errors'] ?: ['The action was refused.'];
            } catch (HttpExceptionInterface $e) {
                $result['errors'] = [$e->getMessage() ?: 'HTTP ' . $e->getStatusCode()];
            }

            $result['ok'] = $result['errors'] === [];
            if ($suggestion) {
                $after = FieldSuggestion::find($suggestion->id);
                $result['suggestion'] = ['id' => $suggestion->id, 'before' => $before, 'after' => $after ? self::state($after) : null];
            }
            $result['made'] = FieldSuggestion::where('id', '>', $lastSuggestion)->orderBy('id')->get()
                ->map(fn (FieldSuggestion $made) => ['id' => $made->id] + self::state($made) + ['field' => $made->field_name, 'value' => $made->suggested_value])->all();
            $result['changes'] = AuditLog::where('id', '>', $lastLog)->orderBy('id')->get()
                ->map(fn (AuditLog $log) => ['log' => $log->id, 'action' => $log->action, 'record' => class_basename((string) $log->auditable_type) . ' #' . $log->auditable_id,
                    'old' => $log->old_values, 'new' => $log->new_values])->all();

            if ($commit && $result['ok']) {
                DB::commit();
                $result['committed'] = true;
            } else {
                DB::rollBack();
            }
            $result['index'] = $held->count();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            config(['scout.driver' => $scoutDriver]);
            app(EngineManager::class)->forgetEngines();
            if (! $commit) {
                Mail::swap($mailer);
                Notification::swap($notifier);
                Storage::forgetDisk('public');
            }
            $lock->release();
            if ($redirectorSession) {
                $redirector->setSession($redirectorSession);
            }
            app()->instance('request', $previousRequest);
            $previousUser ? Auth::setUser($previousUser) : Auth::forgetUser();
        }

        // only now, with the change in the database, does the index hear of it
        if ($result['committed']) {
            $held->release();
        }

        return $result;
    }

    /**
     * The suggestions waiting for a decision, oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function open(int $limit = 100): array
    {
        return FieldSuggestion::where('status', 'pending')->orderBy('id')->limit($limit)->get()
            ->map(fn (FieldSuggestion $s) => [
                'id' => $s->id,
                'kind' => $s->kind,
                'field' => $s->field_name,
                'record' => self::recordLine($s->suggestable),
                'by' => $s->credit_name ?: $s->guest_name,
                'sent' => (string) $s->created_at,
                'awaiting_reply_since' => $s->awaiting_reply_since ? (string) $s->awaiting_reply_since : null,
                'value' => mb_substr((string) $s->suggested_value, 0, 200),
            ])->all();
    }

    /**
     * One suggestion with what a reviewer needs to judge it: the record, the other record of a relation with the
     * fields a merge would decide, and the conversation.
     *
     * @return array<string, mixed>
     */
    public function show(FieldSuggestion $suggestion): array
    {
        $record = $suggestion->suggestable;
        $other = $suggestion->kind === 'relation' ? $suggestion->relationTarget() : null;
        $relation = $suggestion->kind === 'relation' ? $suggestion->relationDefinition() : null;
        $thread = $suggestion->thread;

        return [
            'id' => $suggestion->id,
            'revision' => (int) $suggestion->revision,
            'status' => $suggestion->status,
            'kind' => $suggestion->kind,
            'field' => $suggestion->field_name,
            'field_label' => $suggestion->kind === 'field' ? $suggestion->field_label : null,
            'action_label' => $relation['action'] ?? null,
            'current_value' => $suggestion->current_value,
            'suggested_value' => $suggestion->suggested_value,
            'grounds' => $suggestion->rationale_citation,
            'payload' => $suggestion->payload,
            'by' => ['name' => $suggestion->credit_name ?: $suggestion->guest_name, 'user_id' => $suggestion->user_id,
                'guest' => ! $suggestion->user_id, 'is_notified' => (bool) ($suggestion->user_id || $suggestion->notify_submitter)],
            'sent' => (string) $suggestion->created_at,
            'awaiting_reply_since' => $suggestion->awaiting_reply_since ? (string) $suggestion->awaiting_reply_since : null,
            'resolution' => $suggestion->resolution,
            'public_note' => $suggestion->public_note,
            'admin_notes' => $suggestion->admin_notes,
            'record' => $record ? self::record($record) : null,
            'other_record' => $other ? self::record($other) : null,
            'merge_fields' => $record && $other && $record::class === $other::class ? MergeComparison::rows($record, $other) : null,
            'conversation' => $thread ? $thread->messages()->orderBy('id')->get()
                ->map(fn ($m) => ['staff' => (bool) $m->is_staff, 'at' => (string) $m->created_at, 'body' => $m->body])->all() : [],
        ];
    }

    /**
     * A work, copy or person as a reviewer reads it; another kind of record by its attributes.
     *
     * @return array<string, mixed>
     */
    public static function record(Model $record, int $copies = 12): array
    {
        $base = ['type' => class_basename($record), 'id' => $record->id, 'line' => self::recordLine($record)];
        if ($record instanceof Work) {
            return $base + [
                'title' => $record->primary_title,
                'transliteration' => $record->transliteration,
                'other_titles' => collect((array) $record->alternative_titles)->pluck('title')->filter()->values()->all(),
                'author' => $record->author_label,
                'composition_date' => $record->composition_date_raw,
                'print_info' => $record->print_info,
                'description' => $record->description,
                'people' => DB::table('work_people')->where('work_id', $record->id)->orderBy('position')
                    ->get(['id', 'person_id', 'name', 'role'])->map(fn ($row) => (array) $row)->all(),
                'relations' => DB::table('work_relations')->where('work_id', $record->id)->orWhere('related_work_id', $record->id)
                    ->get(['id', 'work_id', 'related_work_id', 'type', 'note'])->map(fn ($row) => (array) $row)->all(),
                'citations' => self::citations($record),
                'copies_count' => $record->manuscripts()->count(),
                'copies' => $record->manuscripts()->orderBy('id')->limit($copies)->get()->map(fn (Manuscript $copy) => self::copy($copy))->all(),
            ];
        }
        if ($record instanceof Manuscript) {
            return $base + self::copy($record) + ['work' => $record->work ? ['id' => $record->work_id, 'title' => $record->work->primary_title, 'author' => $record->work->author_label] : null];
        }
        if ($record instanceof Person) {
            return $base + [
                'name' => $record->name,
                'other_names' => $record->aliases,
                'life_dates' => $record->life_dates_raw,
                'works' => DB::table('work_people')->where('person_id', $record->id)->join('works', 'works.id', '=', 'work_people.work_id')
                    ->limit(40)->get(['works.id', 'works.primary_title as title', 'work_people.role'])->map(fn ($row) => (array) $row)->all(),
                'copies_as_scribe_or_other' => DB::table('manuscript_people')->where('person_id', $record->id)->count(),
            ];
        }

        return $base + ['attributes' => array_filter($record->attributesToArray(), fn ($value) => $value !== null && $value !== '')];
    }

    /** @return array<string, mixed> */
    private static function copy(Manuscript $copy): array
    {
        return [
            'id' => $copy->id,
            'library' => $copy->library,
            'shelfmark' => $copy->shelfmark,
            'scribe' => $copy->scribe_name,
            'copy_date' => $copy->copy_date_raw,
            'incipit' => $copy->incipit_text,
            'explicit' => $copy->explicit_text,
            'catalogue_text' => $copy->fankhaText(),
            'citations' => self::citations($copy),
        ];
    }

    /**
     * Where the sources describe a work or a copy: the source's code with the volume and pages, as the page tools take them.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function citations(Model $record): array
    {
        return DB::table('source_entries')->join('sources', 'sources.id', '=', 'source_entries.source_id')
            ->where('citable_type', $record::class)->where('citable_id', $record->id)
            ->orderByDesc('is_primary')->orderBy('source_entries.id')->limit(30)
            ->get(['sources.code as source', 'sources.short_name', 'source_entries.volume_number as volume', 'page_start', 'page_end',
                'entry_number', 'citation_text', 'text_volume_number', 'text_page'])
            ->map(fn ($row) => array_filter((array) $row, fn ($value) => $value !== null && $value !== ''))->all();
    }

    private static function recordLine(?Model $record): ?string
    {
        if (! $record) {
            return null;
        }
        $label = match (true) {
            $record instanceof Work => $record->primary_title,
            $record instanceof Manuscript => trim($record->library . ' ' . $record->shelfmark),
            $record instanceof Person => $record->name,
            default => $record->getAttribute('title') ?? $record->getAttribute('name') ?? '',
        };

        return class_basename($record) . ' #' . $record->id . ' «' . $label . '»';
    }

    /** @return array<string, mixed> */
    private static function state(FieldSuggestion $suggestion): array
    {
        return ['status' => $suggestion->status, 'standing' => $suggestion->standing, 'resolution' => $suggestion->resolution,
            'public_note' => $suggestion->public_note, 'admin_notes' => $suggestion->admin_notes,
            'awaiting_reply_since' => $suggestion->awaiting_reply_since ? (string) $suggestion->awaiting_reply_since : null];
    }

    /** The request the panel's form would have sent, from the reviewer */
    private static function request(User $reviewer, array $input): Request
    {
        $request = Request::create('/admin/suggestions', 'POST', $input);
        $request->setUserResolver(fn () => $reviewer);
        $session = app('session')->driver('array');
        $session->start();
        // the array store is one object for the whole process: what an earlier run flashed is not this run's
        $session->flush();
        $request->setLaravelSession($session);
        app()->instance('request', $request);
        Auth::setUser($reviewer);

        return $request;
    }

    /**
     * What the action told the reviewer: its success lines and its refusals, from the response's session.
     *
     * @return array{0: string[], 1: string[]}
     */
    private static function flashed(mixed $response, Request $request): array
    {
        // the response's own session where it has one: that is where its flashes went
        $session = $response instanceof \Illuminate\Http\RedirectResponse && $response->getSession() ? $response->getSession() : $request->session();
        $messages = array_values(array_filter([(string) $session->get('success'), (string) $session->get('info')]));
        $errors = array_values(array_filter([(string) $session->get('error')]));
        if ($bag = $session->get('errors')) {
            $errors = array_merge($errors, $bag->getBag('default')->all());
        }
        // the panel's «is it one of these?» before it makes a record: nothing was made, and the run says why
        foreach (['duplicates' => 'works of this title already on the site', 'namesakes' => 'people of this name already on the site'] as $key => $what) {
            if ($ids = (array) $session->get($key)) {
                $errors[] = "Not made: {$what}: #" . implode(', #', $ids) . '. Check them; if the record is really new, run again with confirm_duplicate: true.';
            }
        }

        return [$messages, $errors];
    }
}
