<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * «This speaker, here, said this about this property» (backlog item 206; docs/plans/statement-model.md, section
 * 5.2). An attestation belongs to the source's entry, not to a record of the site: when an entry is linked to another
 * record, or two records are merged or split, the attestation is not touched and only stands behind another
 * statement. `statement_id` is computed.
 */
class Attestation extends Model
{
    /** A source wrote it. */
    public const KIND_SOURCE = 'source';

    public const KIND_REVIEWER = 'reviewer';

    /** A user's suggestion. */
    public const KIND_USER = 'user';

    /** Built by a rule of the registry from other statements. */
    public const KIND_INFERENCE = 'inference';

    public const KINDS = [self::KIND_SOURCE, self::KIND_REVIEWER, self::KIND_USER, self::KIND_INFERENCE];

    public const STANCE_ASSERTS = 'asserts';

    public const STANCE_DENIES = 'denies';

    /** The speaker says outright that there is none («بی‌کا»). */
    public const STANCE_ABSENT = 'absent';

    public const STANCES = [self::STANCE_ASSERTS, self::STANCE_DENIES, self::STANCE_ABSENT];

    protected $guarded = ['id'];

    protected $attributes = ['stance' => self::STANCE_ASSERTS, 'about' => 'record'];

    protected function casts(): array
    {
        return [
            'value_json' => 'array',
            'value_number' => 'decimal:4',
            'reading_confidence' => 'integer',
            'retracted_at' => 'datetime',
        ];
    }

    public function sourceEntry(): BelongsTo
    {
        return $this->belongsTo(SourceEntry::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'subject_entity_id');
    }

    public function valueEntity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'value_entity_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(Statement::class);
    }

    public function suggestion(): BelongsTo
    {
        return $this->belongsTo(FieldSuggestion::class, 'suggestion_id');
    }

    /** The readings that still stand. */
    public function scopeStanding($query)
    {
        return $query->whereNull('retracted_at');
    }
}
