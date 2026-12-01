<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One edit or retraction of a suggestion by its submitter (backlog item 33): what the suggestion was before it.
 * `before` holds suggested_value, rationale_citation, payload and current_value, and the decision it reopened
 * (reviewed_by, reviewed_at, public_note, standing).
 */
class FieldSuggestionRevision extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['before' => 'array'];
    }

    public function suggestion(): BelongsTo
    {
        return $this->belongsTo(FieldSuggestion::class, 'field_suggestion_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
