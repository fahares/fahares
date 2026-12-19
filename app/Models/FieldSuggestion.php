<?php

namespace App\Models;

use App\Suggestions\SuggestionRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class FieldSuggestion extends Model
{
    // The ready-made grounds of the suggestion form, as they are stored (<x-suggest.desk>, $config['basis'])
    // @i18n
    public const GROUNDS = [
        'غلط تایپی یا املایی است',
        'نسخه را خودم دیده‌ام',
        'نسخه یا چاپ اثر را خودم دیده‌ام',
        'از خود کتابخانه می‌دانم',
        'در فهرست یا منبع چاپی چنین آمده',
        'دلیل یا منبع دیگر',
    ];

    /** The ground that is only a heading for the submitter's own words: shown without it (groundsIn) */
    public const OTHER_GROUND = 'دلیل یا منبع دیگر';

    protected $guarded = ['id'];

    /** Standings of an approved field suggestion; see the add_opinions migration. */
    public const STANDINGS = [
        'adopted' => 'مقدار منتخب',
        'alternative' => 'قول دیگر',
        'superseded' => 'منسوخ',
        'edit' => 'ویرایش',
    ];

    /** Taken back by its submitter before a decision; an edit sends it to the queue again (backlog item 33). */
    public const RETRACTED = 'retracted';

    /** The kinds the submitter edits; a vote of «تصحیح جمعی» is a choice, not a text (review_queue). */
    public const EDITABLE_KINDS = ['field', 'general', 'relation', 'note', 'feedback'];

    /** The statuses the submitter edits in: until approval (user decision, 9 Azar 1405). */
    public const EDITABLE_STATUSES = ['pending', 'rejected', self::RETRACTED];

    protected static function booted(): void
    {
        // Decided while waiting for the submitter's answer: no longer waiting (backlog item 91). The decision's
        // time is kept even where the path does not set it: a reviewer's letter after it reopens the thread.
        static::saving(function (self $s) {
            if ($s->isDirty('status') && $s->status !== 'pending') {
                $s->awaiting_reply_since = null;
                // taken back by its submitter: nobody decided it (backlog item 33)
                if ($s->status !== self::RETRACTED) {
                    $s->reviewed_at ??= now();
                }
            }
        });
        // the claim a suggestion was made from follows its decision (backlog item 147, step 14.255)
        static::saved(function (self $s) {
            if ($s->wasChanged('status')) {
                \App\Sources\FirstHand\ClaimReview::sync($s);
            }
        });
    }

    /**
     * Without the corrections of a name's form in another language (LocalForms, steps 14.657, 14.658): such a one
     * changed nothing a page of this language shows, and is listed on the pages of the languages it changed.
     */
    public function scopeOfThisLanguage($query)
    {
        return $query->where(fn ($q) => $q->whereRaw("JSON_VALUE(resolution, '$.forms[0]') IS NULL")
            ->orWhereRaw("JSON_SEARCH(resolution, 'one', ?, NULL, '$.forms') IS NOT NULL", [app()->getLocale()]));
    }

    /**
     * A name's value before and after the correction in the language of the page: the form of that language when the
     * correction changed both, else what the suggestion itself holds.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function formsOfThisLanguage(): array
    {
        return $this->otherLanguageForms() ?? [$this->current_value, $this->display_value];
    }

    /** The before and after of the page's language when it is not the suggestion's own and the correction changed it too. */
    private function otherLanguageForms(): ?array
    {
        $locale = app()->getLocale();
        $applied = $this->resolution['applied_forms'] ?? [];

        return array_key_exists($locale, $applied) && $locale !== ($this->locale ?: config('locales.default'))
            ? [$this->resolution['before_forms'][$locale] ?? null, $applied[$locale]] : null;
    }

    /**
     * The grounds of a suggestion as a page of this language shows them (step 14.660). A ground chosen in the form
     * is stored as its Persian label in front of the submitter's own words («label: detail», see
     * <x-suggest.desk> and SuggestionEditForm::basis); only that label is said in the page's language, the
     * submitter's words stay as written. «دلیل یا منبع دیگر» says nothing the words after it do not, so with words
     * after it only the words are shown (step 14.672).
     */
    public function groundsShown(): ?string
    {
        return self::groundsIn($this->rationale_citation);
    }

    public static function groundsIn(?string $citation): ?string
    {
        $citation = trim((string) $citation);
        if ($citation === '') {
            return null;
        }
        foreach (self::GROUNDS as $label) {
            if ($citation === $label) {
                return __($label);
            }
            if (str_starts_with($citation, $label . ': ')) {
                $words = trim(mb_substr($citation, mb_strlen($label) + 2));

                return $label === self::OTHER_GROUND ? $words : __($label) . ': ' . $words;
            }
        }

        return $citation;
    }

    /**
     * The suggestion as a page of this language reads it (step 14.659): a correction of both forms of a name holds
     * its values in the language it was written in, and on a page of the other one it says that one's. The values
     * are set on this instance for display and are never saved.
     */
    public function readInThisLanguage(): static
    {
        if ($forms = $this->otherLanguageForms()) {
            [$this->current_value, $this->applied_value] = $forms;
        }
        // a reading that gave way to a correction of another language's form alone still stands on this page
        $by = $this->standing === 'superseded' ? $this->supersededBy : null;
        if ($by && ($changed = $by->resolution['forms'] ?? null) && ! in_array(app()->getLocale(), $changed, true)) {
            $this->standing = 'adopted';
            $this->setRelation('supersededBy', null);
        }

        return $this;
    }

    /** Whether the correction changed a name's form in its own language alone, one that is not the default language. */
    public function changedItsLanguageAlone(): bool
    {
        return $this->locale && $this->locale !== config('locales.default') && ($this->resolution['forms'] ?? null) === [$this->locale];
    }

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'edited_at' => 'datetime',
            'payload' => 'array',
            'resolution' => 'array',
            'notify_submitter' => 'boolean',
            'awaiting_reply_since' => 'datetime',
            'reply_reminded_at' => 'datetime',
        ];
    }

    public function suggestable(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** The reviewers' questions to the submitter and their answers (backlog item 91) */
    public function thread(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(MessageThread::class);
    }

    /**
     * Pending and in the reviewers' queue: not waiting for the submitter's answer to a question, and not a vote of
     * «تصحیح جمعی», which waits beside its item in the panel's queue (step 14.417)
     */
    public function scopeInQueue($query)
    {
        return \App\Review\CollectiveReview::onDesk($query->where('status', 'pending')->whereNull('awaiting_reply_since'));
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by');
    }

    /** The adopted reading of the same field of the same record, if any. */
    public function scopeAdoptedFor($query, string $type, int $id, string $field)
    {
        return $query->where('suggestable_type', $type)->where('suggestable_id', $id)
            ->where('kind', 'field')->where('field_name', $field)->where('standing', 'adopted');
    }

    /**
     * Readings no one sent: a merge kept the other record's differing value as «قول دیگر» (step 14.74). origin =>
     * who the panel names in place of a submitter.
     */
    public const MACHINE_ORIGINS = [
        'copy_merge' => 'سامانه: یکی شدن دو معرفی نسخه',
        'merge' => 'سامانه: ادغام رکورد تکراری',
        // a claim of a library's printed catalogue sent to review (backlog item 147, step 14.255)
        'first_hand' => 'سامانه: فهرست چاپی کتابخانه',
    ];

    /** 'copy_merge' (fahares:link-copy-references) or 'merge' (MergeComparison) for a reading a merge made, else null. */
    public function machineOrigin(): ?string
    {
        $origin = is_array($this->resolution) ? ($this->resolution['origin'] ?? null) : null;

        return $this->user_id === null && isset(self::MACHINE_ORIGINS[$origin]) ? $origin : null;
    }

    public function getMachineLabelAttribute(): ?string
    {
        return ($origin = $this->machineOrigin()) ? self::MACHINE_ORIGINS[$origin] : null;
    }

    public function getStandingLabelAttribute(): ?string
    {
        return self::STANDINGS[$this->standing] ?? null;
    }

    /** The suggested value as listed: a suggestion to empty the field says so (step 14.60). */
    public function getSuggestedLabelAttribute(): string
    {
        return ! empty($this->payload['clear']) ? \App\Suggestions\SuggestionRegistry::CLEAR_LABEL : (string) $this->suggested_value;
    }

    /** The reading as a reader sees it: the reviewer's clean value, with yes/no for flags. */
    public function getDisplayValueAttribute(): string
    {
        $value = $this->applied_value ?? (($this->resolution['cleared'] ?? false) ? '' : $this->suggested_value);
        if (($this->fieldDefinition()['input'] ?? null) === 'boolean') {
            return in_array($value, ['1', 'true', 'بله'], true) ? 'بله' : 'خیر';
        }

        return (string) $value;
    }

    /**
     * A value of the suggestion as a page shows it: a shelfmark of a library that writes its shelfmarks as a pair of
     * numbers laid out as the copy's own is (backlog item 197). Every other value is returned as it is.
     */
    public function shownValue(?string $value): ?string
    {
        if ($value === null || $this->field_name !== 'shelfmark' || ! $this->suggestable instanceof \App\Models\Manuscript) {
            return $value;
        }

        return \App\Support\ShownShelfmark::text($value, $this->suggestable->library, $this->suggestable->city);
    }

    /** Where the suggestion is about: a record, or for site feedback the page it was sent from. */
    public function getPlaceLabelAttribute(): string
    {
        if ($this->kind === 'feedback') {
            return 'صفحه: ' . ($this->payload['title'] ?? $this->payload['url'] ?? 'نامشخص');
        }

        return SuggestionRegistry::typeLabel($this->suggestable_type) . ' #' . \App\Support\Fa::digits($this->suggestable_id);
    }

    /** The record's real title for the review desk's lists (step 14.72): a work's title, not only «اثر #id»; for feedback «صفحه: …». */
    public function getRecordTitleAttribute(): string
    {
        $record = $this->kind === 'feedback' ? null : $this->suggestable;

        return $record ? (string) SuggestionRegistry::describe($record)['label'] : $this->place_label;
    }

    public function getPlaceUrlAttribute(): ?string
    {
        if ($this->kind === 'feedback') {
            return isset($this->payload['url']) ? url($this->payload['url']) : null;
        }
        $record = $this->suggestable;

        return $record ? SuggestionRegistry::describe($record)['url'] : null;
    }

    /** The name a user chose last time beside a correction, or their account's name: the credit box starts from it. */
    public static function creditNameFor(User $user): string
    {
        return self::where('user_id', $user->id)->whereNotNull('credit_name')->where('credit_name', '!=', '')
            ->latest('id')->value('credit_name') ?: $user->name;
    }

    public function annotations(): HasMany
    {
        return $this->hasMany(ScholarlyAnnotation::class, 'suggestion_id');
    }

    /** The registry definition of the target field, or null for general reports and retired fields. */
    public function fieldDefinition(): ?array
    {
        return $this->kind === 'field' ? SuggestionRegistry::field($this->suggestable_type, $this->field_name) : null;
    }

    public function relationDefinition(): ?array
    {
        return $this->kind === 'relation' ? SuggestionRegistry::relation($this->suggestable_type, $this->field_name) : null;
    }

    /** The submitter's edits and retractions, newest first (backlog item 33) */
    public function revisions(): HasMany
    {
        return $this->hasMany(FieldSuggestionRevision::class)->latest('id');
    }

    /** Whether this user may still edit it: their own, not yet approved, and a text of their own (not a vote). */
    public function editableBy(?User $user): bool
    {
        return $user !== null && $this->user_id === $user->id
            && in_array($this->status, self::EDITABLE_STATUSES, true)
            && in_array($this->kind, self::EDITABLE_KINDS, true)
            && $this->review_queue === null
            // a reviewer's own direct action is filed as a suggestion too (backlog item 45)
            && empty($this->payload['direct'])
            // feedback is about a page; the rest need their record
            && ($this->kind === 'feedback' || $this->suggestable_id !== null);
    }

    /** ...and take it back: only while it waits for a decision. */
    public function retractableBy(?User $user): bool
    {
        return $this->editableBy($user) && $this->status === 'pending';
    }

    /** The other record a relational suggestion points at. */
    public function relationTarget(): ?Model
    {
        $relation = $this->relationDefinition();
        $id = $this->payload['target_id'] ?? null;

        return $relation && $id ? SuggestionRegistry::targetClass($relation['target'])::find($id) : null;
    }

    public function getFieldLabelAttribute(): string
    {
        if ($this->kind === 'general') {
            return 'پیشنهاد کلی';
        }
        if ($this->kind === 'relation') {
            return $this->relationDefinition()['action'] ?? 'پیشنهاد رابطه‌ای';
        }
        if ($this->kind === 'note') {
            return \App\Suggestions\NoteTypes::label($this->field_name);
        }
        if ($this->kind === 'feedback') {
            return SuggestionRegistry::FEEDBACK_CATEGORIES[$this->field_name] ?? 'بازخورد سایت';
        }

        return $this->fieldDefinition()['label'] ?? ($this->field_name ?: 'نامشخص');
    }
}
