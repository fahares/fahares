<?php

namespace App\Statements;

use App\Models\Entity;
use Illuminate\Database\Eloquent\Builder;

/**
 * Brings an entity up to date with what was said about it (backlog item 206, step 14.798): its statements are built
 * again and the entity is marked as built from the version the rebuild started from. An entity is stale while
 * `projected_version` is behind `statements_version`; a write that arrives during the rebuild leaves it stale, so it
 * is taken up again.
 *
 * The statements of a property at the stage «live» are laid out in today's columns here too (`Projector::write`), so
 * what a reviewer decided shows on the page at once; no property is at that stage in production yet.
 */
final class Refresh
{
    public function __construct(private readonly Rebuild $rebuild = new Rebuild())
    {
    }

    public function entity(Entity $entity): void
    {
        $projector = new Projector();
        // columns that are not as the model left them were written by other code (a merge of two people, a split, a
        // batch command): they are read as the record's saying before the model writes, so it does not undo them (step 14.890)
        $held = $projector->held($entity);
        if ($held !== null && $held !== $entity->laid_hash && $entity->type === Entity::MANUSCRIPT) {
            (new Readers\RecordFill())->scribes([$entity->record_id]);
        }
        $version = $this->rebuild->of($entity);
        // the model never empties what it has not read: where nothing at all is said of the record, its columns are
        // read first, whoever wrote them
        if ($held !== null && $held === $entity->laid_hash && $entity->type === Entity::MANUSCRIPT
            && ! \App\Models\Statement::query()->where('subject_entity_id', $entity->id)->exists()
            && (new Readers\RecordFill())->scribes([$entity->record_id], force: true)['added'] > 0) {
            $version = $this->rebuild->of($entity->fresh());
        }
        // a property at the stage «live» is laid out in today's columns here, in the same request (step 14.866)
        $projector->write($entity);
        // the entity is stamped even where its version did not move (a rebuild asked for by hand, or of every entity):
        // the nightly compare reads what was built again since the last night by this stamp (step 14.975)
        Entity::query()->whereKey($entity->id)->update(['projected_version' => \Illuminate\Support\Facades\DB::raw('GREATEST(projected_version, ' . (int) $version . ')'),
            'updated_at' => now()]);
        if ($held !== null) {
            Entity::query()->whereKey($entity->id)->update(['laid_hash' => $projector->held($entity)]);
        }
        // the search document holds the people of the copy's other sayings, which no column carries (step 14.924)
        if ($held !== null && $entity->type === Entity::MANUSCRIPT) {
            $entity->record()?->searchable();
        }
    }

    /** The entities whose statements are behind what was said: the queue. */
    public static function stale(): Builder
    {
        return Entity::query()->whereColumn('projected_version', '<', 'statements_version');
    }

    /**
     * What a rebuild would change in the entity's stored statements: nothing, where they are what its attestations
     * and judgements give. The rebuild is run, so a difference is also put right.
     *
     * @return list<string> one line for each row that differed
     */
    public function drift(Entity $entity): array
    {
        $before = $this->snapshot($entity);
        $this->entity($entity);
        $after = $this->snapshot($entity);

        $lines = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $row) {
            if (($before[$row] ?? null) !== ($after[$row] ?? null)) {
                $lines[] = "{$row}: " . ($before[$row] ?? 'missing') . ' → ' . ($after[$row] ?? 'gone');
            }
        }

        return $lines;
    }

    /** @return array<string, string> a line for each statement of the entity and each judgement on them */
    private function snapshot(Entity $entity): array
    {
        $rows = [];
        foreach ($entity->statements()->orderBy('id')->get() as $s) {
            $rows["statement {$s->id}"] = implode(' ', [$s->value_key, $s->status, $s->basis ?? '-', $s->position,
                $s->preferred ? 'preferred' : '', $s->value_entity_id ?? '-', json_encode($s->support)]);
            foreach (\App\Models\Judgement::query()->where('statement_id', $s->id)->orderBy('id')->get() as $j) {
                $rows["judgement {$j->id}"] = "on {$j->statement_id} " . ($j->needs_review ? $j->review_why : 'placed');
            }
            $rows["attestations of {$s->id}"] = \App\Models\Attestation::query()->where('statement_id', $s->id)->orderBy('id')->pluck('id')->implode(',');
        }

        return $rows;
    }
}
