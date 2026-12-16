<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** A record a desk note is about (step 14.561). `user_id` is the note's, so a record page finds its reader's notes. */
class NoteLink extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['linkable_id' => 'integer', 'page' => 'integer', 'lost' => 'boolean'];
    }

    public function note(): BelongsTo
    {
        return $this->belongsTo(Note::class);
    }

    public function linkable(): MorphTo
    {
        return $this->morphTo();
    }

    public function type(): string
    {
        return Bookmark::typeOf(new $this->linkable_type, $this->page) ?? 'manuscript';
    }

    /**
     * The records whose notes stand on one printed text (step 14.687): a source page's own and those of the entries
     * printed on it, an entry's own and those of its pages. It is one text under two addresses, so a note written on
     * either is shown on both, where its piece is found. The record itself comes first: [class, id, page].
     *
     * @return list<array{0: class-string, 1: int, 2: int}>
     */
    public static function textTargets(Model $record, int $page): array
    {
        $targets = [[$record::class, (int) $record->getKey(), $page]];
        if ($record instanceof SourceVolume && $page) {
            SourceItem::where('source_volume_id', $record->id)->where('page_start', '<=', $page)->where('page_end', '>=', $page)
                ->limit(100)->pluck('id')->each(function ($id) use (&$targets) { $targets[] = [SourceItem::class, (int) $id, 0]; });
        } elseif ($record instanceof SourceItem && $record->source_volume_id && $record->page_start) {
            // an entry runs over a few pages; one of hundreds is not an entry's text but a mistake of its pages
            foreach (range($record->page_start, min(max($record->page_start, (int) $record->page_end), $record->page_start + 30)) as $p) {
                $targets[] = [SourceVolume::class, (int) $record->source_volume_id, $p];
            }
        }

        return $targets;
    }

    /** The links to any of these records' text, from textTargets(). */
    public function scopeOnText(\Illuminate\Database\Eloquent\Builder $query, array $targets): void
    {
        $query->where(function ($q) use ($targets) {
            foreach ($targets as [$type, $id, $page]) {
                $q->orWhere(fn ($q) => $q->where('linkable_type', $type)->where('linkable_id', $id)->where('page', $page));
            }
        });
    }

    /**
     * Whether a reader sees any note on a piece of this page's text: one of their own, or another's published one.
     * The page then opens with room for the margin the notes stand in (step 14.678).
     */
    public static function shownOn(Model $record, int $page, ?User $user): bool
    {
        return self::query()->onText(self::textTargets($record, $page))->whereNotNull('quote')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('lost', false)
                ->whereHas('note', fn ($q) => $q->where('public_status', 'published')))
                ->when($user, fn ($q) => $q->orWhere('user_id', $user->id)))
            ->exists();
    }

    /** The links of a merged record go to the record it went into; a note linked to both keeps one. */
    public static function moveToTarget(string $class, int $sourceId, int $targetId): void
    {
        foreach (self::where('linkable_type', $class)->where('linkable_id', $sourceId)->get() as $link) {
            $taken = self::where('note_id', $link->note_id)->where('linkable_type', $class)
                ->where('linkable_id', $targetId)->where('page', $link->page)->exists();
            $taken ? $link->delete() : $link->update(['linkable_id' => $targetId]);
        }
    }
}
