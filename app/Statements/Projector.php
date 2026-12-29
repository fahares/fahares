<?php

namespace App\Statements;

use App\Models\Entity;
use App\Models\Property;
use App\Models\Statement;

/**
 * Lays an entity's statements out in today's tables (backlog item 206, step 14.796). A property at the stage «legacy»
 * or «shadow» is only compared: its columns are still written by today's code. One at the stage «live»
 * (`Registry::live`, step 14.866) is written from the statements; none is live in production yet.
 */
final class Projector
{
    /** @var array<string, class-string<Projection>> by property key */
    public const PROJECTIONS = ['scribe' => ScribeProjection::class];

    /**
     * Where what the statements give differs from what the tables hold.
     *
     * @return array<string, array{computed: mixed, current: mixed}> by «property.column»
     */
    public function differences(Entity $entity): array
    {
        $differences = [];
        foreach ($this->laidOut($entity) as $key => [, $computed, $current]) {
            foreach ($computed as $column => $value) {
                if ($value != ($current[$column] ?? null)) {
                    $differences["{$key}.{$column}"] = ['computed' => $value, 'current' => $current[$column] ?? null];
                }
            }
        }

        return $differences;
    }

    /**
     * Writes the entity's properties that are at the stage «live» to today's tables (step 14.866): what its statements
     * give, where the tables hold something else. A property at another stage is left to today's writers. An entity
     * whose record is gone has nothing to write to.
     *
     * @return array<string, array{old: mixed, new: mixed}> what was changed, by «property.column»
     */
    public function write(Entity $entity): array
    {
        $changed = [];
        foreach ($this->laidOut($entity, liveOnly: true) as $key => [$projection, $computed, $current]) {
            foreach ($projection->write($entity, $computed, $current) as $column => $change) {
                $changed["{$key}.{$column}"] = $change;
            }
        }

        return $changed;
    }

    /**
     * A fingerprint of what the tables hold for the entity's properties at the stage «live» (step 14.890); null where it
     * has none. `entities.laid_hash` keeps it as the model last left the tables.
     */
    public function held(Entity $entity): ?string
    {
        $held = [];
        foreach (self::PROJECTIONS as $key => $class) {
            if (in_array($entity->type, Registry::get($key)->subjectTypes, true) && Registry::live($key) && ! $entity->merged_into_id && $entity->record() !== null) {
                $held[$key] = (new $class())->current($entity);
            }
        }

        return $held === [] ? null : sha1(json_encode($held, JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, array{0: Projection, 1: array, 2: array}> the projection, what it computes and what the tables hold, by property */
    private function laidOut(Entity $entity, bool $liveOnly = false): array
    {
        $out = [];
        foreach (self::PROJECTIONS as $key => $class) {
            if (! in_array($entity->type, Registry::get($key)->subjectTypes, true) || ($liveOnly && ! Registry::live($key))) {
                continue;
            }
            if ($liveOnly && ($entity->merged_into_id || $entity->record() === null)) {
                continue;
            }
            /** @var Projection $projection */
            $projection = new $class();
            $statements = Statement::query()->where('subject_entity_id', $entity->id)
                ->where('property_id', Property::byKey($key)->id)->whereNotNull('basis')->get();
            $out[$key] = [$projection, $projection->compute($entity, Effective::among($statements)), $projection->current($entity)];
        }

        return $out;
    }
}
