<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CatalogVolume extends Model
{
    protected $guarded = ['id'];

    /** A volume saved here is a volume of the source registry too, under the same id (step 13.4). */
    protected static function booted(): void
    {
        static::saved(fn (self $volume) => \App\Sources\SourceEntrySync::syncVolume($volume));
    }

    /** Where a scan came from is kept for the record only and never reaches the site or an export. */
    protected $hidden = ['source_url'];

    protected function casts(): array
    {
        return [
            'volume_number' => 'integer',
            'pages_count' => 'integer',
            'manuscripts_count' => 'integer',
            'page_first' => 'integer',
            'page_last' => 'integer',
            'metadata' => 'array',
        ];
    }

    /** The volume of the source registry under the same id (step 13.4). */
    public function sourceVolume(): BelongsTo
    {
        return $this->belongsTo(SourceVolume::class, 'id');
    }

    /** The title as the page shows it (step 14.778, SourceVolume::shown_title). */
    public function getShownTitleAttribute(): ?string
    {
        return app()->getLocale() === config('locales.default') ? $this->title : ($this->sourceVolume?->shown_title ?? $this->title);
    }

    public function getCoverImageUrlAttribute(): ?string
    {
        if ($this->cover_image_path) {
            if (str_starts_with($this->cover_image_path, 'http://') || str_starts_with($this->cover_image_path, 'https://')) {
                return $this->cover_image_path;
            }
            return asset('storage/' . ltrim($this->cover_image_path, '/'));
        }

        return null;
    }

    public function catalogers(): BelongsToMany
    {
        return $this->belongsToMany(Cataloger::class, 'catalog_volume_cataloger')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function primaryCataloger()
    {
        return $this->catalogers()->wherePivot('role', 'cataloger')->first() ?? $this->catalogers()->first();
    }

    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    public function catalog(): BelongsTo
    {
        return $this->belongsTo(Catalog::class);
    }

    /** The catalogues of the libraries this volume holds, each with its catalogers (step 13.150). */
    public function parts(): HasMany
    {
        return $this->hasMany(CatalogVolumePart::class)->orderBy('sort')->orderBy('id');
    }

    /** The volume Fankha cites, of which this row is another printing (backlog item 51). */
    public function editionOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'edition_of_id');
    }

    public function editions(): HasMany
    {
        return $this->hasMany(self::class, 'edition_of_id');
    }

    /** The title without the trailing « - جلد دوم», as the viewer header and the link show it. */
    public function getShortTitleAttribute(): string
    {
        return trim(preg_replace('/\s*[-–]\s*جلد\s+\S+\s*$/u', '', (string) $this->title));
    }
}
