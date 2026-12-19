<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fahares' mark on a source's text (step 14.762): «اصلاح فهارس» on the old value an entry printed, or «افزودۀ
 * فهارس» on its head when it printed neither value. Made and removed only by App\Suggestions\TextMarks.
 */
class TextMark extends Model
{
    public const CORRECTED = 'corrected';

    public const ADDED = 'added';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['linkable_id' => 'integer', 'page' => 'integer'];
    }

    public function suggestion(): BelongsTo
    {
        return $this->belongsTo(FieldSuggestion::class, 'field_suggestion_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(SourceEntry::class, 'source_entry_id');
    }

    /** The marks on any of these records' text, from NoteLink::textTargets(). */
    public function scopeOnText(\Illuminate\Database\Eloquent\Builder $query, array $targets): void
    {
        $query->where(function ($q) use ($targets) {
            foreach ($targets as [$type, $id, $page]) {
                $q->orWhere(fn ($q) => $q->where('linkable_type', $type)->where('linkable_id', $id)->where('page', $page));
            }
        });
    }

    /** The mark's sentence, in the page's language: what was corrected or added, and on whose suggestion. */
    public function sentence(): string
    {
        $field = \App\Suggestions\SuggestionRegistry::field((string) $this->entry?->citable_type, $this->field_name);
        $label = __($field['label'] ?? $this->field_name);

        return $this->kind === self::CORRECTED
            ? __('در فهارس اصلاح شد: «:field» «:old» نیست، «:new» است.', ['field' => $label, 'old' => $this->old_value, 'new' => $this->new_value])
            : __('افزودۀ فهارس: «:field» «:new» است.', ['field' => $label, 'new' => $this->new_value]);
    }

    /** The name the suggestion is public under («یک پژوهشگر» without one). */
    public function creditName(): string
    {
        return trim((string) $this->suggestion?->credit_name) ?: __(\App\Suggestions\Contributions::ANONYMOUS_LABEL);
    }
}
