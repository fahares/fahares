<?php

namespace App\Models;

use App\Support\TextCorrector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A reader's correction of a piece of a source page's or entry's text (step 14.598, backlog items 131 and 62). One
 * with `source_entries.edit` makes it at once; another's waits for one of them. A typo is written into the text by
 * App\Support\TextCorrector; a mistake of the print is shown on the text, which stays as printed.
 */
class TextCorrection extends Model
{
    // @i18n
    public const KINDS = [
        'typo' => 'غلط تایپی یا خطای اسکن (متن با برگۀ چاپی فرق دارد)',
        'print' => 'غلط چاپی در خود منبع',
    ];

    // @i18n
    public const STATUSES = [
        'pending' => 'در انتظار داوری',
        'applied' => 'در متن اصلاح شد',
        'published' => 'کنار متن آمد',
        'rejected' => 'پذیرفته نشد',
        'reverted' => 'بازگردانده شد',
    ];

    public const MAX_PENDING = 100;

    /** Who may correct a source's text at once and review the corrections of others. */
    public const PERMISSION = 'source_entries.edit';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['linkable_id' => 'integer', 'page' => 'integer', 'applied' => 'array', 'reviewed_at' => 'datetime'];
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

    public function publicName(): string
    {
        return $this->credit_name ?: __(\App\Suggestions\Contributions::ANONYMOUS_LABEL);
    }

    /** The page or entry the piece stands in, as a link: [url, label]. */
    public function place(): array
    {
        $record = $this->linkable;
        if ($record instanceof SourceItem) {
            return [$record->url(), ($record->source?->short_name ?: $record->source?->title) . '، ' . $record->placeLabel()];
        }
        if ($record instanceof SourceVolume) {
            $source = $record->source;

            return [route('source-pages.show', [$source->code, $record->volume_number, $this->page]),
                \App\Support\Num::digits(($source->short_name ?: $source->title) . '، ج ' . $record->volume_number . '، ص ' . $this->page)];
        }

        return [null, ''];
    }

    /**
     * Makes the correction, or sends it to review: one with the permission writes a typo in at once and shows a print
     * mistake at once; another's goes to the reviewers. Returns the error key when a typo cannot be written in.
     */
    public function submit(User $user, ?string $name): ?string
    {
        $this->update(\App\Auth\HeldCredit::columns($user, $name) + ['reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null]);
        if (! $user->can(self::PERMISSION)) {
            $this->update(['status' => 'pending']);
            \App\Notifications\NotificationPreferences::broadcast('corrections.pending', new \App\Notifications\Notice(
                'corrections.pending', 'پیشنهاد تازۀ اصلاح متن منبع', [mb_strimwidth('«' . $this->quote . '» ← «' . $this->replacement . '»', 0, 160, '…')],
                route('admin.text-corrections.index'), 'داوری'), $user->id);

            return null;
        }

        return $this->accept($user);
    }

    /** Writes a typo in, or shows a print mistake: the reviewer's (or the maker's own) yes. */
    public function accept(User $by): ?string
    {
        if ($this->kind === 'typo' && ($error = TextCorrector::apply($this, $by))) {
            return $error;
        }
        $this->update(['status' => $this->kind === 'typo' ? 'applied' : 'published', 'reviewed_by' => $by->id, 'reviewed_at' => now()]);

        return null;
    }

    /** As the page's script reads it: a print mistake shown, or the reader's own correction. */
    public function row(bool $mine): array
    {
        return [
            'id' => 'c' . $this->id, 'correction' => $this->id, 'quote' => $this->quote, 'prefix' => $this->prefix, 'suffix' => $this->suffix,
            'replacement' => $this->replacement, 'kind' => $this->kind, 'reason' => $this->reason, 'mine' => $mine, 'status' => $this->status,
            'name' => $this->publicName(), 'review_note' => $mine ? $this->review_note : null,
        ];
    }
}
