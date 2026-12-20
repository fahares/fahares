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
 * Laying the statements out in today's columns (a property at the stage «live») will happen here too; no property is
 * at that stage yet.
 */
final class Refresh
{
    public function __construct(private readonly Rebuild $rebuild = new Rebuild())
    {
    }

    public function entity(Entity $entity): void
    {
        $version = $this->rebuild->of($entity);
        Entity::query()->whereKey($entity->id)->where('projected_version', '<', $version)->update(['projected_version' => $version]);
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
