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
