<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A reader's link from a piece of a source page's or entry's text to a record of the site (step 14.591, backlog
 * item 119). The piece is held by its words, as a note's (App\Support\TextAnchor). Published at once by one with
 * `notes.publish`, else reviewed by one with `notes.review`; shown under the name its maker chose.
 */
class TextLink extends Model
{
    /** The records a piece of text may be linked to, by the type the page's script sends. */
    public const TARGETS = [
        'person' => Person::class,
        'work' => Work::class,
        'manuscript' => Manuscript::class,
        'library' => Library::class,
        'source' => Source::class,
        // one page of a source: the target is its volume, and target_page the page (step 14.693)
        'page' => SourceVolume::class,
    ];

    public const MAX_PENDING = 100;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['linkable_id' => 'integer', 'target_id' => 'integer', 'target_page' => 'integer', 'page' => 'integer', 'lost' => 'boolean', 'reviewed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function linkable(): MorphTo
    {
        return $this->morphTo();
    }

    public function target(): MorphTo
    {
        return $this->morphTo();
    }

    public function targetType(): string
    {
        return array_search($this->target_type, self::TARGETS, true) ?: 'person';
    }

    /** The target as the page shows it: its title, kind, address; null when it is gone. */
    public function targetRow(): ?array
    {
        if (! $this->target) {
            return null;
        }
        if ($this->target instanceof SourceVolume) {
            return self::pageRow($this->target, (int) $this->target_page);
        }
        $row = \App\Suggestions\SuggestionRegistry::describe($this->target);

        return ['label' => $row['label'], 'sub' => $row['sub'] ?? null, 'url' => $row['url'] ?? null,
            'type' => \App\Suggestions\SuggestionRegistry::typeLabel($this->target_type)];
    }

    /**
     * A page of a source as a target (step 14.693): «[source title]، ج ۳، ص ۱۲۰», without the volume for a source of
     * one volume; null when the source is gone or the page no longer in the volume.
     */
    public static function pageRow(SourceVolume $volume, int $page): ?array
    {
        $source = $volume->source;
        if (! $source || $page < 1) {
            return null;
        }

        return ['label' => $source->title . '، ' . self::place($volume, $page), 'sub' => null,
            'url' => route('source-pages.show', [$source->code, $volume->volume_number, $page]), 'type' => __('صفحۀ منبع')];
    }

    /** «ج ۳، ص ۱۲۰», or «ص ۱۲۰» in a source of one volume; «ستون» for a source numbered by columns. */
    public static function place(SourceVolume $volume, int $page): string
    {
        $many = SourceVolume::where('source_id', $volume->source_id)->distinct()->count('volume_number') > 1;
        $unit = __($volume->source?->unit === 'ستون' ? 'ستون' : 'ص') . ' ' . $page;

        return \App\Support\Num::digits($many ? __('ج') . ' ' . $volume->volume_number . '، ' . $unit : $unit);
    }

    public function publicName(): string
    {
        return $this->credit_name ?: __(\App\Suggestions\Contributions::ANONYMOUS_LABEL);
    }

    /** Sends the link to review, or publishes it at once for one with `notes.publish`. */
    public function submit(User $user, ?string $name): void
    {
        $direct = $user->can('notes.publish');
        $this->update(\App\Auth\HeldCredit::columns($user, $name) + [
            'status' => $direct ? 'published' : 'pending', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null,
        ]);
        if (! $direct) {
            \App\Notifications\NotificationPreferences::broadcast('notes.pending', new \App\Notifications\Notice(
                'notes.pending', 'پیوند تازه از متن منبع برای داوری', [mb_strimwidth('«' . $this->quote . '»', 0, 120, '…')],
                route('admin.text-links.index'), 'داوری'), $user->id);
        }
    }
}
