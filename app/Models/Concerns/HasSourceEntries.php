<?php

namespace App\Models\Concerns;

use App\Models\SourceEntry;
use App\Sources\RecordEntries;
use App\Sources\SourceEntrySync;
use App\Support\RecordSources;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * Where a record stands in the sources (step 13.2): its Fankha entry, the library catalogue pages, the addenda and
 * the bibliography, grouped for the record page by sources(). Load RecordSources::RELATIONS with the record.
 *
 * The entries are the record's only source data (backlog item 170): RecordEntries writes them. A deleted record keeps
 * its entries, so the rollback that restores it under its id finds them again.
 */
trait HasSourceEntries
{
    /**
     * The old names of a record's source values (step 14.407, backlog item 170): a writer may still give them on
     * create or update, as a convenience; they are no columns, and the record's entries take them on save.
     */
    public const SOURCE_ATTRIBUTES = ['catalog_id', 'volume_number', 'page_start', 'page_end', 'raw_text', 'sequence_number',
        'bibliography', 'catalog_volume_id', 'catalog_volume_part_id', 'cataloger_id', 'catalog_citation'];

    /** @var \WeakMap<object, array{0: array<string, mixed>, 1: bool}>|null the source values a record was given and whether it is being made, until it is saved */
    private static ?\WeakMap $pendingSources = null;

    /**
     * The old names are no columns, so the guard (guarded = id) would drop them from fill(): a work or a copy takes
     * them as fillable, for its entries to hold (step 14.407).
     */
    public function isFillable($key): bool
    {
        return (($this instanceof \App\Models\Work || $this instanceof \App\Models\Manuscript) && in_array($key, self::SOURCE_ATTRIBUTES, true))
            || parent::isFillable($key);
    }

    /** The source values the record was given on this save, before the entries take them (for a saving hook that reads them). */
    public function givenSources(): array
    {
        $pending = self::$pendingSources ??= new \WeakMap;

        return isset($pending[$this]) ? $pending[$this][0] : [];
    }

    public static function bootHasSourceEntries(): void
    {
        // a library has no source attributes: its entries are written as entries (step 14.405)
        $holds = fn ($record) => $record instanceof \App\Models\Work || $record instanceof \App\Models\Manuscript;

        static::saving(function ($record) use ($holds) {
            if (! $holds($record)) {
                return;
            }
            $given = [];
            // a copy's catalogue citation given in its metadata goes to its citation entry (step 14.413)
            if ($record instanceof \App\Models\Manuscript && $record->isDirty('metadata')) {
                $lifted = RecordEntries::liftCitation(['metadata' => $record->metadata]);
                if (array_key_exists('catalog_citation', $lifted)) {
                    $record->metadata = $lifted['metadata'];
                    array_key_exists('catalog_citation', $record->getAttributes()) || $given['catalog_citation'] = $lifted['catalog_citation'];
                }
            }
            foreach (self::SOURCE_ATTRIBUTES as $name) {
                if (array_key_exists($name, $record->getAttributes())) {
                    $given[$name] = $record->getAttributes()[$name];
                    $record->offsetUnset($name);
                }
            }
            self::$pendingSources ??= new \WeakMap;
            // a record saved again after it was made is not made again: wasRecentlyCreated stays true on the instance
            self::$pendingSources[$record] = [$given, ! $record->exists];
        });

        static::saved(function ($record) use ($holds) {
            if (! $holds($record)) {
                return;
            }
            [$given, $creating] = isset(self::$pendingSources[$record]) ? self::$pendingSources[$record] : [[], false];
            unset(self::$pendingSources[$record]);
            RecordEntries::take($record, $given, $creating);
            $record->unsetRelation('sourceEntries')->unsetRelation('fankhaEntry');
            $record instanceof \App\Models\Manuscript && $record->unsetRelation('citedEntry');
        });
    }

    public function sourceEntries(): MorphMany
    {
        return $this->morphMany(SourceEntry::class, 'citable')->orderBy('sort_order')->orderBy('id');
    }

    public function sources(): RecordSources
    {
        return new RecordSources($this->sourceEntries);
    }

    /**
     * The record's own entry in Fankha (backlog item 170, step 14.399): its place (source_id, volume_number,
     * page_start, page_end, a copy's row as entry_number) and its text. The record's columns of the same names are a
     * copy that goes in phase 5; read this instead. Eager load it for a list.
     */
    public function fankhaEntry(): MorphOne
    {
        return $this->morphOne(SourceEntry::class, 'citable')->whereIn('legacy_type', ['work', 'manuscript']);
    }

    /** The text of the record's Fankha entry: a copy's own line, or a work's entry. */
    public function fankhaText(): ?string
    {
        $entry = $this->fankhaEntry;

        return $entry ? ($this instanceof \App\Models\Manuscript ? $entry->copy_text : $entry->entry_text) : null;
    }

    /**
     * Joins each record's Fankha entry as «fe» (a record of no Fankha place keeps its row), for a query that filters,
     * orders or selects by the Fankha place or text: fe.volume_number, fe.page_start, fe.entry_number, fe.copy_text …
     */
    public function scopeJoinFankha(Builder $query, string $alias = 'fe'): Builder
    {
        $table = $this->getTable();
        $legacy = $this instanceof \App\Models\Manuscript ? 'manuscript' : 'work';
        if (! $query->getQuery()->columns) {
            $query->select("{$table}.*");
        }

        return $query->leftJoin("source_entries as {$alias}", fn ($j) => $j->on("{$alias}.legacy_id", '=', "{$table}.id")->where("{$alias}.legacy_type", $legacy));
    }

    /**
     * Orders by a column of the record's Fankha entry, joined once for all the columns asked for: a subquery for each
     * read the entries of the Qur'an's 7,600 copies six times over (step 14.920). The query's own columns that the
     * entries have too (id, created_at, updated_at) must be written with their table.
     */
    public function scopeOrderByFankhaColumn(Builder $query, string $column, string $direction = 'asc'): Builder
    {
        $alias = 'fankha_order';
        if (! collect($query->getQuery()->joins)->contains(fn ($join) => $join->table === "source_entries as {$alias}")) {
            $query->joinFankha($alias);
        }
        // a record of no Fankha place (a copy made in the panel) comes after Fankha's, in the order it was made (step 14.405)
        return $query->orderByRaw("{$alias}.{$column} is null")->orderBy("{$alias}.{$column}", $direction);
    }

    /** Fankha's order: volume, page, and a copy's row in the work's entry. */
    public function scopeOrderByFankha(Builder $query, string $direction = 'asc', string $alias = 'fe'): Builder
    {
        return $query->joinFankha($alias)->orderBy("{$alias}.volume_number", $direction)->orderBy("{$alias}.page_start", $direction)
            ->orderBy("{$alias}.entry_number", $direction);
    }
}
