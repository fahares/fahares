<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * The records and source pages a signed-in reader opened lately (step 14.561), for the desk's «بازدیدهای اخیر» and
 * for linking a note. Private; each reader keeps the last `KEEP`.
 */
class RecentView extends Model
{
    public const KEEP = 200;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['viewable_id' => 'integer', 'page' => 'integer', 'viewed_at' => 'datetime'];
    }

    public function viewable(): MorphTo
    {
        return $this->morphTo();
    }

    public function type(): string
    {
        return Bookmark::typeOf(new $this->viewable_type, $this->page) ?? 'manuscript';
    }

    /** Records a view: one upsert, and now and then the reader's oldest views beyond `KEEP` go. */
    public static function record(User $user, Model $record, int $page, string $title): void
    {
        self::upsert(
            [['user_id' => $user->id, 'viewable_type' => $record::class, 'viewable_id' => $record->getKey(), 'page' => $page,
                'title' => mb_substr($title, 0, 255), 'viewed_at' => now()]],
            ['user_id', 'viewable_type', 'viewable_id', 'page'],
            ['title', 'viewed_at'],
        );
        if (random_int(1, 20) === 1) {
            self::prune($user->id);
        }
    }

    public static function prune(int $userId): void
    {
        $cutoff = self::where('user_id', $userId)->orderByDesc('viewed_at')->orderByDesc('id')->skip(self::KEEP)->value('viewed_at');
        if ($cutoff) {
            self::where('user_id', $userId)->where('viewed_at', '<=', $cutoff)->delete();
        }
    }

    /** A merged record's views go to the record it went into; a reader who viewed both keeps the later. */
    public static function moveToTarget(string $class, int $sourceId, int $targetId): void
    {
        foreach (self::where('viewable_type', $class)->where('viewable_id', $sourceId)->get() as $view) {
            $kept = self::where('user_id', $view->user_id)->where('viewable_type', $class)
                ->where('viewable_id', $targetId)->where('page', $view->page)->first();
            if (! $kept) {
                $view->update(['viewable_id' => $targetId]);

                continue;
            }
            if ($view->viewed_at > $kept->viewed_at) {
                $kept->update(['viewed_at' => $view->viewed_at]);
            }
            $view->delete();
        }
    }
}
