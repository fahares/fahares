<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Language extends Model
{
    use \App\Models\Concerns\HasTranslations;

    /** The fields shown in the page's language (App\Models\Concerns\HasTranslations). */
    public const TRANSLATABLE = ['name'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'works_count' => 'integer',
        ];
    }

    public function works(): BelongsToMany
    {
        return $this->belongsToMany(Work::class);
    }
}
