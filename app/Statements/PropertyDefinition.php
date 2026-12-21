<?php

namespace App\Statements;

use InvalidArgumentException;

/**
 * What one property is (docs/plans/statement-model.md, section 5.1): the part of the registry that lives in code.
 * The `properties` table holds a row for each, kept in step by `statements:sync-properties`.
 */
final class PropertyDefinition
{
    /** One value for the subject. */
    public const SINGLE = 'single';

    /** Several values side by side. */
    public const MULTI = 'multi';

    /** One value for each part of the subject (a scribe for each run of leaves). */
    public const SINGLE_PER_PART = 'single_per_part';

    public const CARDINALITIES = [self::SINGLE, self::MULTI, self::SINGLE_PER_PART];

    /** The columns are the data and nothing is built. */
    public const STAGE_LEGACY = 'legacy';

    /** Statements are built and compared with the columns; the columns are still written. */
    public const STAGE_SHADOW = 'shadow';

    /** The columns are a projection of the statements. */
    public const STAGE_LIVE = 'live';

    public const STAGES = [self::STAGE_LEGACY, self::STAGE_SHADOW, self::STAGE_LIVE];

    /** The qualifiers, defined once for every property (section 5.4). */
    public const QUALIFIERS = ['part', 'role_label', 'time', 'place', 'label', 'order', 'kind', 'named_as'];

    /**
     * @param  string  $key  stable, and without the subject's type in it (`scribe`, not `manuscript.scribe`)
     * @param  string  $label  the Persian name, for the panel
     * @param  list<string>  $subjectTypes  the entity types it can be said of (App\Models\Entity::TYPES)
     * @param  list<string>  $qualifiers  the qualifiers it takes
     * @param  bool  $absenceMeaningful  whether a source can say «it has none» («بی‌کا»)
     * @param  list<string>  $valueEntityTypes  for an entity value, the types the value may be
     * @param  string|null  $inverseLabel  the relation named from the other side
     * @param  list<string>  $projection  the columns and tables of today it is projected to
     * @param  list<string>  $neighbours  the entity types whose projection reads it too
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly array $subjectTypes,
        public readonly ValueType $valueType,
        public readonly string $cardinality,
        public readonly array $qualifiers = [],
        public readonly bool $absenceMeaningful = false,
        public readonly array $valueEntityTypes = [],
        public readonly ?string $inverseLabel = null,
        public readonly array $projection = [],
        public readonly array $neighbours = [],
        public readonly string $stage = self::STAGE_LEGACY,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_]{1,59}$/', $key)) {
            throw new InvalidArgumentException("Property key «{$key}» is not a lower-case word.");
        }
        if (! in_array($cardinality, self::CARDINALITIES, true)) {
            throw new InvalidArgumentException("Property «{$key}»: unknown cardinality «{$cardinality}».");
        }
        if (! in_array($stage, self::STAGES, true)) {
            throw new InvalidArgumentException("Property «{$key}»: unknown stage «{$stage}».");
        }
        if ($subjectTypes === []) {
            throw new InvalidArgumentException("Property «{$key}» names no subject type.");
        }
        if ($unknown = array_diff($qualifiers, self::QUALIFIERS)) {
            throw new InvalidArgumentException("Property «{$key}»: unknown qualifier «" . implode('», «', $unknown) . '».');
        }
        if ($cardinality === self::SINGLE_PER_PART && ! in_array('part', $qualifiers, true)) {
            throw new InvalidArgumentException("Property «{$key}» is single for each part but takes no part qualifier.");
        }
        $entityValued = in_array($valueType, [ValueType::Entity, ValueType::EntityOrName], true);
        if ($entityValued !== ($valueEntityTypes !== [])) {
            throw new InvalidArgumentException("Property «{$key}»: the value's entity types go with an entity value, and only with one.");
        }
    }

    /** The row of the `properties` table for this definition. */
    public function row(): array
    {
        return [
            'key' => $this->key,
            'value_type' => $this->valueType->value,
            'cardinality' => $this->cardinality,
            'absence_meaningful' => $this->absenceMeaningful,
            'stage' => $this->stage,
            'is_core' => true,
        ];
    }
}
