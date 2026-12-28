<?php

namespace App\Statements;

use App\Models\Entity;

/**
 * How one property is laid out in today's tables (backlog item 206, step 14.796; docs/plans/statement-model.md,
 * section 9). A projection is a pure function of the statements in effect: `compute` says what the columns and child
 * rows would hold, `current` reads what they hold, both in the same shape, so the two can be compared before anything
 * is written (the «shadow» stage) and checked afterwards (the auditing sweep).
 */
interface Projection
{
    /** The key of the property in the registry. */
    public function property(): string;

    /**
     * @param  list<array{statement: \App\Models\Statement, attestation: ?\App\Models\Attestation, basis: string}>  $effective
     * @return array<string, mixed> by column, or by table for child rows
     */
    public function compute(Entity $entity, array $effective): array;

    /** @return array<string, mixed> the same shape, from today's tables */
    public function current(Entity $entity): array;

    /**
     * Writes what `compute` gave to today's tables, for a property at the stage «live» (step 14.866): only what
     * differs from `$current`, and what the tables hold beside it (a row's note, its label) stays.
     *
     * @return array<string, array{old: mixed, new: mixed}> what was changed, by column or table
     */
    public function write(Entity $entity, array $computed, array $current): array;
}
