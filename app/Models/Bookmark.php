<?php

namespace App\Models;

use App\Support\Fa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A record or a source page a user keeps on their «میز کار» (step 14.551, backlog item 101). Private to the user.
 * A source page is its volume with `page`; every other kind has `page` 0. The kinds and their rows below serve the
 * desk's notes and recent views too (step 14.561); a bookmark's note became a linked note then, and its folder a
 * project (step 14.564).
 */
class Bookmark extends Model
{
    protected $guarded = ['id'];

    /** The kinds that can be bookmarked: the key in addresses and filters => [class, label]. */
    // @i18n
    public const TYPES = [
        'manuscript' => [Manuscript::class, 'نسخه'],
        'work' => [Work::class, 'اثر'],
        'person' => [Person::class, 'شخص'],
        'library' => [Library::class, 'کتابخانه'],
        'source-item' => [SourceItem::class, 'مدخل منبع'],
        'source-page' => [SourceVolume::class, 'صفحۀ منبع'],
    ];

    /** The user's own status of a bookmarked record (step 14.564): key => label. */
    // @i18n
    public const STATUSES = [
        'to-see' => 'باید دید',
        'seen' => 'دیده‌ام',
        'image-requested' => 'تصویر خواسته‌ام',
        'image-have' => 'تصویر دارم',
    ];

    /** A merged record's redirect kind (`entity_redirects.entity_type`) => its class. */
    public const REDIRECT_TYPES = [
        'manuscripts' => Manuscript::class,
        'works' => Work::class,
        'people' => Person::class,
        'libraries' => Library::class,
    ];

    protected function casts(): array
    {
        return ['bookmarkable_id' => 'integer', 'page' => 'integer', 'tags' => 'array'];
    }

    protected static function booted(): void
    {
        // a bookmark taken off leaves its projects (step 14.564)
        static::deleted(fn (self $bookmark) => ProjectItem::where('itemable_type', self::class)->where('itemable_id', $bookmark->id)->delete());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bookmarkable(): MorphTo
    {
        return $this->morphTo();
    }

    public static function classFor(string $type): ?string
    {
        return self::TYPES[$type][0] ?? null;
    }

    public static function typeOf(Model $record, int $page = 0): ?string
    {
        foreach (self::TYPES as $key => [$class]) {
            if ($record instanceof $class && ($class !== SourceVolume::class || $page > 0)) {
                return $key;
            }
        }

        return null;
    }

    public function type(): string
    {
        return self::typeOf(new $this->bookmarkable_type, $this->page) ?? 'manuscript';
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        $class = self::classFor($type);

        return $query->where('bookmarkable_type', $class)->where('page', $type === 'source-page' ? '>' : '=', 0);
    }

    /** The relations the desk's rows read, loaded per kind in one query each. */
    public static function eagerLoads(): array
    {
        return [
            Manuscript::class => ['work.author', 'libraryRecord'],
            Work::class => ['author'],
            SourceItem::class => ['source'],
            SourceVolume::class => ['source'],
        ];
    }

    /**
     * The row's identifying line: the title, the line under it and the address; null when the record is gone.
     *
     * @return array{title: string, sub: ?string, url: string}|null
     */
    public static function describe(?Model $record, int $page = 0): ?array
    {
        return match (true) {
            $record instanceof Manuscript => [
                'title' => $record->work?->primary_title ?? 'نسخۀ خطی',
                'sub' => implode('، ', array_filter([$record->libraryRecord?->name ?? (is_string($record->library) ? $record->library : null), $record->shelfmark ? Fa::digits('ش ' . \App\Support\ShownShelfmark::text($record->shelfmark, $record->library, $record->city)) : null, $record->city])),
                'url' => route('manuscripts.show', $record),
            ],
            $record instanceof Work => [
                'title' => $record->primary_title,
                'sub' => $record->author?->name ?? $record->author_name,
                'url' => route('works.show', $record),
            ],
            $record instanceof Person => ['title' => $record->name, 'sub' => $record->life_span, 'url' => route('people.show', $record)],
            $record instanceof Library => [
                'title' => $record->raw_display_name,
                'sub' => implode('، ', array_filter([$record->city, $record->country !== 'ایران' ? $record->country : null])),
                'url' => route('libraries.show', $record),
            ],
            $record instanceof SourceItem => [
                'title' => $record->title !== '' && $record->title !== null ? $record->title : 'پیش از نخستین مدخل',
                'sub' => $record->source?->title . '، ' . $record->placeLabel(),
                'url' => $record->url(),
            ],
            $record instanceof SourceVolume && $page > 0 && $record->source => [
                'title' => $record->source->title,
                'sub' => Fa::digits('ج ' . $record->volume_number . '، ' . ($record->source->unit === 'ستون' ? 'ستون ' : 'ص ') . $page),
                'url' => route('source-pages.show', [$record->source->code, $record->volume_number, $page]),
            ],
            default => null,
        };
    }

    /**
     * Moves the bookmarks, note links, recent views and follows of a merged record to the record it went into. A user who
     * had both bookmarks keeps one, in the projects of both, and the status of the kept one if it has one. Called
     * where the merge records its redirect.
     */
    public static function moveToTarget(string $redirectType, int $sourceId, int $targetId): void
    {
        $class = self::REDIRECT_TYPES[$redirectType] ?? null;
        if (! $class || $sourceId === $targetId) {
            return;
        }
        $moved = self::where('bookmarkable_type', $class)->where('bookmarkable_id', $sourceId)->get();
        foreach ($moved as $bookmark) {
            $kept = self::where('user_id', $bookmark->user_id)->where('bookmarkable_type', $class)
                ->where('bookmarkable_id', $targetId)->where('page', 0)->first();
            if (! $kept) {
                $bookmark->update(['bookmarkable_id' => $targetId]);

                continue;
            }
            if (! $kept->status && $bookmark->status) {
                $kept->update(['status' => $bookmark->status]);
            }
            foreach (ProjectItem::where('itemable_type', self::class)->where('itemable_id', $bookmark->id)->get() as $item) {
                $taken = ProjectItem::where('project_id', $item->project_id)->where('itemable_type', self::class)->where('itemable_id', $kept->id)->exists();
                $taken ? $item->delete() : $item->update(['itemable_id' => $kept->id]);
            }
            $bookmark->delete();
        }
        NoteLink::moveToTarget($class, $sourceId, $targetId);
        RecentView::moveToTarget($class, $sourceId, $targetId);
        Follow::moveToTarget($class, $sourceId, $targetId);
        // readers' links from the sources' text to the record (step 14.591)
        TextLink::where('target_type', $class)->where('target_id', $sourceId)->update(['target_id' => $targetId]);
    }
}
