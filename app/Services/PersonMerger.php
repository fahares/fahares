<?php

namespace App\Services;

use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\EntityRedirect;
use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Suggestions\MergeComparison;
use Illuminate\Support\Facades\DB;

/**
 * Merges a duplicate person into the record that is kept: moves every author and scribe link,
 * keeps the source name as a parallel name, logs a rollback-ready audit entry and leaves a 301
 * redirect. Used by the admin merge tool and by data-repair commands.
 */
class PersonMerger
{
    /**
     * @param bool $keepPrintedNames leave author_name / scribe_name as the catalog printed them (bulk de-duplication),
     *                               instead of writing the kept record's name on single-person records (the admin tool)
     * @param array|null $fields the admin's choice for each field the two hold differently, the removed name included
     *                           (MergeComparison, backlog items 46 and 90); a field not chosen takes the default
     */
    public function merge(Person $source, Person $target, ?int $userId = null, ?string $ip = null, array $extraNewValues = [], bool $keepPrintedNames = false, ?array $fields = null): AuditLog
    {
        return DB::transaction(function () use ($source, $target, $userId, $ip, $extraNewValues, $keepPrintedNames, $fields) {
            // Capture snapshot of source person before changes
            $sourceSnapshot = $source->getAttributes();
            foreach ($sourceSnapshot as $k => $v) {
                if (is_array($v)) {
                    $sourceSnapshot[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
                }
            }

            \App\Suggestions\ReviewedLock::check($source, ['*'], 'folding it into #' . $target->id);
            // The fields first: a name taken from the removed record is the one written on its works below
            $compared = MergeComparison::apply($source, $target, $fields);
            \App\Suggestions\ReviewedLock::check($target, array_keys($target->getDirty()), 'taking the fields of #' . $source->id);
            $nameChoice = $compared['choices']['name'] ?? MergeComparison::ALIAS;
            ['aliases' => $addedAliases, 'wrong' => $addedWrongNames] = $this->collectNewNames($source, $target, $nameChoice);
            if ($nameChoice === MergeComparison::TAKE) {
                $compared['before']['name'] = $target->name;
                $target->name = $compared['after']['name'] = $source->name;
            }

            // Identify exact works and manuscripts to transfer (every link, primary or not)
            $authors = fn () => DB::table('work_people')->where('role', WorkPerson::AUTHOR);
            $scribes = fn () => DB::table('manuscript_people')->where('role', ManuscriptPerson::SCRIBE);
            $transferredWorkIds = $authors()->where('person_id', $source->id)->pluck('work_id')->all();
            $transferredManuscriptIds = $scribes()->where('person_id', $source->id)->pluck('manuscript_id')->all();
            // Records already linked to the target too; their source row is dropped instead of moved
            $collapsedWorkIds = $authors()->where('person_id', $target->id)->whereIn('work_id', $transferredWorkIds)->pluck('work_id')->all();
            $collapsedManuscriptIds = $scribes()->where('person_id', $target->id)->whereIn('manuscript_id', $transferredManuscriptIds)->pluck('manuscript_id')->all();

            $primaryWorkIds = Work::where('author_id', $source->id)->pluck('id')->all();
            $primaryManuscriptIds = Manuscript::where('scribe_id', $source->id)->pluck('id')->all();

            // 1. Transfer Works (as author); the printed name changes only on single-author works
            $authors()->where('person_id', $source->id)->whereIn('work_id', $collapsedWorkIds)->delete();
            $authors()->where('person_id', $source->id)->update(['person_id' => $target->id]);
            Work::where('author_id', $source->id)->update(['author_id' => $target->id]);
            if (! $keepPrintedNames) {
                Work::whereIn('id', $transferredWorkIds)->where('has_other_authors', false)
                    ->whereRaw("(SELECT COUNT(*) FROM work_people wa WHERE wa.work_id = works.id AND wa.role = 'author') = 1")
                    ->update(['author_name' => $target->name]);
            }

            // 2. Transfer Manuscripts (as scribe); likewise for the scribe name
            // Other roles in manuscripts (owner, endower…) follow the person; a rollback moves them back
            $transferredRoleIds = DB::table('manuscript_people')->where('person_id', $source->id)->where('role', '!=', ManuscriptPerson::SCRIBE)->pluck('id')->all();
            DB::table('manuscript_people')->whereIn('id', $transferredRoleIds)->update(['person_id' => $target->id]);
            // ...and so do their roles in works (translator, dedicatee…)
            $transferredWorkRoleIds = DB::table('work_people')->where('person_id', $source->id)->where('role', '!=', WorkPerson::AUTHOR)->pluck('id')->all();
            DB::table('work_people')->whereIn('id', $transferredWorkRoleIds)->update(['person_id' => $target->id]);

            // ...and the periods of their life a reviewer entered (step 14.218)
            $transferredPeriodIds = DB::table('person_periods')->where('person_id', $source->id)->pluck('id')->all();
            DB::table('person_periods')->whereIn('id', $transferredPeriodIds)->update(['person_id' => $target->id]);

            $scribes()->where('person_id', $source->id)->whereIn('manuscript_id', $collapsedManuscriptIds)->delete();
            $scribes()->where('person_id', $source->id)->update(['person_id' => $target->id]);
            Manuscript::where('scribe_id', $source->id)->update(['scribe_id' => $target->id]);
            if (! $keepPrintedNames) {
                Manuscript::whereIn('id', $transferredManuscriptIds)->where('has_other_scribes', false)
                    ->whereRaw("(SELECT COUNT(*) FROM manuscript_people ms WHERE ms.manuscript_id = manuscripts.id AND ms.role = 'scribe') = 1")
                    ->update(['scribe_name' => $target->name]);
            }

            Work::normalizeContributorPositions($transferredWorkIds);
            Manuscript::normalizeContributorPositions($transferredManuscriptIds);

            // The removed person's open suggestions follow the kept one, as in the other mergers (step 14.113)
            $suggestionIds = FieldSuggestion::where('suggestable_type', Person::class)->where('suggestable_id', $source->id)
                ->where('status', 'pending')->pluck('id')->all();
            FieldSuggestion::whereIn('id', $suggestionIds)->update(['suggestable_id' => $target->id]);

            // The removed person's lives and other entries in the sources follow the kept one (step 14.193); of two
            // ties to the same printed entry the better reviewed stays, and the other is kept in the log for a rollback
            [$movedEntryIds, $droppedEntries] = self::moveSourceEntries($source->id, $target->id);

            // 3. Recount works and manuscripts for target
            $newWorksCount = $target->authoredWorks()->count();
            $newManuscriptsCount = $target->scribedManuscripts()->count();

            // The removed person's authority ids that the kept one has none of (step 14.522); a different id of the
            // same file stays the kept one's
            $addedAuthorityIds = array_diff_key((array) ($source->authority_ids ?? []), (array) ($target->authority_ids ?? []));
            // the LC heading goes with its own LC id only
            if (isset($target->authority_ids['lc'])) {
                unset($addedAuthorityIds['lc_label']);
            }

            // 3.1 Keep source name and its aliases as parallel names of the target, a misspelt name as a hidden form
            $target->update([
                'authority_ids' => ((array) ($target->authority_ids ?? []) + $addedAuthorityIds) ?: null,
                'works_count' => $newWorksCount,
                'manuscripts_count' => $newManuscriptsCount,
                'is_author' => $newWorksCount > 0,
                'is_scribe' => $newManuscriptsCount > 0,
                'is_translator' => $target->is_translator || DB::table('work_people')->where('person_id', $target->id)->where('role', 'translator')->exists(),
                'aliases' => array_values(array_merge((array) ($target->aliases ?? []), $addedAliases)),
                // the removed person's name comes with its transliteration, its other names with theirs (step 14.299);
                // the model keeps only those of names that are in the list
                'alias_transliterations' => (array) ($target->alias_transliterations ?? []) + (array) ($source->alias_transliterations ?? [])
                    + ($source->transliteration ? [(string) $source->name => (string) $source->transliteration] : []),
                'wrong_names' => array_values(array_merge((array) ($target->wrong_names ?? []), $addedWrongNames)) ?: null,
            ]);

            if (method_exists($target, 'searchable')) {
                $target->searchable();
            }
            // The kept person's own works are found by the names it gained too
            if ($addedAliases || $addedWrongNames || $nameChoice === MergeComparison::TAKE) {
                Work::where('author_id', $target->id)->searchable();
            }
            // Their author or scribe name and aliases are part of the search index
            Work::whereIn('id', $transferredWorkIds)->searchable();
            Manuscript::whereIn('id', $transferredManuscriptIds)->searchable();

            // 4. Audit Log with full snapshot & exact transferred IDs
            $log = AuditLog::create([
                'user_id' => $userId,
                'auditable_type' => Person::class,
                'auditable_id' => $target->id,
                'action' => 'merge',
                'old_values' => [
                    'source_id' => $source->id,
                    'source_name' => $source->name,
                    'source_snapshot' => $sourceSnapshot,
                    'transferred_work_ids' => $transferredWorkIds,
                    'transferred_manuscript_ids' => $transferredManuscriptIds,
                    'primary_work_ids' => $primaryWorkIds,
                    'primary_manuscript_ids' => $primaryManuscriptIds,
                    'collapsed_work_ids' => $collapsedWorkIds,
                    'collapsed_manuscript_ids' => $collapsedManuscriptIds,
                    'transferred_role_ids' => $transferredRoleIds,
                    'transferred_work_role_ids' => $transferredWorkRoleIds,
                    'transferred_period_ids' => $transferredPeriodIds,
                    'kept_printed_names' => $keepPrintedNames,
                    'works_transferred' => count($transferredWorkIds),
                    'manuscripts_transferred' => count($transferredManuscriptIds),
                    'fields' => $compared,
                    'suggestion_ids' => $suggestionIds,
                    'moved_source_entry_ids' => $movedEntryIds,
                    'dropped_source_entries' => $droppedEntries,
                ],
                'new_values' => [
                    'target_id' => $target->id,
                    'target_name' => $target->name,
                    'new_works_count' => $newWorksCount,
                    'new_manuscripts_count' => $newManuscriptsCount,
                    'added_aliases' => $addedAliases,
                    'added_wrong_names' => $addedWrongNames,
                    'added_authority_ids' => $addedAuthorityIds,
                    'name_choice' => $nameChoice,
                ] + $extraNewValues,
                'ip_address' => $ip,
            ]);

            // 5. Record permanent redirect from source to target
            EntityRedirect::recordRedirect('people', $source->id, $target->id);

            // 6. Delete source person; in the statement model his entity follows him to the one kept (step 14.845)
            app(\App\Statements\Gateway::class)->recordMerged($source, $target);
            $source->delete();

            return $log;
        });
    }

    /**
     * The names the target gains (compared in normalized form): the source's other names, and its own name as another
     * name, as a misspelt form (backlog item 90) or, when it becomes the target's name, the target's former name in
     * its place. The source's misspelt forms stay misspelt.
     *
     * @return array{aliases: string[], wrong: string[]}
     */
    protected function collectNewNames(Person $source, Person $target, string $nameChoice): array
    {
        $known = collect([$nameChoice === MergeComparison::TAKE ? $source->name : $target->name])
            ->concat((array) ($target->aliases ?? []))
            ->concat((array) ($target->wrong_names ?? []))
            ->map(fn ($n) => TextNormalizer::normalize($n))
            ->all();

        $aliases = (array) ($source->aliases ?? []);
        $wrong = (array) ($source->wrong_names ?? []);
        match ($nameChoice) {
            MergeComparison::WRONG => array_unshift($wrong, $source->name),
            MergeComparison::TAKE => array_unshift($aliases, $target->name),
            default => array_unshift($aliases, $source->name),
        };

        $added = ['aliases' => [], 'wrong' => []];
        foreach (['aliases' => $aliases, 'wrong' => $wrong] as $list => $names) {
            foreach ($names as $name) {
                $name = trim((string) $name);
                $key = TextNormalizer::normalize($name);
                if ($key === '' || in_array($key, $known, true)) {
                    continue;
                }
                $known[] = $key;
                $added[$list][] = $name;
            }
        }

        return $added;
    }

    /**
     * Moves the source entries of one person to another. Where both have an entry tied to the same printed entry, the
     * one with the better review (verified, then unverified, then rejected) stays and the other is deleted.
     *
     * @return array{0: list<int>, 1: list<array<string, mixed>>} the moved ids and the deleted rows
     */
    public static function moveSourceEntries(int $fromId, int $toId): array
    {
        $rank = fn ($row) => [SourceEntry::STATUS_VERIFIED => 2, SourceEntry::STATUS_UNVERIFIED => 1][$row->status] ?? 0;
        $rows = fn (int $id) => DB::table('source_entries')->where('citable_type', Person::class)->where('citable_id', $id);
        $kept = $rows($toId)->whereNotNull('source_item_id')->get()->keyBy('source_item_id');
        $moved = [];
        $dropped = [];
        foreach ($rows($fromId)->get() as $row) {
            $other = $row->source_item_id ? ($kept[$row->source_item_id] ?? null) : null;
            if ($other && $rank($other) >= $rank($row)) {
                $dropped[] = (array) $row;
                DB::table('source_entries')->where('id', $row->id)->delete();

                continue;
            }
            if ($other) {
                $dropped[] = (array) $other;
                DB::table('source_entries')->where('id', $other->id)->delete();
            }
            DB::table('source_entries')->where('id', $row->id)->update(['citable_id' => $toId]);
            $moved[] = $row->id;
        }

        return [$moved, $dropped];
    }
}
