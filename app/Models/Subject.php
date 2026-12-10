<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subject extends Model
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

    public function getTitleAttribute(): string
    {
        return $this->tr('name') ?? '';
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Subject::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Subject::class, 'parent_id');
    }

    public function getPersianSlugAttribute(): string
    {
        $title = $this->name ?? '';
        $slug = \Illuminate\Support\Str::slug($title, '-', null);
        return $slug ?: 'subject';
    }

    public function getRouteKey(): string
    {
        $slug = $this->persian_slug;
        return $slug ? "{$this->id}-{$slug}" : (string) $this->id;
    }

    public function works(): BelongsToMany
    {
        return $this->belongsToMany(Work::class);
    }
}
