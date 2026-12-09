<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** A bookmark or a note in a desk project, at its place in the user's order (step 14.564). */
class ProjectItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['itemable_id' => 'integer', 'position' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function itemable(): MorphTo
    {
        return $this->morphTo();
    }
}
