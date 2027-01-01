<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Cataloger extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'birth_year_solar' => 'integer',
            'death_year_solar' => 'integer',
            'birth_year_hijri' => 'integer',
            'death_year_hijri' => 'integer',
            'manuscripts_count' => 'integer',
            'volumes_count' => 'integer',
            'supervised_count' => 'integer',
            'metadata' => 'array',
            'links' => 'array',
        ];
    }

    /** A slug no other cataloger has: the public route uses id + name, so a numeric suffix is harmless */
    public static function uniqueSlug(string $name, ?int $exceptId = null): string
    {
        $base = Str::slug($name, '-', null) ?: 'cataloger';
        $slug = $base;
        for ($i = 2; static::where('slug', $slug)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    public function getPersianSlugAttribute(): string
    {
        $slug = Str::slug($this->name, '-', null);
        if (mb_strlen($slug) > 75) {
            $slug = mb_substr($slug, 0, 75);
            $lastHyphen = mb_strrpos($slug, '-');
            if ($lastHyphen > 30) {
                $slug = mb_substr($slug, 0, $lastHyphen);
            }
        }
        return $slug ?: 'cataloger';
    }

    public function getRouteKey(): string
    {
        $slug = $this->persian_slug;
        return $slug ? "{$this->id}-{$slug}" : (string) $this->id;
    }

    /**
     * The name in the page's language (step 14.696, backlog item 138): on an Arabic page the Arabic spelling, where
     * there is one. Only for what is shown: addresses, comparisons, index fields and exports keep `name`.
     */
    public function tr(string $field, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();

        return $field === 'name' && $locale === 'ar' && filled($this->name_ar) ? $this->name_ar : $this->getAttribute($field);
    }

    /**
     * The Arabic names of these cataloguers, [id => name], for a list built from cached rows that hold the Persian
     * name (the insights pages): empty on a page of another language, with no query.
     *
     * @param  iterable<int>  $ids
     * @return array<int, string>
     */
    public static function arabicNames(iterable $ids, ?string $locale = null): array
    {
        if (($locale ?? app()->getLocale()) !== 'ar') {
            return [];
        }

        return static::whereIn('id', collect($ids)->all())->whereNotNull('name_ar')->where('name_ar', '!=', '')->pluck('name_ar', 'id')->all();
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->name;
    }

    public function getLifeYearsTextAttribute(): ?string
    {
        if ($this->birth_year_solar && $this->death_year_solar) {
            return __(':birth – :death هـ.ش', ['birth' => $this->birth_year_solar, 'death' => $this->death_year_solar]);
        }

        if ($this->death_year_solar) {
            return __('وفات :year هـ.ش', ['year' => $this->death_year_solar]);
        }

        if ($this->birth_year_solar) {
            return __('متولد :year هـ.ش', ['year' => $this->birth_year_solar]);
        }

        if ($this->death_year_hijri) {
            return __('وفات :year هـ.ق', ['year' => $this->death_year_hijri]);
        }

        return null;
    }

    public function getAvatarUrlAttribute(): ?string
    {
        if ($this->avatar_path) {
            if (str_starts_with($this->avatar_path, 'http://') || str_starts_with($this->avatar_path, 'https://')) {
                return $this->avatar_path;
            }
            $clean = ltrim($this->avatar_path, '/');
            $publicFile = public_path('images/' . $clean);
            if (file_exists($publicFile)) {
                return asset('images/' . $clean) . '?v=' . filemtime($publicFile);
            }
            $storageFile = public_path('storage/' . $clean);
            if (file_exists($storageFile)) {
                return asset('storage/' . $clean) . '?v=' . filemtime($storageFile);
            }
            // A path whose file is gone (an upload lost in a redeploy) falls through to the
            // placeholder instead of a broken image.
        }

        if ($this->mtif_entry_id) {
            $publicFile = public_path("images/catalogers/avatars/{$this->mtif_entry_id}.jpg");
            if (file_exists($publicFile)) {
                return asset("images/catalogers/avatars/{$this->mtif_entry_id}.jpg") . '?v=' . filemtime($publicFile);
            }
        }

        return null;
    }

    public function catalogVolumes(): BelongsToMany
    {
        return $this->belongsToMany(CatalogVolume::class, 'catalog_volume_cataloger')
            ->withPivot('role')
            ->withTimestamps();
    }

    /** The bibliographies and books of lives this cataloger wrote (step 14.478, item 41): al-Dhari'a for Aqa Buzurg. */
    public function sources(): BelongsToMany
    {
        return $this->belongsToMany(Source::class, 'cataloger_source')->withPivot('role')->withTimestamps();
    }

    /** The parts of volumes this cataloger wrote (step 13.150). */
    public function catalogVolumeParts(): BelongsToMany
    {
        return $this->belongsToMany(CatalogVolumePart::class, 'catalog_volume_part_cataloger')
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * The copies this cataloger catalogued: those that name them, those of their volumes without parts, and those of
     * the parts they wrote. A volume with parts reaches its copies through them: its own people are its editors
     * (supervisedCopies).
     */
    public function catalogedCopies(): Builder
    {
        // by the copies' citation entries (step 14.402)
        return Manuscript::whereIn('manuscripts.id', DB::query()->fromSub($this->catalogedCopyIds(), 'c')->select('legacy_id'));
    }

    /**
     * The ids of the copies this cataloger catalogued, as «legacy_id» of their citation entries (step 14.402): a union
     * of the three ways a copy comes to them, each read on its own index. One condition with «or» over the entries
     * read the whole table for the largest cataloger (2.8 s against 0.3 s).
     */
    public function catalogedCopyIds(): \Illuminate\Database\Query\Builder
    {
        [$volumes, $parted] = $this->volumeIds();
        $parts = CatalogVolumePart::ready() ? $this->catalogVolumeParts()->pluck('catalog_volume_parts.id') : collect();
        $cited = fn () => SourceEntry::citations()->toBase()->select('legacy_id');
        $own = $volumes->diff($parted)->values()->all() ?: [0];

        $ids = $cited()->where('cataloger_id', $this->id)->union($cited()->whereIn('source_volume_id', $own));
        if (! CatalogVolumePart::ready()) {
            return $ids;
        }
        // the copies Fankha does not cite, by their own entries in the same three ways (step 14.967)
        $firstHand = fn () => SourceEntry::firstHandCatalogued()->toBase()->select('citable_id as legacy_id');

        return $ids->union($cited()->whereIn('catalog_volume_part_id', $parts->all() ?: [0]))
            ->union($firstHand()->where('cataloger_id', $this->id))
            ->union($firstHand()->whereIn('source_volume_id', $own))
            ->union($firstHand()->whereIn('catalog_volume_part_id', $parts->all() ?: [0]));
    }

    /**
     * Those copies' ids («c.legacy_id») with each copy's Fankha entry as «fe», for a page in Fankha's order
     * (catalogedInOrder). A copy Fankha has not (step 14.967) has no «fe».
     */
    public function catalogedCitations(): \Illuminate\Database\Query\Builder
    {
        return DB::query()->fromSub($this->catalogedCopyIds(), 'c')
            ->leftJoin('source_entries as fe', fn ($j) => $j->on('fe.legacy_id', '=', 'c.legacy_id')->where('fe.legacy_type', 'manuscript'));
    }

    /** catalogedCitations() in Fankha's order, then the copies Fankha has not. */
    public function catalogedInOrder(): \Illuminate\Database\Query\Builder
    {
        return $this->catalogedCitations()->orderByRaw('fe.volume_number is null')->orderBy('fe.volume_number')->orderBy('fe.page_start')->orderBy('c.legacy_id');
    }

    /** The citation entries of supervisedCopies(), with the copy's Fankha entry as «fe», for a count. */
    public function supervisedCitations(): \Illuminate\Database\Query\Builder
    {
        [$volumes, $parted] = $this->volumeIds();

        return DB::table('source_entries as c')->select('c.legacy_id')->where('c.legacy_type', 'fankha_citation')->where('c.legacy_index', 0)
            ->whereIn('c.source_volume_id', $volumes->intersect($parted)->values()->all() ?: [0])
            ->join('source_entries as fe', fn ($j) => $j->on('fe.legacy_id', '=', 'c.legacy_id')->where('fe.legacy_type', 'manuscript'));
    }

    /** The copies of the volumes with parts this cataloger is on as a whole: edited or supervised by them. */
    public function supervisedCopies(): Builder
    {
        [$volumes, $parted] = $this->volumeIds();

        return Manuscript::whereCitation(fn ($q) => $q->whereIn('source_volume_id', $volumes->intersect($parted)->values()));
    }

    /** @return array{0: Collection<int, int>, 1: Collection<int, int>} this cataloger's volumes, and those of them with parts */
    private function volumeIds(): array
    {
        $volumes = $this->catalogVolumes()->pluck('catalog_volumes.id')->map(fn ($id) => (int) $id);
        $parted = $volumes->isEmpty() || ! CatalogVolumePart::ready() ? collect() : DB::table('catalog_volume_parts')->whereIn('catalog_volume_id', $volumes)->distinct()->pluck('catalog_volume_id')->map(fn ($id) => (int) $id);

        return [$volumes, $parted];
    }

    /**
     * Takes again the volumes, copies and edited copies of the catalogers given (all when null): the one count every
     * command uses (LinkCatalogVolumesCommand::recountVolumesAndCatalogers and the data commands of step 13).
     *
     * @param  iterable<int>|null  $ids
     */
    public static function recount(?iterable $ids = null): void
    {
        $query = self::query()->when($ids !== null, fn ($q) => $q->whereIn('id', collect($ids)->unique()->values()));
        $query->each(function (self $cataloger) {
            $volumes = $cataloger->catalogVolumes()->pluck('catalog_volumes.id')
                ->merge($cataloger->catalogVolumeParts()->pluck('catalog_volume_parts.catalog_volume_id'))->unique();
            DB::table('catalogers')->where('id', $cataloger->id)->update([
                'volumes_count' => $volumes->count(),
                // counted on the citation entries with the copy's Fankha entry (step 14.402): a lookup of each copy's row
                // took seconds for a large cataloger
                'manuscripts_count' => $cataloger->catalogedCitations()->count(),
                'supervised_count' => $cataloger->supervisedCitations()->count(),
            ]);
        });
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
