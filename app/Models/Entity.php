<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * One narrow row for every thing a statement can be about or point to (backlog item 206; question 10 of
 * docs/plans/statement-model.md). The records of today keep their tables, ids and addresses: an entity names its
 * record by type and id, and is made the first time something is said about the record. A type that has no table of
 * its own (a place, a seal) has only this row.
 */
class Entity extends Model
{
    public const MANUSCRIPT = 'manuscript';

    public const WORK = 'work';

    public const PERSON = 'person';

    public const COLLECTION = 'collection';

    public const LIBRARY = 'library';

    public const CATALOGER = 'cataloger';

    public const SOURCE = 'source';

    /** The types whose records have a table today, with their models. */
    public const MODELS = [
        self::MANUSCRIPT => Manuscript::class,
        self::WORK => Work::class,
        self::PERSON => Person::class,
        self::COLLECTION => ManuscriptCollection::class,
        self::LIBRARY => Library::class,
        self::CATALOGER => Cataloger::class,
        self::SOURCE => Source::class,
    ];

    public const TYPES = [self::MANUSCRIPT, self::WORK, self::PERSON, self::COLLECTION, self::LIBRARY,
        self::CATALOGER, self::SOURCE];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['statements_version' => 'integer', 'projected_version' => 'integer'];
    }

    /** The entity type of a record of today. */
    public static function typeOf(Model $record): string
    {
        $type = array_search($record::class, self::MODELS, true);
        if ($type === false) {
            throw new InvalidArgumentException($record::class . ' is not an entity type.');
        }

        return $type;
    }

    /** The entity of a record, made if this is the first thing said about it. */
    public static function for(Model $record): self
    {
        if (! $record->exists) {
            throw new InvalidArgumentException('A record that is not saved has no entity.');
        }

        return self::query()->firstOrCreate(['type' => self::typeOf($record), 'record_id' => $record->getKey()]);
    }

    /** The record of today behind this entity; null for a type without a table. */
    public function record(): ?Model
    {
        $model = self::MODELS[$this->type] ?? null;

        return $model && $this->record_id ? $model::query()->find($this->record_id) : null;
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    /** The entity that stands for this one now: itself, or the end of its chain of merges. */
    public function current(): self
    {
        $entity = $this;
        for ($hops = 0; $entity->merged_into_id && $hops < 20; $hops++) {
            $entity = $entity->mergedInto;
        }

        return $entity;
    }

    public function statements(): HasMany
    {
        return $this->hasMany(Statement::class, 'subject_entity_id');
    }

    /** Whether the projection is behind what the statements say. */
    public function isStale(): bool
    {
        return $this->projected_version < $this->statements_version;
    }
}
