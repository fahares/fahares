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
     * Whether a reader sees any note on a piece of this page's text: one of their own, or another's published one.
     * The page then opens with room for the margin the notes stand in (step 14.678).
     */
    public static function shownOn(Model $record, int $page, ?User $user): bool
    {
        return self::where('linkable_type', $record::class)->where('linkable_id', $record->getKey())
            ->where('page', $page)->whereNotNull('quote')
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
