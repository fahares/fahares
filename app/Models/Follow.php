<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A work, person or library the user follows from their «میز کار» (step 14.569). Each morning `desk:check-follows`
 * counts what came since `checked_at`: new manuscripts (of the work, the person as author or scribe, or the
 * library), new works (of the person) and others' edits of the record. `news` keeps the counts until the user opens
 * the record's page or marks them seen.
 */
class Follow extends Model
{
    /** The kinds that can be followed: the key in addresses => [class, label]. */
    // @i18n
    public const TYPES = [
        'work' => [Work::class, 'اثر'],
        'person' => [Person::class, 'شخص'],
        'library' => [Library::class, 'کتابخانه'],
    ];

    /** The most a user may follow. */
    public const LIMIT = 500;

    /** The kinds of news, by key => the label of one count. */
    public const NEWS = ['manuscripts' => 'نسخۀ تازه', 'works' => 'اثر تازه', 'edits' => 'ویرایش'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['followable_id' => 'integer', 'checked_at' => 'datetime', 'news' => 'array'];
    }

    public function followable(): MorphTo
    {
        return $this->morphTo();
    }

    public static function typeOf(Model $record): ?string
    {
        foreach (self::TYPES as $key => [$class]) {
            if ($record instanceof $class) {
                return $key;
            }
        }

        return null;
    }

    /** Adds the counts of a run to the ones not yet seen. */
    public function addNews(array $counts): void
    {
        $news = $this->news ?? ['since' => now()->toDateString()];
        foreach (array_filter($counts) as $kind => $n) {
            $news[$kind] = ($news[$kind] ?? 0) + $n;
        }
        $this->news = $news;
    }

    /** «۲ نسخۀ تازه، ۱ ویرایش»; empty when there is none. */
    public function newsLine(): string
    {
        // whole count sentences, one for each kind of news (backlog item 138)
        $count = fn (string $kind) => $this->news[$kind] ?? 0;
        $number = fn (string $kind) => ['count' => \App\Support\Num::num($count($kind))];

        return implode(__('، '), array_filter([
            $count('manuscripts') ? trans_choice(':count نسخۀ تازه', $count('manuscripts'), $number('manuscripts')) : null,
            $count('works') ? trans_choice(':count اثر تازه', $count('works'), $number('works')) : null,
            $count('edits') ? trans_choice(':count ویرایش', $count('edits'), $number('edits')) : null,
        ]));
    }

    /** A merged record's follows go to the record it went into; a user who followed both keeps one. */
    public static function moveToTarget(string $class, int $sourceId, int $targetId): void
    {
        foreach (self::where('followable_type', $class)->where('followable_id', $sourceId)->get() as $follow) {
            $taken = self::where('user_id', $follow->user_id)->where('followable_type', $class)->where('followable_id', $targetId)->exists();
            $taken ? $follow->delete() : $follow->update(['followable_id' => $targetId]);
        }
    }
}
