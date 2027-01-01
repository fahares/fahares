<?php

namespace App\Statements;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Property;
use App\Models\SourceEntry;
use App\Models\Statement;
use Illuminate\Support\Facades\DB;

/**
 * The one way into the statement model's tables (backlog item 206, step 14.794; docs/plans/statement-model.md,
 * section 9). Every attestation, judgement and merge is written here, checked against the registry, in one
 * transaction with the mark that its subject's statements have changed (`entities.statements_version`). Nothing else
 * writes these tables: StatementGatewayGuardTest fails on code that does.
 *
 * The gateway writes what was said and what was decided. It does not build statements: the rebuild does (step 4 of
 * phase 1a), for every entity this class has marked.
 */
final class Gateway
{
    /**
     * Records that a speaker said something.
     *
     * Where it was said is one of three: `entry` (a source's entry in the system; the subject is the record the
     * entry is about), or `subject` with a `sourceId` and a typed address, or `subject` with only `citationRaw`.
     * A user, a reviewer and an inference always name the `subject`.
     *
     * @param  array<string, array{value_text?: ?string, value_term?: ?string, value_number?: int|float|string|null, value_from?: ?int, value_to?: ?int, value_entity_id?: ?int, raw_text?: ?string}>  $qualifiers  by qualifier name
     * @param  array<string, mixed>  $more  the other columns of the attestation: raw_text, certainty, hedge_raw, alt_group, via_attestation_id, reader, reading_confidence, reason, author_id, suggestion_id, source_id, cite_volume, cite_page, cite_entry, citation_raw, about
     */
    public function attest(
        string $property,
        string $kind,
        string $method,
        ?Value $value = null,
        string $stance = Attestation::STANCE_ASSERTS,
        ?SourceEntry $entry = null,
        ?Entity $subject = null,
        array $qualifiers = [],
        array $more = [],
    ): Attestation {
        $definition = $this->definition($property);
        $subject = $this->subject($definition, $kind, $entry, $subject, $more);
        $this->checkValue($definition, $value, $stance);
        $this->checkQualifiers($definition, $qualifiers);
        if (! in_array($kind, Attestation::KINDS, true)) {
            throw new Refused("Unknown kind «{$kind}».");
        }
        if ($unknown = array_diff(array_keys($more), self::MORE)) {
            throw new Refused('Unknown column «' . implode('», «', $unknown) . '».');
        }

        return DB::transaction(function () use ($definition, $kind, $method, $value, $stance, $entry, $subject, $qualifiers, $more) {
            $attestation = Attestation::query()->create([
                'kind' => $kind,
                'method' => $method,
                'stance' => $stance,
                'property_id' => Property::byKey($definition->key)->id,
                'source_entry_id' => $entry?->id,
                // with an entry the subject follows the entry (a merge or a new link moves it); without one it is fixed
                'subject_entity_id' => $entry ? null : $subject->id,
                'value_key' => $this->key($value, $stance, $qualifiers),
            ] + ($value?->columns() ?? []) + $more);

            foreach ($qualifiers as $name => $qualifier) {
                DB::table('attestation_qualifiers')->insert(['attestation_id' => $attestation->id, 'qualifier' => $name] + $qualifier);
            }
            $this->changed($subject);

            return $attestation;
        });
    }

    /** The reader read the text again and this reading no longer stands. The row stays. */
    public function retract(Attestation $attestation): void
    {
        if ($attestation->retracted_at) {
            return;
        }
        DB::transaction(function () use ($attestation) {
            $attestation->forceFill(['retracted_at' => now()])->save();
            $this->changed($this->subjectOf($attestation));
        });
    }

    /**
     * Records what a reviewer decided about a statement. The judgement keeps the attestations that stood behind the
     * statement at that moment: after a rebuild it sits on whichever statement holds them (question 12 of the plan).
     *
     * @param  array<string, mixed>  $more  reason, suggestion_id, undoes_id, previous_statement_id, decided_at, via
     */
    public function judge(Statement $statement, string $verdict, ?int $userId, array $more = []): Judgement
    {
        if (! in_array($verdict, Judgement::VERDICTS, true)) {
            throw new Refused("Unknown verdict «{$verdict}».");
        }
        if ($unknown = array_diff(array_keys($more), ['reason', 'suggestion_id', 'undoes_id', 'previous_statement_id', 'decided_at', 'via'])) {
            throw new Refused('Unknown column «' . implode('», «', $unknown) . '».');
        }
        $seen = $statement->attestations()->standing()->pluck('id');
        if ($seen->isEmpty()) {
            throw new Refused('A statement with no standing attestation cannot be judged: there is nothing the decision would rest on.');
        }

        return DB::transaction(function () use ($statement, $verdict, $userId, $more, $seen) {
            $judgement = Judgement::query()->create([
                'statement_id' => $statement->id, 'verdict' => $verdict, 'user_id' => $userId,
                // a decision carried over from before the model keeps its own day
                'decided_at' => $more['decided_at'] ?? now(),
            ] + $more);
            $judgement->attestations()->attach($seen);
            if (isset($more['suggestion_id'])) {
                $judgement->suggestions()->attach($more['suggestion_id']);
            }
            $this->changed($statement->subject);

            return $judgement;
        });
    }

    /**
     * Takes a decision back: a judgement «reopen» that undoes it and rests on what the undone one saw, so it needs no
     * attestation that still stands (step 14.851). A decision already taken back stays as it is.
     */
    public function takeBack(Judgement $judgement, Entity $subject, ?int $userId, ?string $reason = null): Judgement
    {
        if ($undo = Judgement::query()->where('undoes_id', $judgement->id)->first()) {
            return $undo;
        }

        return DB::transaction(function () use ($judgement, $subject, $userId, $reason) {
            $undo = Judgement::query()->create(['statement_id' => $judgement->statement_id, 'verdict' => Judgement::REOPEN, 'user_id' => $userId,
                'decided_at' => now(), 'undoes_id' => $judgement->id, 'reason' => $reason]);
            $undo->attestations()->attach($judgement->attestations()->pluck('attestations.id'));
            $this->changed($subject);

            return $undo;
        });
    }

    /**
     * Says that one entity is another. Only this column changes: no attestation is moved, so `unmerge` gives back
     * exactly what there was.
     */
    public function merge(Entity $from, Entity $into): void
    {
        $into = $into->current();
        if ($from->type !== $into->type) {
            throw new Refused("A {$from->type} cannot be merged into a {$into->type}.");
        }
        if ($from->is($into)) {
            throw new Refused('An entity cannot be merged into itself, or into one that was merged into it.');
        }
        DB::transaction(function () use ($from, $into) {
            $from->forceFill(['merged_into_id' => $into->id])->save();
            $this->changed($from);
            $this->changed($into);
            $this->referrersChanged([$from->id, $into->id]);
        });
    }

    /**
     * Today's code folded one record into another (RecordMerger, PersonMerger): the entity of the one that goes follows
     * it, where the model knows it, so its attestations and the decisions on its statements stand with the one kept and
     * a value that named it names the one kept (step 14.845).
     */
    public function recordMerged(\Illuminate\Database\Eloquent\Model $from, \Illuminate\Database\Eloquent\Model $into): void
    {
        $entity = Entity::query()->where('type', Entity::typeOf($from))->where('record_id', $from->getKey())->first();
        if ($entity && ! $entity->merged_into_id) {
            $this->merge($entity, Entity::for($into));
        }
    }

    /** The folding was undone and the record is back: its entity stands on its own again. */
    public function recordRestored(\Illuminate\Database\Eloquent\Model $record): void
    {
        $entity = Entity::query()->where('type', Entity::typeOf($record))->where('record_id', $record->getKey())->first();
        if ($entity) {
            $this->unmerge($entity);
            // its columns were written back by the code that restored it, not laid out by the model: they are read
            // before the model writes them again (step 14.890)
            $entity->forceFill(['laid_hash' => null])->save();
            // a record that was removed and is back speaks again
            $this->changed($entity);
            $this->referrersChanged([$entity->id]);
        }
    }

    /**
     * A record was removed (not merged into another): its entity stays, and what was said of it stays, but nothing is
     * in effect for a record that is not there (step 14.854). Restoring it (`recordRestored`) brings it all back.
     */
    public function recordRemoved(\Illuminate\Database\Eloquent\Model $record): void
    {
        $entity = Entity::query()->where('type', Entity::typeOf($record))->where('record_id', $record->getKey())->first();
        if ($entity && ! $entity->merged_into_id) {
            $this->changed($entity);
            $this->referrersChanged([$entity->id]);
        }
    }

    /**
     * The entities whose record is gone and whose statements still say something: a record removed by code that did
     * not tell the model. They are marked to be built again; the nightly sweep calls this.
     *
     * @return int how many
     */
    public function removedRecords(): int
    {
        $found = 0;
        foreach (Entity::MODELS as $type => $model) {
            $table = (new $model())->getTable();
            $ids = Entity::query()->where('entities.type', $type)->whereNull('merged_into_id')->whereNotNull('record_id')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from($table)->whereColumn("{$table}.id", 'entities.record_id'))
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('statements')->whereColumn('statements.subject_entity_id', 'entities.id'))
                ->pluck('id');
            if ($ids->isNotEmpty()) {
                Entity::query()->whereIn('id', $ids)->increment('statements_version');
                $this->referrersChanged($ids->all());
                $found += $ids->count();
            }
        }

        return $found;
    }

    /**
     * The entities whose stored choice among several statements of one property is no longer what the rules give now
     * (step 14.975): the order of sources changed under them without a word to the model (entries confirmed or
     * rejected in one statement, a source's kind set anew, a rule of Effective changed by a release). They are marked
     * to be built again; the nightly sweep calls this. Only an entity with two statements or more of a property is
     * read: with one there is no choice to go stale.
     *
     * @return list<int> the entities' ids
     */
    public function staleChoices(?string $type = Entity::MANUSCRIPT): array
    {
        $stale = [];
        $pairs = DB::table('statements')->join('entities', 'entities.id', '=', 'statements.subject_entity_id')
            ->whereNull('entities.merged_into_id')->when($type, fn ($q) => $q->where('entities.type', $type))
            ->groupBy('statements.subject_entity_id', 'statements.property_id')->havingRaw('count(*) > 1')
            ->orderBy('statements.subject_entity_id')->get(['statements.subject_entity_id as entity', 'statements.property_id as property']);
        foreach ($pairs->chunk(500) as $chunk) {
            $statements = Statement::query()->whereIn('subject_entity_id', $chunk->pluck('entity')->unique())
                ->whereIn('property_id', $chunk->pluck('property')->unique())->orderBy('id')->get()
                ->groupBy(fn (Statement $s) => "{$s->subject_entity_id}.{$s->property_id}");
            foreach ($chunk as $pair) {
                $of = $statements->get("{$pair->entity}.{$pair->property}");
                if (! $of || isset($stale[$pair->entity])) {
                    continue;
                }
                $stored = $of->whereNotNull('basis')->sortBy([['position', 'asc'], ['id', 'asc']])
                    ->map(fn (Statement $s) => "{$s->id}:{$s->basis}")->values()->all();
                $now = array_map(fn (array $row) => "{$row['statement']->id}:{$row['basis']}", Effective::among($of));
                if ($stored !== $now) {
                    $stale[$pair->entity] = true;
                }
            }
        }
        $ids = array_keys($stale);
        foreach (array_chunk($ids, 1000) as $some) {
            Entity::query()->whereIn('id', $some)->increment('statements_version');
        }

        return $ids;
    }

    public function unmerge(Entity $entity): void
    {
        if (! $entity->merged_into_id) {
            return;
        }
        DB::transaction(function () use ($entity) {
            $into = $entity->current();
            $entity->forceFill(['merged_into_id' => null])->save();
            $this->changed($entity);
            $this->changed($into);
            $this->referrersChanged([$entity->id, $into->id]);
        });
    }

    /**
     * A source's entry is about another record now, or its tie to the record was confirmed or rejected, or it stands
     * elsewhere among the record's sources: the records it was and is about are to be built again. Called by
     * EntryObserver; a change made without the model's events is found by the auditing sweep.
     *
     * @param  list<array{0: ?string, 1: ?int}>  $records  the type and id of each
     */
    public function entryChanged(SourceEntry $entry, array $records): void
    {
        if (! Attestation::query()->where('source_entry_id', $entry->id)->exists()) {
            return;
        }
        foreach ($records as [$class, $id]) {
            if ($class && $id && ($type = array_search($class, Entity::MODELS, true))) {
                $entity = Entity::query()->firstOrCreate(['type' => $type, 'record_id' => $id]);
                $this->changed($entity->current());
            }
        }
    }

    /**
     * A source's entry is being deleted. Its attestations stay (what was said was said), and keep what they were
     * about: an attestation with neither an entry nor a subject would be about nothing.
     */
    public function entryDeleting(SourceEntry $entry): void
    {
        if (! Attestation::query()->where('source_entry_id', $entry->id)->exists()) {
            return;
        }
        $type = array_search($entry->citable_type, Entity::MODELS, true);
        if (! $type || ! $entry->citable_id) {
            return;
        }
        DB::transaction(function () use ($entry, $type) {
            $subject = Entity::query()->firstOrCreate(['type' => $type, 'record_id' => $entry->citable_id]);
            Attestation::query()->where('source_entry_id', $entry->id)->update(['subject_entity_id' => $subject->id]);
            if ($entry->source_id) {
                Attestation::query()->where('source_entry_id', $entry->id)->whereNull('source_id')->update(['source_id' => $entry->source_id]);
            }
            $this->changed($subject->current());
        });
    }

    /**
     * A reviewer split a person in two and these records went to the new one (step 14.890): what was said of them with
     * the old person as the value now names the new one. The saying is the same, about a man the table held as one
     * with another; the split's own audit entry keeps which records moved, and its undo calls this the other way.
     *
     * @param  list<int>  $copies  manuscripts
     * @return int how many attestations
     */
    public function valueSplit(Entity $from, Entity $to, array $copies): int
    {
        if ($copies === [] || $from->is($to)) {
            return 0;
        }

        return DB::transaction(function () use ($from, $to, $copies) {
            $subjects = Entity::query()->where('type', Entity::MANUSCRIPT)->whereIn('record_id', $copies)->get();
            $entries = DB::table('source_entries')->where('citable_type', \App\Models\Manuscript::class)->whereIn('citable_id', $copies)->pluck('id');
            $attestations = Attestation::query()->standing()->where('value_entity_id', $from->id)
                ->where(fn ($q) => $q->whereIn('subject_entity_id', $subjects->pluck('id'))
                    ->orWhere(fn ($q) => $q->whereNull('subject_entity_id')->whereIn('source_entry_id', $entries)))->get();
            foreach ($attestations as $attestation) {
                $attestation->forceFill(['value_entity_id' => $to->id,
                    'value_key' => preg_replace('/^e:' . $from->id . '(?=$|\|)/', 'e:' . $to->id, (string) $attestation->value_key)])->save();
            }
            foreach ($subjects as $subject) {
                $this->changed($subject);
            }
            $this->changed($from);
            $this->changed($to);

            return $attestations->count();
        });
    }

    /** The entity an attestation is about now. */
    public function subjectOf(Attestation $attestation): Entity
    {
        if ($attestation->source_entry_id && ($record = $attestation->sourceEntry?->citable)) {
            return Entity::for($record)->current();
        }
        if ($attestation->subject) {
            return $attestation->subject->current();
        }

        throw new Refused("Attestation {$attestation->id} has neither an entry with a record nor a subject.");
    }

    /** The columns `attest` takes beside its own arguments. */
    private const MORE = ['raw_text', 'certainty', 'hedge_raw', 'alt_group', 'via_attestation_id', 'replaces_id', 'reader',
        'reading_confidence', 'reason', 'author_id', 'suggestion_id', 'source_id', 'cite_volume', 'cite_page',
        'cite_entry', 'citation_raw', 'about'];

    private function definition(string $property): PropertyDefinition
    {
        if (! Registry::has($property)) {
            throw new Refused("No property «{$property}» in the registry.");
        }

        return Registry::get($property);
    }

    private function subject(PropertyDefinition $definition, string $kind, ?SourceEntry $entry, ?Entity $subject, array $more): Entity
    {
        if ($entry && $subject) {
            throw new Refused('An attestation is tied to an entry or to a subject, not both: the entry says what it is about.');
        }
        if ($entry) {
            if ($kind !== Attestation::KIND_SOURCE) {
                throw new Refused("Only a source's attestation is tied to an entry.");
            }
            $record = $entry->citable ?? throw new Refused("Entry {$entry->id} is about no record.");
            $subject = Entity::for($record);
        } elseif (! $subject) {
            throw new Refused('An attestation needs an entry or a subject.');
        } elseif ($kind === Attestation::KIND_SOURCE && empty($more['source_id']) && empty($more['citation_raw'])) {
            throw new Refused('A source\'s attestation without an entry names its source, or keeps the citation as written.');
        }
        if (! in_array($subject->type, $definition->subjectTypes, true)) {
            throw new Refused("«{$definition->key}» is not a property of a {$subject->type}.");
        }

        return $subject;
    }

    private function checkValue(PropertyDefinition $definition, ?Value $value, string $stance): void
    {
        if (! in_array($stance, Attestation::STANCES, true)) {
            throw new Refused("Unknown stance «{$stance}».");
        }
        if ($stance === Attestation::STANCE_ABSENT) {
            if (! $definition->absenceMeaningful) {
                throw new Refused("A source cannot say «none» of «{$definition->key}».");
            }
            if ($value) {
                throw new Refused('«None» has no value.');
            }

            return;
        }
        if (! $value) {
            throw new Refused('An attestation that asserts or denies says a value.');
        }
        if ($value->type !== $definition->valueType) {
            throw new Refused("«{$definition->key}» takes a {$definition->valueType->value}, not a {$value->type->value}.");
        }
        if ($value->isOthers()) {
            if (! $definition->absenceMeaningful || $value->entityId || $stance !== Attestation::STANCE_ASSERTS) {
                throw new Refused("«And others» is only asserted, of a property whose names a source may leave out.");
            }

            return;
        }
        if ($value->type === ValueType::EntityOrName && ($value->text === null || $value->text === '')) {
            throw new Refused('A name is always there, recognised or not.');
        }
        if ($value->entityId) {
            $type = Entity::query()->whereKey($value->entityId)->value('type');
            if (! in_array($type, $definition->valueEntityTypes, true)) {
                throw new Refused("The value of «{$definition->key}» is not a " . ($type ?? 'known entity') . '.');
            }
        }
    }

    private function checkQualifiers(PropertyDefinition $definition, array $qualifiers): void
    {
        if ($unknown = array_diff(array_keys($qualifiers), $definition->qualifiers)) {
            throw new Refused("«{$definition->key}» takes no qualifier «" . implode('», «', $unknown) . '».');
        }
        foreach ($qualifiers as $name => $qualifier) {
            if (array_diff(array_keys($qualifier), ['value_text', 'value_term', 'value_number', 'value_from', 'value_to', 'value_entity_id', 'raw_text'])
                || array_filter($qualifier, fn ($v) => $v !== null && $v !== '') === []) {
                throw new Refused("The qualifier «{$name}» is empty or has an unknown column.");
            }
        }
    }

    /** @param  array<string, array<string, mixed>>  $qualifiers */
    private function key(?Value $value, string $stance, array $qualifiers): string
    {
        $forms = [];
        foreach ($qualifiers as $name => $q) {
            $forms[$name] = $q['value_entity_id'] ?? $q['value_term'] ?? $q['value_text'] ?? $q['value_number']
                ?? (isset($q['value_from']) || isset($q['value_to']) ? ($q['value_from'] ?? '') . '-' . ($q['value_to'] ?? '') : null);
        }
        if ($stance === Attestation::STANCE_ABSENT) {
            return ValueKey::ABSENT;
        }

        return ValueKey::of($value, $forms);
    }

    /**
     * The entities with a statement valued with one of these: who that value is has changed (a merge, or its undoing),
     * so their statements are to be built again.
     *
     * @param  list<int>  $entityIds
     */
    private function referrersChanged(array $entityIds): void
    {
        Entity::query()->whereIn('id', fn ($q) => $q->select('subject_entity_id')->from('statements')
            ->whereIn('value_entity_id', $entityIds))->increment('statements_version');
    }

    /** The entity's statements are no longer what its projection was built from. */
    private function changed(Entity $entity): void
    {
        Entity::query()->whereKey($entity->id)->increment('statements_version');
    }
}
