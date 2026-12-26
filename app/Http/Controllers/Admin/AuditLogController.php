<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\TextNormalizer;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\EntityRedirect;
use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\ScholarlyAnnotation;
use App\Models\Subject;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Suggestions\ContributorRelations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditLogController extends Controller
{
    /** The periods of the audit log's and the activity page's filter, in days */
    public const PERIODS = ['1' => 'روز گذشته', '7' => 'هفتۀ گذشته', '30' => 'ماه گذشته', '90' => 'سه ماه گذشته', '365' => 'سال گذشته'];

    public function index(Request $request)
    {
        $action = $request->query('action');
        $type = $request->query('type');
        // whose: a user's id, «people» for every user's work, «system» for the work of no user (step 14.611)
        $who = (string) $request->query('user', '');
        $period = array_key_exists((string) $request->query('period'), self::PERIODS) ? (string) $request->query('period') : '';
        $decision = array_key_exists((string) $request->query('decision'), AuditLog::DECISIONS) || $request->query('decision') === 'all'
            ? (string) $request->query('decision') : '';

        $query = AuditLog::with('user');
        // Changes to accounts and roles hold personal data; only those who manage users see them
        if (! $request->user()->can('users.manage')) {
            $query->whereNotIn('auditable_type', [\App\Models\User::class, \App\Models\Role::class]);
        }

        // «rollback» gathers every rollback_* action
        if ($action === 'rollback') {
            $query->where('action', 'like', 'rollback%');
        } elseif ($action) {
            $query->where('action', $action);
        }

        if ($type) {
            $query->where('auditable_type', 'like', "%{$type}%");
        }

        match (true) {
            $who === 'people' => $query->whereNotNull('user_id')->whereNotIn('action', AuditLog::SYSTEM_ACTIONS),
            $who === 'system' => $query->where(fn ($q) => $q->whereNull('user_id')->orWhereIn('action', AuditLog::SYSTEM_ACTIONS)),
            ctype_digit($who) => $query->where('user_id', (int) $who),
            default => null,
        };
        if ($period) {
            $query->where('created_at', '>=', now()->subDays((int) $period));
        }
        if ($decision) {
            $query->decision($decision);
        }

        $logs = $query->latest('id')->paginate(25)->withQueryString();
        $users = self::actors();
        $filters = array_filter(['type' => $type, 'user' => $who, 'period' => $period, 'decision' => $decision]);

        return view('admin.audit_logs.index', compact('logs', 'action', 'type', 'who', 'period', 'decision', 'users', 'filters'));
    }

    /** The users who have done something the log holds, by name: the choices of the filter «کاربر». */
    public static function actors(): \Illuminate\Support\Collection
    {
        $ids = AuditLog::whereNotNull('user_id')->distinct()->pluck('user_id');

        return \App\Models\User::whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);
    }

    public function rollback(AuditLog $log, Request $request)
    {
        try {
            DB::transaction(fn () => $this->undo($log, $request));

            return back()->with('success', "تغییرات رخداد #{$log->id} با موفقیت به حالت قبل بازگردانده (Rollback) شد.");
        } catch (\Throwable $e) {
            return back()->with('error', "خطا در فرآیند بازگردانی: " . $e->getMessage());
        }
    }

    /**
     * Undoes one logged change; the caller runs it in a transaction. Also used by the suggestions
     * desk to take back an approval (see SuggestionController::reopen).
     */
    public function undo(AuditLog $log, Request $request): void
    {
        // a citation form's change (step 14.57) carries its own undo, with the entries it made again
        if ($log->auditable_type === \App\Models\SourceCitationForm::class) {
            CitationFormController::undoLog($log, $request);

            return;
        }
        // the readings a later fill of a merge recorded are undone with it (merges:lost-values, backlog item 100)
        if (empty($log->old_values) && empty($log->new_values['reading_ids'])) {
            throw new \Exception('اطلاعات وضعیت پیشین برای این رخداد موجود نیست و امکان بازگردانی وجود ندارد.');
        }
        if ($log->isRolledBack()) {
            throw new \Exception("رخداد #{$log->id} پیش‌تر بازگردانده شده است.");
        }
        if ($later = $log->laterOverlappingChange()) {
            throw new \Exception("رخداد #{$later->id} بعداً همین فیلدها را تغییر داده است؛ نخست آن را بازگردانید.");
        }

        match ($log->action) {
            'merge' => $this->rollbackMerge($log, $request),
            'verify' => $this->rollbackVerify($log, $request),
            'split' => $this->rollbackSplit($log, $request),
            'remove' => $this->rollbackRemove($log, $request),
            'update' => $this->rollbackUpdate($log, $request),
            // a copy, work or person made in the panel (backlog items 149 and 161): the record goes, with what was made for it
            'create' => $this->rollbackCreate($log, $request),
            // the people of a source's volumes, set by an approved suggestion (step 14.58)
            'volume_people' => app(\App\Suggestions\VolumeCatalogers::class)->undo($log),
            default => throw new \Exception("عملیات [{$log->action}] قابلیت بازگردانی خودکار ندارد."),
        };

        // An undone direct action of the admin (backlog item 45) is not a suggestion to review again
        $suggestion = FieldSuggestion::find($log->new_values['suggestion_id'] ?? 0);
        if ($suggestion && $suggestion->status === 'pending' && ! empty($suggestion->payload['direct'])) {
            $suggestion->update(['status' => 'undone', 'reviewed_by' => auth()->id(), 'reviewed_at' => now()]);
        }
    }

    protected function rollbackMerge(AuditLog $log, Request $request): void
    {
        $old = $log->old_values;

        // 1. Person Merge Rollback
        if (str_contains($log->auditable_type, 'Person')) {
            $target = Person::find($log->auditable_id);
            if (! $target) {
                throw new \Exception("شخص مقصد با شناسه #{$log->auditable_id} در پایگاه داده یافت نشد.");
            }

            $sourceSnapshot = $old['source_snapshot'] ?? null;
            $sourceId = $old['source_id'] ?? ($sourceSnapshot['id'] ?? null);

            if (! $sourceSnapshot || ! $sourceId) {
                throw new \Exception("اسنپ‌شات اطلاعات شخص مبدأ در این لاگ ممیزی ثبت نشده است و امکان بازگردانی خودکار وجود ندارد.");
            }

            if (Person::find($sourceId)) {
                throw new \Exception("شخص با شناسه #{$sourceId} در حال حاضر در پایگاه داده موجود است.");
            }

            // Clean snapshot for database insert
            foreach ($sourceSnapshot as $k => $v) {
                if (is_array($v)) {
                    $sourceSnapshot[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
                }
            }

            // Restore source person with exact original ID
            DB::table('people')->insert($sourceSnapshot);

            $sourceName = $sourceSnapshot['name'] ?? 'شخص بازگردانی‌شده';
            $transferredWorkIds = (array) ($old['transferred_work_ids'] ?? []);
            $transferredManuscriptIds = (array) ($old['transferred_manuscript_ids'] ?? []);
            DB::table('manuscript_people')->whereIn('id', (array) ($old['transferred_role_ids'] ?? []))->update(['person_id' => $sourceId]);
            DB::table('work_people')->whereIn('id', (array) ($old['transferred_work_role_ids'] ?? []))->update(['person_id' => $sourceId]);
            DB::table('person_periods')->whereIn('id', (array) ($old['transferred_period_ids'] ?? []))->update(['person_id' => $sourceId]);
            // ...and its open suggestions, which the merge moved to the kept person (step 14.113)
            FieldSuggestion::where('suggestable_type', Person::class)->where('suggestable_id', $target->id)
                ->whereIn('id', (array) ($old['suggestion_ids'] ?? []))->update(['suggestable_id' => $sourceId]);
            // ...and its entries in the sources, with the ties the merge dropped as doubles (step 14.193)
            DB::table('source_entries')->where('citable_type', Person::class)->where('citable_id', $target->id)
                ->whereIn('id', (array) ($old['moved_source_entry_ids'] ?? []))->update(['citable_id' => $sourceId]);
            foreach ((array) ($old['dropped_source_entries'] ?? []) as $row) {
                DB::table('source_entries')->insertOrIgnore($row);
            }

            // Logs written before the pivots existed list only primary links
            $primaryWorkIds = (array) ($old['primary_work_ids'] ?? $transferredWorkIds);
            $primaryManuscriptIds = (array) ($old['primary_manuscript_ids'] ?? $transferredManuscriptIds);
            $collapsedWorkIds = (array) ($old['collapsed_work_ids'] ?? []);
            $collapsedManuscriptIds = (array) ($old['collapsed_manuscript_ids'] ?? []);

            // Revert works
            $authors = fn () => DB::table('work_people')->where('role', WorkPerson::AUTHOR);
            $authors()->where('person_id', $target->id)
                ->whereIn('work_id', array_diff($transferredWorkIds, $collapsedWorkIds))
                ->update(['person_id' => $sourceId]);
            foreach ($collapsedWorkIds as $workId) {
                if ($authors()->where('work_id', $workId)->where('person_id', $sourceId)->doesntExist()) {
                    $position = (int) $authors()->where('work_id', $workId)->max('position') + 1;
                    DB::table('work_people')->insert(['work_id' => $workId, 'person_id' => $sourceId, 'role' => WorkPerson::AUTHOR, 'position' => $position]);
                }
            }
            if (! empty($primaryWorkIds)) {
                Work::whereIn('id', $primaryWorkIds)->where('author_id', $target->id)->update(['author_id' => $sourceId]);
            }
            // A bulk de-duplication left the printed names alone, so the rollback does too
            $restoreNames = empty($old['kept_printed_names']);
            if ($restoreNames) {
                Work::whereIn('id', $transferredWorkIds)->where('has_other_authors', false)
                    ->whereRaw("(SELECT COUNT(*) FROM work_people wa WHERE wa.work_id = works.id AND wa.role = 'author') = 1")
                    ->update(['author_name' => $sourceName]);
            }

            // Revert manuscripts
            $scribes = fn () => DB::table('manuscript_people')->where('role', ManuscriptPerson::SCRIBE);
            $scribes()->where('person_id', $target->id)
                ->whereIn('manuscript_id', array_diff($transferredManuscriptIds, $collapsedManuscriptIds))
                ->update(['person_id' => $sourceId]);
            foreach ($collapsedManuscriptIds as $manuscriptId) {
                if ($scribes()->where('manuscript_id', $manuscriptId)->where('person_id', $sourceId)->doesntExist()) {
                    $position = (int) $scribes()->where('manuscript_id', $manuscriptId)->max('position') + 1;
                    DB::table('manuscript_people')->insert(['manuscript_id' => $manuscriptId, 'person_id' => $sourceId, 'role' => ManuscriptPerson::SCRIBE, 'position' => $position]);
                }
            }
            if (! empty($primaryManuscriptIds)) {
                Manuscript::whereIn('id', $primaryManuscriptIds)->where('scribe_id', $target->id)->update(['scribe_id' => $sourceId]);
            }
            if ($restoreNames) {
                Manuscript::whereIn('id', $transferredManuscriptIds)->where('has_other_scribes', false)
                    ->whereRaw("(SELECT COUNT(*) FROM manuscript_people ms WHERE ms.manuscript_id = manuscripts.id AND ms.role = 'scribe') = 1")
                    ->update(['scribe_name' => $sourceName]);
            }

            Work::normalizeContributorPositions($transferredWorkIds);
            Manuscript::normalizeContributorPositions($transferredManuscriptIds);

            // The fields the merge decided go back, its name included (backlog items 46 and 90)
            \App\Suggestions\MergeComparison::undo($target, $old['fields'] ?? []);
            $wrongNames = array_values(array_diff((array) ($target->wrong_names ?? []), (array) ($log->new_values['added_wrong_names'] ?? [])));

            // Recount works & manuscripts for target, and drop the aliases and misspelt forms this merge added
            $targetWorks = $target->authoredWorks()->count();
            $targetManuscripts = $target->scribedManuscripts()->count();
            $addedAliases = $this->aliasesToDropOnRollback($log);
            $target->update([
                'works_count' => $targetWorks,
                'manuscripts_count' => $targetManuscripts,
                'is_author' => $targetWorks > 0,
                'is_scribe' => $targetManuscripts > 0,
                'aliases' => array_values(array_diff((array) ($target->aliases ?? []), $addedAliases)),
                'wrong_names' => $wrongNames ?: null,
                // ...and the authority ids it added (step 14.522)
                'authority_ids' => array_diff_assoc((array) ($target->authority_ids ?? []), (array) ($log->new_values['added_authority_ids'] ?? [])) ?: null,
            ]);

            // Recount works & manuscripts for restored source
            $sourceWorks = $authors()->where('person_id', $sourceId)->count();
            $sourceManuscripts = $scribes()->where('person_id', $sourceId)->count();
            Person::where('id', $sourceId)->update([
                'works_count' => $sourceWorks,
                'manuscripts_count' => $sourceManuscripts,
                'is_author' => $sourceWorks > 0,
                'is_scribe' => $sourceManuscripts > 0,
            ]);

            // Sync Meilisearch
            Work::whereIn('id', $transferredWorkIds)->searchable();
            Manuscript::whereIn('id', $transferredManuscriptIds)->searchable();
            if (method_exists($target, 'searchable')) {
                $target->searchable();
            }
            $restoredPerson = Person::find($sourceId);
            if ($restoredPerson) {
                // in the statement model the person's entity stands on its own again (step 14.845)
                app(\App\Statements\Gateway::class)->recordRestored($restoredPerson);
            }
            if ($restoredPerson && method_exists($restoredPerson, 'searchable')) {
                $restoredPerson->searchable();
            }

            // Remove entity redirect
            EntityRedirect::removeRedirect('people', (int) $sourceId);

            // A merge approved from a suggestion reopens it
            if ($suggestionId = $log->new_values['suggestion_id'] ?? null) {
                FieldSuggestion::whereKey($suggestionId)->update(['status' => 'pending', 'resolution' => null, 'reviewed_by' => null, 'reviewed_at' => null]);
            }

            // Audit log of rollback
            AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => Person::class,
                'auditable_id' => $target->id,
                'action' => 'rollback_merge',
                'old_values' => ['rolled_back_log_id' => $log->id, 'target_id' => $target->id],
                'new_values' => ['restored_person_id' => $sourceId, 'restored_person_name' => $sourceName],
                'ip_address' => $request->ip(),
            ]);

            return;
        }

        // 2. Subject Merge Rollback
        if (str_contains($log->auditable_type, 'Subject')) {
            $target = Subject::find($log->auditable_id);
            if (! $target) {
                throw new \Exception("موضوع مقصد با شناسه #{$log->auditable_id} در پایگاه داده یافت نشد.");
            }

            $sourceSnapshot = $old['source_snapshot'] ?? null;
            $sourceId = $old['source_id'] ?? ($sourceSnapshot['id'] ?? null);

            if (! $sourceSnapshot || ! $sourceId) {
                throw new \Exception("اسنپ‌شات اطلاعات موضوع مبدأ در این لاگ ممیزی ثبت نشده است.");
            }

            if (Subject::find($sourceId)) {
                throw new \Exception("موضوع با شناسه #{$sourceId} در حال حاضر در پایگاه داده موجود است.");
            }

            // Restore source subject
            DB::table('subjects')->insert($sourceSnapshot);

            $transferredWorkIds = (array) ($old['transferred_work_ids'] ?? []);
            $transferredChildrenIds = (array) ($old['transferred_children_ids'] ?? []);

            // Revert pivot works
            if (! empty($transferredWorkIds)) {
                DB::table('subject_work')
                    ->where('subject_id', $target->id)
                    ->whereIn('work_id', $transferredWorkIds)
                    ->delete();

                $inserts = array_map(fn ($wid) => [
                    'subject_id' => $sourceId,
                    'work_id' => $wid,
                ], $transferredWorkIds);

                DB::table('subject_work')->insert($inserts);
            }

            // Revert children
            if (! empty($transferredChildrenIds)) {
                Subject::whereIn('id', $transferredChildrenIds)
                    ->where('parent_id', $target->id)
                    ->update(['parent_id' => $sourceId]);
            }

            // Recount works
            $target->update(['works_count' => DB::table('subject_work')->where('subject_id', $target->id)->count()]);
            Subject::where('id', $sourceId)->update(['works_count' => DB::table('subject_work')->where('subject_id', $sourceId)->count()]);

            // Remove entity redirect
            EntityRedirect::removeRedirect('subjects', (int) $sourceId);

            // Audit log of rollback
            AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => Subject::class,
                'auditable_id' => $target->id,
                'action' => 'rollback_merge',
                'old_values' => ['rolled_back_log_id' => $log->id, 'target_id' => $target->id],
                'new_values' => ['restored_subject_id' => $sourceId, 'restored_subject_name' => $sourceSnapshot['name'] ?? ''],
                'ip_address' => $request->ip(),
            ]);

            return;
        }

        // A merge of two sources in the panel (step 14.50), undone from the snapshot it logged
        if ($log->auditable_type === \App\Models\Source::class) {
            SourceMergeController::undoLog($log, $request);

            return;
        }

        // 3. Library merge approved from a suggestion (see LibraryMerger)
        if ($log->auditable_type === \App\Models\Library::class) {
            $target = \App\Models\Library::find($log->auditable_id)
                ?? throw new \Exception("کتابخانۀ مقصد با شناسه #{$log->auditable_id} یافت نشد.");
            $restored = app(\App\Suggestions\LibraryMerger::class)->undoMerge($target, $old);

            if ($suggestionId = $log->new_values['suggestion_id'] ?? null) {
                FieldSuggestion::whereKey($suggestionId)->update(['status' => 'pending', 'resolution' => null, 'reviewed_by' => null, 'reviewed_at' => null]);
            }
            AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => \App\Models\Library::class,
                'auditable_id' => $target->id,
                'action' => 'rollback_merge',
                'old_values' => ['rolled_back_log_id' => $log->id, 'target_id' => $target->id],
                'new_values' => ['restored_library_id' => $restored->id, 'restored_library_name' => $restored->name],
                'ip_address' => $request->ip(),
            ]);

            return;
        }

        // 4. Manuscript or work merge approved from the suggestions desk (see RecordMerger)
        if (in_array($log->auditable_type, [Manuscript::class, Work::class], true)) {
            $target = $log->auditable_type::find($log->auditable_id)
                ?? throw new \Exception("رکورد ماندنی با شناسه #{$log->auditable_id} یافت نشد.");
            $merger = app(\App\Suggestions\RecordMerger::class);
            $restored = $target instanceof Work ? $merger->undoWorkMerge($target, $old) : $merger->undoManuscriptMerge($target, $old);
            // the removed copy's place, kept on the target by the merge (step 14.713)
            if ($target instanceof Manuscript && ($former = $log->new_values['former_location'] ?? null)) {
                $target->refresh();
                \App\Support\FormerLocation::remove($target, $former);
                $target->save();
            }

            if ($suggestionId = $log->new_values['suggestion_id'] ?? null) {
                FieldSuggestion::whereKey($suggestionId)->update(['status' => 'pending', 'resolution' => null, 'reviewed_by' => null, 'reviewed_at' => null]);
            }
            AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => $log->auditable_type,
                'auditable_id' => $target->id,
                'action' => 'rollback_merge',
                'old_values' => ['rolled_back_log_id' => $log->id, 'target_id' => $target->id],
                'new_values' => ['restored_id' => $restored->id],
                'ip_address' => $request->ip(),
            ]);

            return;
        }

        throw new \Exception("مدل مورد نظر برای بازگردانی ادغام شناسایی نشد.");
    }

    /**
     * Aliases a person merge added, minus any that also belong to a source of another
     * merge into the same target that is still in effect.
     */
    protected function aliasesToDropOnRollback(AuditLog $log): array
    {
        $added = (array) ($log->new_values['added_aliases'] ?? []);
        if (empty($added)) {
            return [];
        }

        $rolledBackIds = AuditLog::where('auditable_type', Person::class)
            ->where('auditable_id', $log->auditable_id)
            ->where('action', 'rollback_merge')
            ->get()
            ->map(fn($l) => $l->old_values['rolled_back_log_id'] ?? null)
            ->filter()
            ->all();

        $stillMergedNames = AuditLog::where('auditable_type', Person::class)
            ->where('auditable_id', $log->auditable_id)
            ->where('action', 'merge')
            ->where('id', '!=', $log->id)
            ->whereNotIn('id', $rolledBackIds)
            ->get()
            ->flatMap(function ($l) {
                $snapshot = $l->old_values['source_snapshot'] ?? [];
                $aliases = $snapshot['aliases'] ?? [];
                if (is_string($aliases)) {
                    $aliases = json_decode($aliases, true) ?: [];
                }

                return array_merge([$snapshot['name'] ?? ''], (array) $aliases);
            })
            ->map(fn($n) => TextNormalizer::normalize($n))
            ->all();

        return array_values(array_filter(
            $added,
            fn($alias) => ! in_array(TextNormalizer::normalize($alias), $stillMergedNames, true)
        ));
    }

    protected function rollbackVerify(AuditLog $log, Request $request): void
    {
        $modelClass = $log->auditable_type;
        $target = $modelClass::find($log->auditable_id);

        if (! $target) {
            throw new \Exception("رکورد هدف جهت بازگردانی فیلد یافت نشد.");
        }

        $old = $log->old_values ?? [];
        // An added scribe or author is one pivot row; "contributors" only records the list before
        unset($old['contributors'], $old['people_roles'], $old['relations'], $old['text_relations']);
        // the two texts of related works are no longer columns of the work (step 14.285): an earlier change of one is not put back
        if ($target instanceof \App\Models\Work) {
            unset($old['related_work'], $old['commentaries_and_glosses']);
        }
        // «Two copies, not one» took a possibly_same link away (step 14.16): it comes back
        if ($removedRelations = $old['removed_record_relations'] ?? null) {
            unset($old['removed_record_relations']);
            DB::table($removedRelations['table'])->insertOrIgnore($removedRelations['rows']);
            // ...as do the rows of a wrong relation's removal (step 14.689); a «part» among them is searched again
            if ($removedRelations['table'] === 'work_relations') {
                \App\Suggestions\RecordRelations::partsChanged(array_merge(array_column($removedRelations['rows'], 'work_id'), array_column($removedRelations['rows'], 'related_work_id')));
            }
        }
        // a period of a person's life a reviewer corrected or removed (step 14.689) comes back as it was
        if ($period = $old['person_period'] ?? null) {
            unset($old['person_period']);
            DB::table('person_periods')->updateOrInsert(['id' => $period['id']], array_diff_key($period, ['id' => 0]));
        }
        // A removed person of a work (relation person_role_removed) comes back with its id
        if ($removedRole = $old['removed_person_role'] ?? null) {
            unset($old['removed_person_role']);
            // ...or of a copy (step 14.689)
            DB::table($target instanceof \App\Models\Manuscript ? 'manuscript_people' : 'work_people')->insertOrIgnore($removedRole);
        }
        // Texts taken again at the corrected place (step 13.6) go back first, the entry's address after them
        foreach ($old['retexts'] ?? [] as $retext) {
            \App\Models\SourceEntry::find($retext['id'])?->forceFill(array_diff_key($retext, ['id' => 0]))->save();
        }
        unset($old['retexts']);
        // an entry made in a printed catalogue when its shelfmark was taken from it (step 14.554) goes
        if ($addedEntry = $log->new_values['added_source_entry'] ?? null) {
            \App\Models\SourceEntry::whereKey($addedEntry)->delete();
        }
        // a column of a source's volume or of a volume's part (step 14.689)
        if ($child = $old['source_child'] ?? null) {
            unset($old['source_child']);
            if (in_array($child['class'], [\App\Models\SourceVolume::class, \App\Models\CatalogVolumePart::class], true)) {
                $child['class']::whereKey($child['id'])->update(is_array($child['value']) ? $child['value'] : [$child['column'] => $child['value']]);
            }
        }
        // a work's numbered incipit or explicit (step 14.689) is a row of its own: its text goes back there
        if ($excerpt = $old['work_excerpt'] ?? null) {
            unset($old['work_excerpt']);
            \App\Models\TextExcerpt::whereKey($excerpt['id'])->update(['text' => $excerpt['text']]);
        }
        // A corrected entry in another source (step 13.3) is a row of its own: its earlier columns go back there
        if ($entry = $old['source_entry'] ?? null) {
            unset($old['source_entry']);
            if ($restored = \App\Models\SourceEntry::find($entry['id'])) {
                $restored->forceFill(array_diff_key($entry, ['id' => 0]))->save();
            }
        }
        // A copy's typed note is a row of its own too (steps 14.264, 14.318): an added one goes, a removed one comes
        // back with its id, a changed one gets its text and type back
        if (array_key_exists('notes', $old)) {
            $before = $old['notes'];
            $after = $log->new_values['notes'] ?? [];
            unset($old['notes']);
            if (! $before) {
                \App\Models\ManuscriptNote::whereKey($after['id'] ?? 0)->where('manuscript_id', $target->id)->delete();
            } elseif (! empty($after['removed'])) {
                (new \App\Models\ManuscriptNote)->forceFill($before + ['manuscript_id' => $target->id,
                    'position' => (int) \App\Models\ManuscriptNote::where('manuscript_id', $target->id)->max('position') + 1])->save();
            } else {
                \App\Models\ManuscriptNote::whereKey($before['id'])->where('manuscript_id', $target->id)->first()?->forceFill(array_diff_key($before, ['id' => 0]))->save();
            }
            $target->unsetRelation('notes');
        }
        // A value of the copy's «مجموعه» (step 14.330) is in the collection's record: its earlier value and basis go
        // back there, and a field that was derived from the treatises is derived again
        if ($collection = $old['collection'] ?? null) {
            unset($old['collection']);
            if ($restored = \App\Models\ManuscriptCollection::find($collection['id'])) {
                $basis = $restored->basis ?? [];
                if ($collection['basis'] ?? null) {
                    $basis[$collection['field']] = $collection['basis'];
                } else {
                    unset($basis[$collection['field']]);
                }
                $restored->forceFill(array_diff_key($collection, ['id' => 0, 'field' => 0, 'basis' => 0]) + ['basis' => $basis ?: null])->save();
                \App\Support\Collections::derive([$restored->id]);
                \App\Support\Collections::reindex([$restored->id]);
            }
        }
        // ...and before step 13.3, a catalogue reference (backlog item 51): its entry, copied from it, goes back (the
        // reference's own table went in step 14.382)
        if ($reference = $old['catalog_reference'] ?? null) {
            unset($old['catalog_reference']);
            $columns = array_diff_key($reference, ['id' => 0]);
            if (array_key_exists('source', $columns)) {
                $columns['origin'] = array_flip([\App\Models\SourceEntry::ORIGIN_MATCH => 'ai_match', \App\Models\SourceEntry::ORIGIN_MANUAL => 'manual', \App\Models\SourceEntry::ORIGIN_FANKHA_CITATION => 'fankha'])[$columns['source']] ?? \App\Models\SourceEntry::ORIGIN_MANUAL;
            }
            \App\Models\SourceEntry::where('legacy_type', 'catalog_reference')->where('legacy_id', $reference['id'])
                ->update(array_intersect_key($columns, array_flip(['volume_number', 'page_start', 'page_end', 'origin', 'status', 'reviewed_by', 'reviewed_at'])));
        }
        // A relation with a work that has no record (step 14.280): the added row goes, a removed one comes back
        if ($textRelation = $log->new_values['added_text_relation'] ?? null) {
            DB::table('work_text_relations')->where('id', $textRelation)->delete();
        }
        if ($removedText = $old['removed_text_relation'] ?? null) {
            unset($old['removed_text_relation']);
            DB::table('work_text_relations')->insertOrIgnore($removedText);
        }
        // a work's subjects or languages a reviewer wrote: the links go back with the wording (step 14.415)
        $termLinks = $old['term_links'] ?? null;
        unset($old['term_links']);
        // a copy's script links a reviewer's «نوع خط» rewrote (step 14.477) go back with the wording
        $scriptLinks = $old['script_links'] ?? null;
        unset($old['script_links']);
        if ($relationRow = $log->new_values['added_record_relation'] ?? null) {
            $made = $relationRow['table'] === 'work_relations' ? DB::table('work_relations')->where('id', $relationRow['id'])->value('work_id') : null;
            DB::table($relationRow['table'])->where('id', $relationRow['id'])->delete();
            // a part taken off its whole is searched by its own author, subject and language again (step 14.308)
            if ($made) {
                \App\Suggestions\RecordRelations::partsChanged([$made]);
            }
        }
        if ($roleId = $log->new_values['added_person_role'] ?? null) {
            ($target instanceof \App\Models\Work ? \App\Models\WorkPerson::class : \App\Models\ManuscriptPerson::class)::whereKey($roleId)->delete();
        }
        if ($added = $log->new_values['added_contributor'] ?? null) {
            // A log from before step 13.151 names the old table; the row is in the people table now
            $legacy = ContributorRelations::LEGACY_TABLES[$added['table']] ?? null;
            DB::table($legacy[0] ?? $added['table'])->where('id', $added['id'] + ($legacy ? ContributorRelations::LEGACY_ID_OFFSET : 0))->delete();
            Person::find($added['person_id'])?->recountContributions();
        }
        $previousAuthor = $target->author_id ?? null;
        $previousScribe = $target->scribe_id ?? null;
        $previousWork = $target instanceof Manuscript ? $target->work_id : null;
        $previousLibrary = $target instanceof Manuscript ? $target->library_id : null;
        // the record's place in Fankha goes back in its Fankha entry, which its columns follow (step 14.396)
        $old = \App\Sources\RecordEntries::restore($target, $old);
        // a copy's incipits and explicits are rows (step 14.544): they go back there, and the columns follow them
        $old = $this->restoreExcerpts($target, $old, $log);
        // The metadata goes back list by list: only what this change wrote, so a later change of another list of the
        // same column (the explicit after the incipit) stays (step 14.423)
        if (array_key_exists('metadata', $old)) {
            $before = is_string($old['metadata']) ? (json_decode($old['metadata'], true) ?: []) : (array) ($old['metadata'] ?? []);
            $now = (array) ($target->metadata ?? []);
            foreach (AuditLog::changedMetadata($log->old_values['metadata'] ?? null, $log->new_values['metadata'] ?? null) as $key) {
                // the lists of before step 14.544 went back to the rows above
                if ($target instanceof Manuscript && in_array($key, \App\Support\CopyExcerpts::META, true)) {
                    continue;
                }
                if (array_key_exists($key, $before)) {
                    $now[$key] = $before[$key];
                } else {
                    unset($now[$key]);
                }
            }
            $old['metadata'] = $now;
        }
        // one language's form of a name, written apart from the record's column (LocalForms, step 14.657)
        if ($translation = $old['translation'] ?? null) {
            unset($old['translation']);
            $target->setTranslation($translation['field'], $translation['locale'], $translation['value'], auth()->id());
        }
        // a translation of a text a person corrected (LocalForms::writeTranslation, step 14.669)
        if ($machine = $old['machine_translation'] ?? null) {
            unset($old['machine_translation']);
            \App\Suggestions\LocalForms::restoreTranslation($machine);
        }
        if ($old) {
            $target->forceFill($old)->save();
        }
        if ($target instanceof Manuscript) {
            $target->excerptRowsWritten = false;
        }
        if (is_array($scriptLinks) && $target instanceof Manuscript) {
            \App\Support\CopyScripts::restore($target->id, $scriptLinks);
            $target->searchable();
        }
        if ($termLinks && $target instanceof Work) {
            \App\Support\WorkTerms::restore($target, $termLinks);
            $target->searchable();
        }
        // A manuscript moved between works: both works' counts change back
        if ($previousWork && array_key_exists('work_id', $old)) {
            foreach (array_unique([$previousWork, $old['work_id']]) as $workId) {
                Work::find($workId)?->update(['manuscripts_count' => Manuscript::where('work_id', $workId)->count()]);
            }
        }

        // A manuscript moved to another library: both libraries' counts change back, and a library
        // the approval created goes if nothing else uses it
        if (array_key_exists('library_id', $old)) {
            \App\Suggestions\ManuscriptLocation::recountLibraries([$previousLibrary, $old['library_id']]);
        }
        // A renamed library: the copies of its name on manuscripts follow
        // ...and so does its city (step 14.689)
        if ($target instanceof \App\Models\Library && (array_key_exists('name', $old) || array_key_exists('city', $old))) {
            $target->syncManuscriptCopies();
        }
        if ($createdLibrary = \App\Models\Library::find($log->new_values['created_library_id'] ?? 0)) {
            if (Manuscript::where('library_id', $createdLibrary->id)->doesntExist() && $createdLibrary->catalogVolumes()->doesntExist()) {
                $createdLibrary->delete();
            }
        }

        if (method_exists($target, 'searchable')) {
            $target->searchable();
        }

        // Logs written since the per-field desk carry their suggestion id; older ones fall back to the latest match
        // A reviewer's direct edit has no suggestion behind it
        $directEdit = ! empty($log->new_values['direct_edit']);
        $suggestionId = $log->new_values['suggestion_id'] ?? null;
        $suggestion = match (true) {
            $directEdit => null,
            (bool) $suggestionId => FieldSuggestion::find($suggestionId),
            default => FieldSuggestion::where('suggestable_type', $log->auditable_type)
                ->where('suggestable_id', $log->auditable_id)
                ->where('status', 'approved')
                ->latest('id')
                ->first(),
        };

        if (! $directEdit) {
            ScholarlyAnnotation::where('annotatable_type', $log->auditable_type)
                ->where('annotatable_id', $log->auditable_id)
                ->when($suggestionId, fn ($q) => $q->where('suggestion_id', $suggestionId))
                ->latest('id')
                ->first()
                ?->delete();
        }

        // Readings the approval changed: the adopted reading it demoted, or the value a typo fix corrected
        if ($demoted = $log->new_values['demoted'] ?? null) {
            FieldSuggestion::whereKey($demoted['id'])->update(['standing' => $demoted['standing'], 'superseded_by' => null]);
        }
        if ($edited = $log->new_values['edited_reading'] ?? null) {
            FieldSuggestion::whereKey($edited['id'])->update(['applied_value' => $edited['applied_value']]);
        }

        // An unlinked catalog name that a newly linked primary person replaced
        if ($row = $log->new_values['removed_name_row'] ?? null) {
            $table = $row['table'];
            unset($row['table']);
            if ($legacy = ContributorRelations::LEGACY_TABLES[$table] ?? null) {
                $table = $legacy[0];
                $row = ['id' => $row['id'] + ContributorRelations::LEGACY_ID_OFFSET, 'role' => $legacy[2]] + $row;
            }
            DB::table($table)->insertOrIgnore($row);
        }

        if (array_key_exists('author_id', $old)) {
            foreach (array_unique(array_filter([$previousAuthor, $old['author_id']])) as $personId) {
                Person::find($personId)?->recountContributions();
            }
        }

        // A scribe link changed: recount both people, and drop a person the approval created if nothing else uses it
        if (array_key_exists('scribe_id', $old)) {
            foreach (array_unique(array_filter([$previousScribe, $old['scribe_id']])) as $personId) {
                Person::find($personId)?->recountContributions();
            }
            $resolution = $suggestion?->resolution ?? [];
            if (($resolution['person_action'] ?? null) === 'create' && ($created = Person::find($resolution['person_id']))) {
                if ($created->scribedManuscripts()->doesntExist() && $created->authoredWorks()->doesntExist()) {
                    $created->delete();
                }
            }
        }

        // the marks on the sources' text follow the readings back (step 14.762): the rolled back one's go, a demoted one's return
        $marked = array_filter([$suggestion?->id, $demoted['id'] ?? null]);
        if (! empty($log->new_values['promoted'])) {
            $suggestion?->update(['standing' => 'alternative', 'superseded_by' => null, 'resolution' => ['applied' => false]]);
            $suggestion = null;
        }
        // another title's suggestion goes back under the field it was sent for (step 14.286)
        $suggestion?->update(['status' => 'pending', 'standing' => null, 'applied_value' => null, 'superseded_by' => null, 'resolution' => null, 'reviewed_by' => null, 'reviewed_at' => null]
            + (isset($suggestion->resolution['field_was']) ? ['field_name' => $suggestion->resolution['field_was']] : []));

        foreach ($marked as $id) {
            \App\Suggestions\TextMarks::sync(FieldSuggestion::find($id));
        }

        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => $log->auditable_type,
            'auditable_id' => $log->auditable_id,
            'action' => 'rollback_verify',
            'old_values' => $log->new_values + ['rolled_back_log_id' => $log->id],
            'new_values' => $log->old_values,
            'ip_address' => $request->ip(),
        ]);
    }

    /** A work or person split from a suggestion (see RecordSplitter): what moved goes back and the new record goes. */
    protected function rollbackSplit(AuditLog $log, Request $request): void
    {
        app(\App\Suggestions\RecordSplitter::class)->undo($log->auditable_type, $log->auditable_id, $log->old_values);

        if ($suggestionId = $log->new_values['suggestion_id'] ?? null) {
            FieldSuggestion::whereKey($suggestionId)->update(['status' => 'pending', 'resolution' => null, 'reviewed_by' => null, 'reviewed_at' => null]);
        }
        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => $log->auditable_type,
            'auditable_id' => $log->auditable_id,
            'action' => 'rollback_split',
            'old_values' => ['rolled_back_log_id' => $log->id],
            'new_values' => ['removed_id' => $log->old_values['created_id'] ?? null],
            'ip_address' => $request->ip(),
        ]);
    }

    /** A redundant record deleted from a suggestion (see RecordRemover) comes back with its id. */
    protected function rollbackRemove(AuditLog $log, Request $request): void
    {
        $restored = app(\App\Suggestions\RecordRemover::class)->undo($log->auditable_type, $log->old_values);

        if ($suggestionId = $log->new_values['suggestion_id'] ?? null) {
            FieldSuggestion::whereKey($suggestionId)->update(['status' => 'pending', 'resolution' => null, 'reviewed_by' => null, 'reviewed_at' => null]);
        }
        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => $log->auditable_type,
            'auditable_id' => $restored->id,
            'action' => 'rollback_remove',
            'old_values' => ['rolled_back_log_id' => $log->id],
            'new_values' => ['restored_id' => $restored->id],
            'ip_address' => $request->ip(),
        ]);
    }

    /** A copy, work or person made in the panel (ManuscriptCreator, RecordCreator) is removed, with what was made for it. */
    protected function rollbackCreate(AuditLog $log, Request $request): void
    {
        $log->auditable_type === \App\Models\Manuscript::class
            ? app(\App\Suggestions\ManuscriptCreator::class)->undo($log)
            : app(\App\Suggestions\RecordCreator::class)->undo($log);

        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => $log->auditable_type,
            'auditable_id' => $log->auditable_id,
            'action' => 'rollback_create',
            'old_values' => ['rolled_back_log_id' => $log->id],
            'new_values' => ['removed' => $log->old_values['created'] ?? null],
            'ip_address' => $request->ip(),
        ]);
    }

    /**
     * A copy's incipits and explicits (backlog item 177, step 14.544): rows a change wrote (its «excerpts») go back one
     * by one, and a list a change of before the rows wrote in the metadata goes back whole as the rows of its kind.
     * The columns of the log then take the rows' text, and the save leaves the rows as they are.
     */
    private function restoreExcerpts(\Illuminate\Database\Eloquent\Model $target, array $old, AuditLog $log): array
    {
        if (! $target instanceof Manuscript) {
            return $old;
        }
        $kinds = [];
        if (array_key_exists('excerpts', $old)) {
            \App\Support\CopyExcerpts::restore($target, (array) $old['excerpts'], (array) ($log->new_values['excerpts'] ?? []));
            foreach (array_merge((array) $old['excerpts'], (array) ($log->new_values['excerpts'] ?? [])) as $row) {
                isset($row['kind']) && $kinds[$row['kind']] = true;
            }
            unset($old['excerpts']);
        }
        if (array_key_exists('metadata', $old)) {
            $before = is_string($old['metadata']) ? (json_decode($old['metadata'], true) ?: []) : (array) ($old['metadata'] ?? []);
            foreach (AuditLog::changedMetadata($log->old_values['metadata'] ?? null, $log->new_values['metadata'] ?? null) as $key) {
                if ($kind = array_search($key, \App\Support\CopyExcerpts::META, true)) {
                    \App\Support\CopyExcerpts::restoreList($target, $kind, $before[$key] ?? []);
                    $kinds[$kind] = true;
                }
            }
        }
        foreach (\App\Support\CopyExcerpts::COLUMNS as $kind => $column) {
            if (isset($kinds[$kind]) || array_key_exists($column, $old)) {
                $kinds && $old[$column] = \App\Support\CopyExcerpts::joined($target, $kind);
            }
        }
        if ($kinds) {
            $target->excerptRowsWritten = true;
        }

        return $old;
    }

    protected function rollbackUpdate(AuditLog $log, Request $request): void
    {
        $modelClass = $log->auditable_type;
        $target = $modelClass::find($log->auditable_id);

        if (! $target) {
            throw new \Exception("رکورد هدف جهت بازگردانی یافت نشد.");
        }

        $old = $log->old_values ?? [];
        \App\Models\FieldSuggestion::whereIn('id', (array) ($log->new_values['reading_ids'] ?? []))->where('standing', 'alternative')->delete();
        // a source's catalogers are a list of ids, not a column (step 14.478, item 41)
        if ($target instanceof \App\Models\Source && array_key_exists('catalogers', $old)) {
            $target->syncCatalogers((array) $old['catalogers']);
            unset($old['catalogers']);
        }
        // a copy's incipits and explicits are rows (step 14.544); the whole metadata of the log keeps no list of them
        $old = $this->restoreExcerpts($target, $old, $log);
        if ($target instanceof Manuscript && isset($old['metadata'])) {
            $metadata = is_string($old['metadata']) ? (json_decode($old['metadata'], true) ?: []) : (array) $old['metadata'];
            $old['metadata'] = array_diff_key($metadata, array_flip(\App\Support\CopyExcerpts::META));
        }
        $target->forceFill(\App\Sources\RecordEntries::restore($target, $old))->save();
        if ($target instanceof Manuscript) {
            $target->excerptRowsWritten = false;
        }
        if ($target instanceof \App\Models\Library) {
            $target->syncManuscriptCopies();
        }

        if (method_exists($target, 'searchable')) {
            $target->searchable();
        }

        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => $log->auditable_type,
            'auditable_id' => $log->auditable_id,
            'action' => 'rollback_update',
            'old_values' => $log->new_values + ['rolled_back_log_id' => $log->id],
            'new_values' => $log->old_values,
            'ip_address' => $request->ip(),
        ]);
    }
}
