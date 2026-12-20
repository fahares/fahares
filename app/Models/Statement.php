<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One value of one property of one entity (backlog item 206; docs/plans/statement-model.md, section 5.5), unique by
 * `value_key`. A statement is computed: the attestations behind it and the judgements on it say everything its own
 * columns say, and a rebuild finds the same row again by its key.
 */
class Statement extends Model
{
    /** Nobody has decided. */
    public const STATUS_CANDIDATE = 'candidate';

    public const STATUS_ACCEPTED = 'accepted';

    /** «قول دیگر»: kept beside the accepted value. */
    public const STATUS_ALTERNATIVE = 'alternative';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUSES = [self::STATUS_CANDIDATE, self::STATUS_ACCEPTED, self::STATUS_ALTERNATIVE,
        self::STATUS_REJECTED, self::STATUS_SUPERSEDED];

    protected $guarded = ['id'];

    protected $attributes = ['status' => self::STATUS_CANDIDATE];

    protected function casts(): array
    {
        return [
            'value_json' => 'array',
            'value_number' => 'decimal:4',
            'support' => 'array',
            'preferred' => 'boolean',
            'position' => 'integer',
        ];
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

    public function attestations(): HasMany
    {
        return $this->hasMany(Attestation::class);
    }

    public function judgements(): HasMany
    {
        return $this->hasMany(Judgement::class);
    }
}
