<?php

namespace App\Models;

use App\Support\PageImages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

/**
 * A source page or entry in the user's reading queue (step 14.570): read in `position` order, «خواندم» marks it read
 * and opens the next unread one.
 */
class ReadingItem extends Model
{
    /** The kinds that may be queued: Bookmark's type keys. */
    public const TYPES = ['source-page', 'source-item'];

    public const LIMIT = 1000;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['readable_id' => 'integer', 'page' => 'integer', 'position' => 'integer', 'read_at' => 'datetime'];
    }

    public function readable(): MorphTo
    {
        return $this->morphTo();
    }

    public function url(): ?string
    {
        return Bookmark::describe($this->readable, $this->page)['url'] ?? null;
    }

    /** Puts a page or entry at the end of the queue, or brings a read one back unread; the item. */
    public static function enqueue(User $user, Model $record, int $page = 0): self
    {
        $item = self::firstOrNew(['user_id' => $user->id, 'readable_type' => $record::class, 'readable_id' => $record->getKey(), 'page' => $page]);
        if (! $item->exists || $item->read_at) {
            $item->position = (int) self::where('user_id', $user->id)->max('position') + 1;
            $item->read_at = null;
        }
        $row = Bookmark::describe($record, $page);
        $item->title = mb_substr(($row['title'] ?? '') . ($page ? '، ' . ($row['sub'] ?? '') : ''), 0, 255);
        $item->save();

        return $item;
    }

    /** The user's next unread item after this one in the queue, or the first unread one. */
    public static function nextFor(User $user, ?self $after = null): ?self
    {
        $unread = fn () => self::where('user_id', $user->id)->whereNull('read_at')->orderBy('position')->orderBy('id');

        return ($after ? $unread()->where('position', '>', $after->position)->first() : null) ?? $unread()->first();
    }

    /**
     * Up to $count pages of the volume after $page: the pages that have their own text, or else those its entries
     * cover.
     *
     * @return int[]
     */
    public static function followingPages(SourceVolume $volume, int $page, int $count): array
    {
        $pages = DB::table('source_pages')->where('source_volume_id', $volume->id);
        if ((clone $pages)->exists()) {
            return $pages->where('page', '>', $page)->orderBy('page')->limit($count)->pluck('page')->map(fn ($p) => (int) $p)->all();
        }
        $last = (int) SourceItem::where('source_volume_id', $volume->id)->max('page_end');

        if ($last > $page) {
            return range($page + 1, min($last, $page + $count));
        }
        // a volume the site has as page images only (step 14.849)
        for ($next = []; count($next) < $count && ($page = PageImages::step($volume, $page, 1)) !== null;) {
            $next[] = $page;
        }

        return $next;
    }
}
