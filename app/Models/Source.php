<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A printed work records are described in (step 13.1): Fankha, a library's catalogue, a bibliography or a
 * biographical dictionary. Sources copied from catalogs keep its ids.
 */
class Source extends Model
{
    use \App\Models\Concerns\HasTranslations;

    /**
     * Shown in the page's language: shown_title, title_translation, shown_name (step 14.740), and shown() for the
     * compiler, the publisher, the printing's label and the description (step 14.778).
     */
    public const TRANSLATABLE = ['title', 'short_name', 'compiler', 'publisher', 'edition_label', 'description'];

    public const KIND_LIBRARY_CATALOGUE = 'library_catalogue';

    public const KIND_BIBLIOGRAPHY = 'bibliography';

    public const KIND_BIOGRAPHICAL = 'biographical';

    public const KIND_UNION_CATALOGUE = 'union_catalogue';

    public const KIND_OTHER = 'other';

    /** The year of a volume that was never printed. */
    public const UNPUBLISHED = 'مخطوط';

    /**
     * The default rank of each kind: a library's catalogue, written by one who saw the copies, first; Fankha,
     * compiled from those catalogues, last.
     */
    public const KIND_RANKS = [
        self::KIND_LIBRARY_CATALOGUE => 10,
        self::KIND_BIBLIOGRAPHY => 20,
        self::KIND_BIOGRAPHICAL => 30,
        self::KIND_OTHER => 50,
        self::KIND_UNION_CATALOGUE => 90,
    ];

    /** @i18n */
    public const KIND_LABELS = [
        self::KIND_LIBRARY_CATALOGUE => 'فهرست کتابخانه',
        self::KIND_BIBLIOGRAPHY => 'کتاب‌شناسی',
        self::KIND_BIOGRAPHICAL => 'تراجم',
        self::KIND_OTHER => 'دیگر',
        self::KIND_UNION_CATALOGUE => 'فهرستگان',
    ];

    protected $guarded = ['id'];

    /**
     * A union catalogue, compiled from the printed catalogues, is shown only where the reader sees no first-hand source,
     * and always to editors and verified scholars (steps 14.376 and 14.426), unless it is made with a visibility of its own.
     */
    public const UNION_CATALOGUE_AUDIENCE = ['roles' => ['editor'], 'scholars' => true, 'users' => []];

    /** The visibility columns a new row of the kind is inserted with, for code that writes the table directly. */
    public static function defaultVisibility(?string $kind): array
    {
        return $kind === self::KIND_UNION_CATALOGUE
            ? ['visibility' => \App\Support\SourceVisibility::FALLBACK, 'audience' => json_encode(self::UNION_CATALOGUE_AUDIENCE)]
            : [];
    }

    protected static function booted(): void
    {
        static::creating(function (Source $source) {
            if ($source->kind === self::KIND_UNION_CATALOGUE && ! $source->isDirty('visibility')) {
                $source->visibility = \App\Support\SourceVisibility::FALLBACK;
                $source->audience ??= self::UNION_CATALOGUE_AUDIENCE;
            }
        });
    }

    /**
     * The title or short name in another language (step 14.740): the one written in the panel, or the draft of
     * lang/<language>/sources.php by the source's code. Null when there is neither.
     */
    public function translationOf(string $field, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        if ($locale === config('locales.default') || blank($this->getAttribute($field))) {
            return null;
        }

        return $this->written($field, $locale) ?? self::drafts($locale)[$this->code][$field]
            ?? \App\Support\SourceTerms::of($field, $this->getAttribute($field), $locale);
    }

    /**
     * The compiler, publisher, printing's label or description as the page shows it (step 14.778): the one written
     * in the panel, the draft by the source's code or by the Persian value (lang/<language>/source-terms.php), or
     * the value itself, in Arabic letters for a source written in Arabic. Citations to copy and exports keep the value.
     */
    public function shown(string $field): ?string
    {
        $locale = app()->getLocale();
        $value = $this->getAttribute($field);

        return $this->translationOf($field, $locale)
            ?? ($this->language === $locale ? \App\Support\ArabicSpelling::shown($value, $locale) : $value);
    }

    /** What the page shows of a field while the panel holds nothing for it, for the panel's own list. */
    public function draftOf(string $field, string $locale): ?string
    {
        return self::drafts($locale)[$this->code][$field] ?? \App\Support\SourceTerms::of($field, $this->getAttribute($field), $locale)
            ?? ($this->language === $locale ? \App\Support\ArabicSpelling::shown($this->getAttribute($field), $locale) : null);
    }

    /** @return array<string, array<string, string>> */
    public static function drafts(string $locale): array
    {
        static $drafts = [];

        return $drafts[$locale] ??= is_file($path = lang_path($locale . '/sources.php')) ? require $path : [];
    }

    /**
     * The title as the page shows it (step 14.740). A title is a book's own name and is never replaced by a
     * translation: only a source written in the page's language is shown in that language's letters («الذریعة» as
     * «الذريعة» on an Arabic page). Addresses, citations to copy, exports and comparisons keep `title`.
     */
    public function getShownTitleAttribute(): string
    {
        $locale = app()->getLocale();
        if ($locale === config('locales.default') || $this->language !== $locale) {
            return (string) $this->title;
        }

        return $this->translationOf('title', $locale) ?? \App\Support\ArabicSpelling::shown($this->title, $locale);
    }

    /** The translation of the title of a source in another language, to show beside the title; null when none. */
    public function getTitleTranslationAttribute(): ?string
    {
        $locale = app()->getLocale();

        return $this->language === $locale ? null : $this->translationOf('title', $locale);
    }

    /**
     * The name for a compact place: the short name, the site's own label for the book («فنخا», «مشار فارسی»), in the
     * page's language, or the title as shown_title gives it.
     */
    public function getShownNameAttribute(): string
    {
        if (blank($this->short_name)) {
            return $this->shown_title;
        }
        $locale = app()->getLocale();

        return $this->translationOf('short_name', $locale)
            ?? ($this->language === $locale ? \App\Support\ArabicSpelling::shown($this->short_name, $locale) : $this->short_name);
    }

    protected function casts(): array
    {
        return [
            'rank' => 'integer',
            'volumes_count' => 'integer',
            'metadata' => 'array',
            // its external links, such as an online catalogue's website (step 14.644, App\Support\ExternalLinks)
            'links' => 'array',
            // who sees it always, whatever its visibility (step 14.426, App\Support\SourceVisibility)
            'audience' => 'array',
        ];
    }

    /**
     * A journal (step 14.394, «تراثنا»): each volume is an issue, its pages belong to articles, and it is cited as a
     * journal article, not as a book. Set by `metadata.periodical`.
     */
    public function isPeriodical(): bool
    {
        return ($this->metadata['periodical'] ?? false) === true;
    }

    /** Whether the site has the source's page images; a source it has as text only («فهرستواره منزوی») has none. */
    public function hasPageImages(): bool
    {
        return ($this->metadata['images'] ?? true) !== false;
    }

    /**
     * The signs this source prints its entries with (step 14.159): `origin` and `items` of sign and meaning, from
     * `metadata.legend` or config/source_legends.php by the source's code; a printing without its own has the book's.
     * With a text, only the signs found in it.
     */
    public function legend(?string $text = null): ?array
    {
        $legend = $this->metadata['legend'] ?? config('source_legends.' . $this->code);
        if (! is_array($legend) || empty($legend['items'])) {
            return $this->edition_of_id ? $this->editionOf?->legend($text) : null;
        }

        if ($text !== null) {
            $text = strtr($text, ['ي' => 'ی', 'ك' => 'ک']);
            $legend['items'] = array_values(array_filter($legend['items'], fn (array $item) => preg_match(
                $item['match'] ?? '/(?<![\p{L}\x{200C}])' . preg_quote($item['sign'], '/') . '(?![\p{L}\x{200C}])/u', $text) === 1));
        }

        return $legend['items'] ? $legend : null;
    }

    /**
     * The cover of the printed book (step 13.81): the one uploaded in the panel (cover_path, step 14.925), else
     * public/images/sources/covers/{code}.webp, mostly from mtif.org (scripts/sources/mtif_covers.py); a printing
     * without its own shows the book's.
     */
    public function coverUrl(): ?string
    {
        if ($this->cover_path) {
            return asset("storage/{$this->cover_path}");
        }
        if (is_file(public_path("images/sources/covers/{$this->code}.webp"))) {
            return asset("images/sources/covers/{$this->code}.webp");
        }

        return $this->edition_of_id ? $this->editionOf?->coverUrl() : null;
    }

    /** The source of a code, or the one a folded source's code now stands for. */
    public static function byCode(string $code): ?self
    {
        return static::where('code', $code)->first() ?? static::mergedInto($code);
    }

    /** The source a folded source's code now stands for (sources:merge-split keeps it in metadata.merged_codes). */
    public static function mergedInto(string $code): ?self
    {
        return static::whereJsonContains('metadata->merged_codes', $code)->first();
    }

    public function volumes(): HasMany
    {
        return $this->hasMany(SourceVolume::class)->orderBy('volume_number')->orderBy('id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(SourceEntry::class);
    }

    /** The catalogers who wrote this book, when it is not a library's catalogue (step 14.478, item 41). */
    public function catalogers(): BelongsToMany
    {
        return $this->belongsToMany(Cataloger::class, 'cataloger_source')->withPivot('role')->withTimestamps();
    }

    /** Set the catalogers who wrote it to these ids (step 14.478): the admin form and the rollback of its log. */
    public function syncCatalogers(array $ids): void
    {
        $this->catalogers()->sync(collect($ids)->map(fn ($id) => (int) $id)->filter()->unique()
            ->mapWithKeys(fn ($id) => [$id => ['role' => 'author']])->all());
    }

    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /**
     * Whether the book was never printed: each of its volumes has «مخطوط» for its year, as the catalogue of Masjid-e
     * A'zam that Fankha cites as «ف مخ». A printed catalogue tied to it is another book of the same library, with its
     * own volumes and pages, not another printing of it (step 14.240).
     */
    public function isUnpublished(): bool
    {
        return $this->volumes->isNotEmpty() && $this->volumes->every(fn (SourceVolume $v) => $v->publication_year === self::UNPUBLISHED);
    }

    /**
     * The book this one is tied to: the printing it reprints, or, when that book is unpublished (isUnpublished), the
     * unprinted catalogue of the same library (the Masjid-e A'zam catalogue of 1388 and the one Fankha cites).
     */
    public function editionOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'edition_of_id');
    }

    public function editions(): HasMany
    {
        return $this->hasMany(self::class, 'edition_of_id');
    }
}
