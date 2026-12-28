<?php

namespace App\Statements;

use App\Models\Entity;
use App\Models\Property;
use InvalidArgumentException;

/**
 * The properties the statement model knows (backlog item 206; docs/plans/statement-model.md, section 5.1, and the
 * draft of all of them in docs/plans/statement-model-registry.md). A core property is defined here, in code, and its
 * row in `properties` follows: `statements:sync-properties` writes the rows, and RegistryTest fails when they differ.
 * A property enters this list in the phase that moves it; until then its columns are the data.
 */
final class Registry
{
    /** @var array<string, PropertyDefinition>|null */
    private static ?array $definitions = null;

    /** @return array<string, PropertyDefinition> by key */
    public static function all(): array
    {
        return self::$definitions ??= self::keyed([
            new PropertyDefinition(
                key: 'scribe',
                label: 'کاتب',
                subjectTypes: [Entity::MANUSCRIPT],
                valueType: ValueType::EntityOrName,
                cardinality: PropertyDefinition::SINGLE_PER_PART,
                qualifiers: ['part', 'role_label', 'order', 'named_as'],
                absenceMeaningful: true,
                valueEntityTypes: [Entity::PERSON],
                inverseLabel: 'نسخه‌هایی که کتابت کرده',
                projection: ['manuscript_people', 'manuscripts.scribe_id', 'manuscripts.scribe_name', 'manuscripts.is_bika', 'manuscripts.has_other_scribes'],
                neighbours: [Entity::PERSON],
                // filled in production and compared every night with the columns (step 14.845)
                stage: PropertyDefinition::STAGE_SHADOW,
            ),
        ]);
    }

    public static function get(string $key): PropertyDefinition
    {
        return self::all()[$key] ?? throw new InvalidArgumentException("No property «{$key}» in the registry.");
    }

    /**
     * The stage the property is at now: «live» where the configuration says so (`statements.live`), so a property
     * goes live, and back, without a release; else the stage of its definition.
     */
    public static function stage(string $key): string
    {
        return in_array($key, (array) config('statements.live', []), true) ? PropertyDefinition::STAGE_LIVE : self::get($key)->stage;
    }

    public static function live(string $key): bool
    {
        return self::stage($key) === PropertyDefinition::STAGE_LIVE;
    }

    public static function has(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    /**
     * Brings the `properties` table in step with the code: a row for each definition, with its values. A row whose
     * definition is gone is left alone (attestations may point at it) and reported.
     *
     * @return array{created: list<string>, updated: list<string>, orphaned: list<string>}
     */
    public static function sync(): array
    {
        $report = ['created' => [], 'updated' => [], 'orphaned' => []];
        $rows = Property::query()->get()->keyBy('key');

        foreach (self::all() as $key => $definition) {
            $row = $rows->get($key);
            if (! $row) {
                Property::query()->create($definition->row());
                $report['created'][] = $key;

                continue;
            }
            $row->fill($definition->row());
            if ($row->isDirty()) {
                $row->save();
                $report['updated'][] = $key;
            }
        }
        $report['orphaned'] = $rows->where('is_core', true)->keys()->diff(array_keys(self::all()))->values()->all();

        return $report;
    }

    /**
     * What differs between the table and the code, without writing: empty when they are in step.
     *
     * @return list<string>
     */
    public static function drift(): array
    {
        $rows = Property::query()->get()->keyBy('key');
        $drift = [];
        foreach (self::all() as $key => $definition) {
            $row = $rows->get($key);
            if (! $row) {
                $drift[] = "{$key}: no row";

                continue;
            }
            foreach ($definition->row() as $column => $value) {
                if ($row->getAttribute($column) != $value) {
                    $drift[] = "{$key}.{$column}";
                }
            }
        }
        foreach ($rows->where('is_core', true)->keys()->diff(array_keys(self::all())) as $key) {
            $drift[] = "{$key}: no definition";
        }

        return $drift;
    }

    /**
     * @param  list<PropertyDefinition>  $definitions
     * @return array<string, PropertyDefinition>
     */
    private static function keyed(array $definitions): array
    {
        $keyed = [];
        foreach ($definitions as $definition) {
            if (isset($keyed[$definition->key])) {
                throw new InvalidArgumentException("Property «{$definition->key}» is defined twice.");
            }
            foreach ($definition->subjectTypes as $type) {
                if (! in_array($type, Entity::TYPES, true)) {
                    throw new InvalidArgumentException("Property «{$definition->key}»: unknown subject type «{$type}».");
                }
            }
            foreach ($definition->valueEntityTypes as $type) {
                if (! in_array($type, Entity::TYPES, true)) {
                    throw new InvalidArgumentException("Property «{$definition->key}»: unknown value type «{$type}».");
                }
            }
            $keyed[$definition->key] = $definition;
        }

        return $keyed;
    }
}
