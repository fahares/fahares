<?php

namespace App\Statements;

use App\Models\Entity;
use App\Models\Property;
use App\Models\Statement;

/**
 * Lays an entity's statements out in today's tables (backlog item 206, step 14.796). For now it only compares: every
 * property is at the stage «legacy» or «shadow», where the columns are still written by today's code. Writing them
 * from the statements (the stage «live») comes with the property's own phase.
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
        foreach (self::PROJECTIONS as $key => $class) {
            if (! in_array($entity->type, Registry::get($key)->subjectTypes, true)) {
                continue;
            }
            /** @var Projection $projection */
            $projection = new $class();
            $statements = Statement::query()->where('subject_entity_id', $entity->id)
                ->where('property_id', Property::byKey($key)->id)->whereNotNull('basis')->get();
            $computed = $projection->compute($entity, Effective::among($statements));
            $current = $projection->current($entity);
            foreach ($computed as $column => $value) {
                if ($value != ($current[$column] ?? null)) {
                    $differences["{$key}.{$column}"] = ['computed' => $value, 'current' => $current[$column] ?? null];
                }
            }
        }

        return $differences;
    }
}
