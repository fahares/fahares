<?php

namespace App\Statements;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Property;
use App\Models\Statement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the statements of one entity from what was said about it (backlog item 206, step 14.795;
 * docs/plans/statement-model.md, sections 5.5 and 8, and question 12). A statement is computed: this class may run
 * any number of times and gives the same rows, with the same ids.
 *
 *   1. The attestations about the entity: those of the entries of its record, and of the records merged into it, and
 *      those that name it or one of them. A merged entity has none: they are its target's.
 *   2. Their keys as they stand now: an entity that was merged is its target, and a bare name written as an
 *      attestation of the same entity and property that was recognised as a person is that person. (Only the same
 *      spelling, on the same record: anything looser is compatible, never the same.)
 *   3. One statement for each key, found again by its key, so it keeps its id.
 *   4. Each judgement on the statement that holds the attestations its reviewer saw. Where that is not one statement
 *      (a split), where a merge brought two decisions together that did not know of each other, or where a decision
 *      against a value would fall on a statement that a source's attestation the reviewer never saw now stands
 *      behind, the judgement waits for a reviewer and is not applied: what the sources say stays in effect.
 *
 * The rebuild reads and writes only the statement model's tables. The projection to today's columns is another step.
 *
 * It reads what it needs once and works on that (step 14.798): a dozen queries for a record nothing has changed in,
 * and a write only for a row that differs.
 */
final class Rebuild
{
    /** The verdicts that say what a statement is; `prefer` and `reopen` say something beside it. */
    private const STANDING = [Judgement::ACCEPT => Statement::STATUS_ACCEPTED,
        Judgement::ALTERNATIVE => Statement::STATUS_ALTERNATIVE, Judgement::REJECT => Statement::STATUS_REJECTED];

    /**
     * @return int the entity's `statements_version` this rebuild started from: its projection is of that version
     */
    public function of(Entity $entity): int
    {
        return DB::transaction(function () use ($entity) {
            $entity = Entity::query()->lockForUpdate()->findOrFail($entity->id);
            $version = $entity->statements_version;

            // an entity that stands for another now, or whose record was removed, says nothing of its own: its
            // attestations stay, and speak again when the merge is undone or the record restored (step 14.854)
            $silent = $entity->merged_into_id || ($entity->record_id && isset(Entity::MODELS[$entity->type]) && $entity->record() === null);
            $attestations = $silent ? collect() : $this->attestations($entity);
            $keys = $this->keys($attestations);
            /** @var Collection<int, Statement> $statements */
            $statements = Statement::query()->where('subject_entity_id', $entity->id)->get()->keyBy('id');
            $before = $this->valued($statements);

            // an attestation that was about this entity and is about another now (its entry was linked elsewhere, a
            // merge was undone) no longer stands behind a statement here
            if ($statements->isNotEmpty()) {
                Attestation::query()->whereIn('statement_id', $statements->keys())->whereNotIn('id', $attestations->pluck('id'))
                    ->update(['statement_id' => null]);
            }

            $ids = $attestations->pluck('id');
            $seen = $ids->isEmpty() ? collect() : DB::table('judgement_attestations')->whereIn('attestation_id', $ids)->get();
            $qualifiers = $ids->isEmpty() ? collect() : DB::table('attestation_qualifiers')->whereIn('attestation_id', $ids)->get()->groupBy('attestation_id');
            $seenIds = $seen->pluck('attestation_id')->flip();
            $byKey = $statements->keyBy(fn (Statement $s) => $s->property_id . ' ' . $s->value_key);

            $kept = [];
            $unset = [];
            foreach ($attestations->groupBy(fn (Attestation $a) => $a->property_id . ' ' . $keys[$a->id]) as $groupKey => $group) {
                $stands = $group->contains('retracted_at', null);
                // readings that were all taken back make a statement only where a decision rested on one of them
                if (! $stands && ! $group->contains(fn (Attestation $a) => isset($seenIds[$a->id]))) {
                    foreach ($group->whereNotNull('statement_id') as $a) {
                        $unset[] = $a->id;
                        $a->statement_id = null;
                    }

                    continue;
                }
                $statement = $this->statement($entity, $group, $keys[$group->first()->id], $byKey[$groupKey] ?? null, $qualifiers);
                $statements[$statement->id] = $statement;
                if ($stands) {
                    $kept[$statement->id] = true;
                }
            }
            if ($unset !== []) {
                Attestation::query()->whereIn('id', $unset)->update(['statement_id' => null]);
            }

            $judgements = $this->place($statements, $attestations, $seen);

            // a statement nothing stands behind any more, and that no judgement sits on, is gone
            $judged = $judgements->pluck('statement_id')->filter()->flip();
            $gone = $statements->keys()->reject(fn (int $id) => isset($kept[$id]) || isset($judged[$id]));
            if ($gone->isNotEmpty()) {
                Attestation::query()->whereIn('statement_id', $gone)->update(['statement_id' => null]);
                Statement::query()->whereIn('id', $gone)->delete();
                $attestations->each(fn (Attestation $a) => $gone->contains($a->statement_id) ? $a->statement_id = null : null);
                $statements = $statements->except($gone->all());
            }

            $this->statuses($statements, $judgements, $attestations, $qualifiers);

            // an entity that a statement here is about reads it too (a person's copies): it is stale where what is
            // said of it here has changed
            $after = $this->valued($statements);
            $neighbours = array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before));
            if ($neighbours !== []) {
                Entity::query()->whereIn('id', $neighbours)->increment('statements_version');
            }

            return $version;
        });
    }

    /**
     * What the statements say of each entity they are valued with, for the properties whose definition names
     * neighbours.
     *
     * @param  Collection<int, Statement>  $statements
     * @return array<int, string> by the valued entity's id
     */
    private function valued(Collection $statements): array
    {
        $said = [];
        if (! $statements->contains(fn (Statement $s) => $s->value_entity_id !== null)) {
            return $said;
        }
        $withNeighbours = Property::query()->whereIn('id', $statements->pluck('property_id')->unique())->get()
            ->filter(fn (Property $p) => Registry::has($p->key) && Registry::get($p->key)->neighbours !== [])->pluck('id')->flip();

        foreach ($statements->sortBy('id') as $statement) {
            if ($statement->value_entity_id && isset($withNeighbours[$statement->property_id])) {
                $said[$statement->value_entity_id] = ($said[$statement->value_entity_id] ?? '')
                    . "{$statement->property_id}:{$statement->status}:{$statement->basis};";
            }
        }

        return $said;
    }

    /**
     * Every attestation about the entity, standing or retracted (a retracted one still says where a judgement that
     * saw it belongs).
     *
     * @return Collection<int, Attestation>
     */
    private function attestations(Entity $entity): Collection
    {
        $family = $this->family($entity);

        // the entries first, then two lookups by index: one query with an «or» over both reads far more rows
        $entries = collect();
        foreach ($family->whereNotNull('record_id')->groupBy('type') as $type => $entities) {
            if ($model = Entity::MODELS[$type] ?? null) {
                $entries = $entries->merge(DB::table('source_entries')->where('citable_type', $model)
                    ->whereIn('citable_id', $entities->pluck('record_id'))->pluck('id'));
            }
        }
        $query = Attestation::query()->whereIn('subject_entity_id', $family->pluck('id'));
        if ($entries->isNotEmpty()) {
            $query->union(Attestation::query()->whereIn('source_entry_id', $entries));
        }

        return $query->orderBy('id')->get();
    }

    /**
     * The entity and every entity merged into it, directly or through another.
     *
     * @return Collection<int, Entity>
     */
    private function family(Entity $entity): Collection
    {
        $family = collect([$entity]);
        for ($ids = [$entity->id]; $ids !== [];) {
            $merged = Entity::query()->whereIn('merged_into_id', $ids)->whereNotIn('id', $family->pluck('id'))->get();
            $family = $family->concat($merged);
            $ids = $merged->pluck('id')->all();
        }

        return $family;
    }

    /**
     * The key each attestation has now.
     *
     * @param  Collection<int, Attestation>  $attestations
     * @return array<int, string> by attestation id
     */
    private function keys(Collection $attestations): array
    {
        $current = $this->currentEntities($attestations->pluck('value_entity_id')->filter()->unique());

        // the names that were recognised, by property and spelling
        $recognised = [];
        $wordings = [];
        foreach ($attestations as $a) {
            if ($a->value_entity_id && $a->value_text !== null) {
                $recognised[$a->property_id][NameForm::key($a->value_text)] ??= $current[$a->value_entity_id];
                // a retracted wording, or one of a link that was rejected, still spells the name; it names no one
                if ($a->retracted_at === null) {
                    $wordings[$a->property_id][] = [$a->value_text, $current[$a->value_entity_id], $a->source_entry_id];
                }
            }
        }

        $ownNames = [];
        $keys = [];
        foreach ($attestations as $a) {
            $key = (string) $a->value_key;
            [$value, $qualifiers] = array_pad(explode('|', $key, 2), 2, null);
            $entity = $a->value_entity_id ? $current[$a->value_entity_id]
                : (str_starts_with($value, 'n:') ? $recognised[$a->property_id][NameForm::key((string) $a->value_text)]
                    ?? $this->bearer($a, $wordings[$a->property_id] ?? [])
                    ?? $this->bearer($a, $ownNames[$a->property_id] ??= $this->ownNames($wordings[$a->property_id] ?? [])) : null);
            // a key cut to its length keeps its own form: its parts cannot be told apart
            if ($entity && mb_strlen($key) < 190) {
                $key = "e:{$entity}" . ($qualifiers === null ? '' : "|{$qualifiers}");
            }
            $keys[$a->id] = $key;
        }

        return $keys;
    }

    /**
     * The entity a bare name of this record stands for: the one whose wording, by another source of the same record,
     * is this name written otherwise (NameForm::sameBearer). Not by the same source: two names in one entry are two
     * scribes. None where the name fits two of the record's entities.
     *
     * @param  list<array{0: string, 1: int, 2: ?int}>  $wordings  a wording, its entity and the entry that gave it
     */
    private function bearer(Attestation $name, array $wordings): ?int
    {
        $found = [];
        foreach ($wordings as [$wording, $entity, $entry]) {
            if (($entry === null || $entry !== $name->source_entry_id) && NameForm::sameBearer((string) $name->value_text, $wording)) {
                $found[$entity] = true;
            }
        }

        return count($found) === 1 ? array_key_first($found) : null;
    }

    /**
     * The wordings of the record's recognised people, and beside each the person's own name and other names: a bare name
     * of another source that is the person's name as the site holds it is that person (the user's decision of 5 Dey
     * 1405, step 14.848). A name the site holds as wrong for the person is not among them.
     *
     * @param  list<array{0: string, 1: int, 2: ?int}>  $wordings
     * @return list<array{0: string, 1: int, 2: ?int}>
     */
    private function ownNames(array $wordings): array
    {
        if ($wordings === []) {
            return [];
        }
        $records = Entity::query()->whereIn('id', array_unique(array_column($wordings, 1)))->where('type', Entity::PERSON)->pluck('record_id', 'id');
        $people = DB::table('people')->whereIn('id', $records->values())->get(['id', 'name', 'aliases'])->keyBy('id');
        $names = $wordings;
        $seen = [];
        foreach ($wordings as [, $entity, $entry]) {
            $person = $people[$records[$entity] ?? 0] ?? null;
            if (! $person || isset($seen["{$entity} {$entry}"])) {
                continue;
            }
            $seen["{$entity} {$entry}"] = true;
            foreach (array_merge([$person->name], (array) json_decode((string) $person->aliases, true)) as $name) {
                if (is_string($name) && trim($name) !== '') {
                    $names[] = [$name, $entity, $entry];
                }
            }
        }

        return $names;
    }

    /**
     * @param  Collection<int, int>  $ids
     * @return array<int, int> an entity id => the id of the entity that stands for it now
     */
    private function currentEntities(Collection $ids): array
    {
        $current = [];
        foreach (Entity::query()->whereIn('id', $ids)->get() as $entity) {
            $current[$entity->id] = $entity->current()->id;
        }

        return $current;
    }

    /**
     * The statement of one key, made or found again, with what its attestations say.
     *
     * @param  Collection<int, Attestation>  $group
     * @param  Collection<int, Collection<int, object>>  $qualifiers  by attestation id
     */
    private function statement(Entity $entity, Collection $group, string $key, ?Statement $statement, Collection $qualifiers): Statement
    {
        $standing = $group->whereNull('retracted_at');
        // the wording of the first attestation, and the entity of the first that was recognised
        $first = $standing->first() ?? $group->first();
        $recognised = $standing->firstWhere('value_entity_id', '!=', null);
        $valueEntity = str_starts_with($key, 'e:') ? (int) explode('|', mb_substr($key, 2))[0] : null;

        $statement ??= new Statement(['subject_entity_id' => $entity->id, 'property_id' => $first->property_id, 'value_key' => $key]);
        $statement->fill(array_intersect_key($first->getAttributes(), array_flip(['value_text', 'value_text_id', 'value_term',
            'value_number', 'value_from', 'value_to', 'value_start_to', 'value_end_from', 'value_kind', 'value_json', 'value_lang'])));
        $support = [
            'attestations' => $standing->count(),
            'sources' => $standing->where('kind', Attestation::KIND_SOURCE)
                ->map(fn (Attestation $a) => $a->source_entry_id ? "e{$a->source_entry_id}" : "a{$a->id}")->unique()->count(),
            'asserts' => $standing->where('stance', Attestation::STANCE_ASSERTS)->count(),
            'denies' => $standing->where('stance', Attestation::STANCE_DENIES)->count(),
            'doubt' => $standing->contains('certainty', 'doubtful') ? 'doubtful'
                : ($standing->contains('certainty', 'probable') ? 'probable' : null),
        ];
        $statement->fill(['value_entity_id' => $valueEntity ?? $recognised?->value_entity_id]
            + ($statement->support == $support ? [] : ['support' => $support]));
        if (! $statement->exists || $statement->isDirty()) {
            $statement->save();
        }

        $elsewhere = $group->filter(fn (Attestation $a) => $a->statement_id !== $statement->id);
        if ($elsewhere->isNotEmpty()) {
            Attestation::query()->whereIn('id', $elsewhere->pluck('id'))->update(['statement_id' => $statement->id]);
            $elsewhere->each(fn (Attestation $a) => $a->statement_id = $statement->id);
        }

        if ($statement->wasRecentlyCreated) {
            foreach ($qualifiers->get($first->id, []) as $q) {
                if (! in_array($q->qualifier, ValueKey::NOT_IN_KEY, true)) {
                    DB::table('statement_qualifiers')->insert(['statement_id' => $statement->id] + array_diff_key((array) $q,
                        ['id' => 0, 'attestation_id' => 0]));
                }
            }
        }

        return $statement;
    }

    /**
     * Puts each judgement that concerns the entity on the statement its attestations stand behind now, or marks it as
     * waiting for a reviewer.
     *
     * @param  Collection<int, Statement>  $statements  the entity's, by id
     * @param  Collection<int, Attestation>  $attestations  the entity's, with the statement each stands behind now
     * @param  Collection<int, object>  $seen  the rows of judgement_attestations for those attestations
     * @return Collection<int, Judgement> the judgements that concern the entity, as they are now
     */
    private function place(Collection $statements, Collection $attestations, Collection $seen): Collection
    {
        if ($statements->isEmpty() && $seen->isEmpty()) {
            return collect();
        }
        $judgements = Judgement::query()->whereIn('statement_id', $statements->keys())
            ->orWhereIn('id', $seen->pluck('judgement_id')->unique())->orderBy('id')->get();
        if ($judgements->isEmpty()) {
            return $judgements;
        }
        // where everything a judgement saw stands now: also what is about another entity today
        $saw = DB::table('judgement_attestations')->join('attestations', 'attestations.id', '=', 'attestation_id')
            ->whereIn('judgement_id', $judgements->pluck('id'))->get(['judgement_id', 'attestation_id', 'statement_id', 'retracted_at'])->groupBy('judgement_id');
        $here = $attestations->keyBy('id');
        $undone = Judgement::query()->whereIn('undoes_id', $judgements->pluck('id'))->pluck('undoes_id')->flip();

        foreach ($judgements as $judgement) {
            $homes = $saw->get($judgement->id, collect())->map(fn ($row) => isset($here[$row->attestation_id])
                ? $here[$row->attestation_id]->statement_id : $row->statement_id)->unique();
            $one = $homes->count() === 1 && $homes->first() !== null;
            // a verdict for a reading that was replaced by a corrected one (the fix of a misread word, step 14.897) is
            // not in force: it waits for a reviewer. A saying that was only withdrawn, or read again as it was, is not this.
            $rested = $saw->get($judgement->id, collect());
            $withdrawn = $one && $judgement->verdict !== Judgement::REJECT && $rested->isNotEmpty() && $rested->every(fn ($row) => $row->retracted_at !== null)
                && ! $attestations->contains(fn (Attestation $a) => $a->statement_id === $homes->first() && $a->retracted_at === null)
                && Attestation::query()->standing()->whereIn('replaces_id', $rested->pluck('attestation_id'))->exists();
            $this->mark($judgement, $one ? $homes->first() : null, $one ? ($withdrawn ? Judgement::WHY_WITHDRAWN : null) : Judgement::WHY_SPLIT);
        }

        // the decisions on each statement that are in force: not taken back, and placed
        $inForce = $judgements->filter(fn (Judgement $j) => ! $j->needs_review && ! isset($undone[$j->id])
            && isset(self::STANDING[$j->verdict]) && $statements->has($j->statement_id))->groupBy('statement_id');
        foreach ($inForce as $statementId => $onStatement) {
            $last = $onStatement->last();
            $lastSaw = $saw->get($last->id, collect())->pluck('attestation_id')->flip();

            // an earlier decision the last one did not know of: it saw none of what the earlier one rested on
            $unknown = $onStatement->first(fn (Judgement $j) => $j->id !== $last->id && $j->verdict !== $last->verdict
                && $saw->get($j->id, collect())->pluck('attestation_id')->intersect($lastSaw->keys())->isEmpty());
            if ($unknown) {
                $onStatement->each(fn (Judgement $j) => $this->mark($j, $statementId, Judgement::WHY_CONFLICT));

                continue;
            }
            if ($last->verdict !== Judgement::ACCEPT && $attestations->contains(fn (Attestation $a) => $a->statement_id === $statementId
                && $a->kind === Attestation::KIND_SOURCE && $a->retracted_at === null && ! isset($lastSaw[$a->id]))) {
                $this->mark($last, $statementId, Judgement::WHY_NEW_SUPPORT);
            }
        }
        // kept beside the row, not in it: whether the judgement was taken back
        return $judgements->each(fn (Judgement $j) => $j->setRelation('undone', isset($undone[$j->id])));
    }

    private function mark(Judgement $judgement, ?int $statementId, ?string $why): void
    {
        $judgement->forceFill(['statement_id' => $statementId, 'needs_review' => $why !== null, 'review_why' => $why]);
        if ($judgement->isDirty()) {
            $judgement->save();
        }
    }

    /**
     * What each statement of the entity is, by the last decision in force on it, and which are in effect.
     *
     * @param  Collection<int, Statement>  $statements
     * @param  Collection<int, Judgement>  $judgements
     * @param  Collection<int, Attestation>  $attestations
     * @param  Collection<int, Collection<int, object>>  $qualifiers
     */
    private function statuses(Collection $statements, Collection $judgements, Collection $attestations, Collection $qualifiers): void
    {
        $judgements = $judgements->filter(fn (Judgement $j) => ! $j->needs_review && ! $j->getRelation('undone'))->groupBy('statement_id');

        foreach ($statements as $statement) {
            $status = Statement::STATUS_CANDIDATE;
            $preferred = false;
            foreach ($judgements->get($statement->id, []) as $judgement) {
                match (true) {
                    isset(self::STANDING[$judgement->verdict]) => $status = self::STANDING[$judgement->verdict],
                    $judgement->verdict === Judgement::REOPEN => $status = Statement::STATUS_CANDIDATE,
                    $judgement->verdict === Judgement::PREFER => $preferred = true,
                    default => null,
                };
            }
            $statement->fill(['status' => $status, 'preferred' => $preferred && $status === Statement::STATUS_ACCEPTED]);
        }

        // which of them are in effect, and in what order
        $order = $qualifiers->flatten(1)->where('qualifier', 'order')->pluck('value_number', 'attestation_id');
        foreach ($statements->groupBy('property_id') as $ofProperty) {
            $effective = [];
            foreach (Effective::among($ofProperty, $attestations, $order) as $position => $row) {
                $effective[$row['statement']->id] = ['basis' => $row['basis'], 'position' => $position];
            }
            foreach ($ofProperty as $statement) {
                $statement->fill($effective[$statement->id] ?? ['basis' => null, 'position' => 0]);
                if ($statement->isDirty()) {
                    $statement->save();
                }
            }
        }
    }
}
