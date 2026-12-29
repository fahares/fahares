<?php

namespace App\Models;

use App\Observers\AuditLogConflicts;
use App\Observers\AuditLogMergeNotices;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy([AuditLogConflicts::class, AuditLogMergeNotices::class])]
class AuditLog extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];

    /** Changes the audit log can undo; each has a rollback_* counterpart. */
    public const UNDOABLE = ['merge', 'verify', 'update', 'remove', 'split', 'volume_people', 'create'];

    /** Persian names of the actions, for the audit log page and the dashboard; unknown ones show their key */
    public const ACTION_LABELS = [
        'create' => 'ایجاد',
        'update' => 'ویرایش',
        'verify' => 'تأیید پیشنهاد',
        'bulk_verify' => 'تأیید گروهی',
        'review' => 'داوری',
        'approve' => 'تأیید',
        'reject' => 'رد',
        'decide' => 'تصمیم داوری',
        'reopen' => 'بازگشایی',
        'suggestion_edit' => 'ویرایش پیشنهاد به دست پیشنهاددهنده',
        'suggestion_retract' => 'پس گرفتن پیشنهاد',
        'merge' => 'ادغام',
        'split' => 'تفکیک',
        'volume_people' => 'فهرست‌نگاران جلد',
        'remove' => 'حذف',
        'delete' => 'حذف',
        'permissions' => 'تغییر دسترسی',
        'profile_correction' => 'اصلاح شناسنامه',
        'corpus_update' => 'به‌روزرسانی از پیکره',
        'site_identity' => 'هویت سایت',
        'home_texts' => 'متن‌های صفحۀ خانه',
        'home_item_delete' => 'حذف از صفحۀ خانه',
        'home_cataloger_add' => 'افزودن فهرست‌نگار به خانه',
        'home_cataloger_remove' => 'برداشتن فهرست‌نگار از خانه',
        'post_delete' => 'حذف نوشته',
        'ask' => 'پرسش از پیشنهاددهنده',
        'message' => 'پیام به کاربر',
        'message_template' => 'ویرایش قالب پیام',
    ];

    /** Persian names of the record types */
    public const TYPE_LABELS = [
        Manuscript::class => 'نسخه',
        Work::class => 'اثر',
        Person::class => 'شخص',
        Library::class => 'کتابخانه',
        Cataloger::class => 'فهرست‌نگار',
        Subject::class => 'موضوع',
        SourceEntry::class => 'مدخل مأخذ',
        \App\Models\Source::class => 'منبع',
        \App\Models\CatalogVolume::class => 'جلد فهرست',
        \App\Models\CatalogVolumePart::class => 'بخش جلد',
        \App\Models\SourceCitationForm::class => 'الگوی ارجاع',
        SourceEntry::LEGACY_REFERENCE => 'نشانی فهرست',
        FieldSuggestion::class => 'پیشنهاد',
        Page::class => 'صفحه',
        Post::class => 'نوشته',
        HomeItem::class => 'صفحۀ خانه',
        SiteSetting::class => 'تنظیمات سایت',
        User::class => 'کاربر',
        MessageTemplate::class => 'قالب پیام',
        Role::class => 'نقش',
        // The review queues whose decisions are logged (step 14.611)
        Claim::class => 'ادعای منبع',
        TextCorrection::class => 'اصلاح متن منبع',
        Note::class => 'یادداشت عمومی',
        TextLink::class => 'پیوند خواننده',
        PersonReview::class => 'بررسی شخص',
        WorkEntryLink::class => 'پیوند اثر و مدخل',
        PersonPeriod::class => 'دورۀ زندگی',
        // Operations of the system page, logged without a model
        'System' => 'سامانه',
        'Meilisearch' => 'نمایۀ جست‌وجو',
    ];

    /**
     * The reviewers' decisions, for «فعالیت کاربران» and the audit log's filter (step 14.611): per kind, its actions,
     * and the statuses of a catalogue match's `review`, which holds its decision in its values.
     */
    public const DECISIONS = [
        'approved' => [['verify', 'bulk_verify', 'approve'], [SourceEntry::STATUS_VERIFIED]],
        'rejected' => [['reject'], [SourceEntry::STATUS_REJECTED]],
        'decided' => [['decide'], null],
        'reopened' => [['reopen', 'rollback_review', 'rollback_verify', 'rollback_bulk_verify'], []],
    ];

    /** The Persian names of the kinds of decision */
    public const DECISION_LABELS = ['approved' => 'تأیید', 'rejected' => 'رد', 'decided' => 'تصمیم دیگر', 'reopened' => 'بازگشایی'];

    /** The work of the command line and of the corpus refreshes, which no user did */
    public const SYSTEM_ACTIONS = ['corpus_update'];

    /** One kind of decision (a key of DECISIONS), or every decision for 'all'. */
    public function scopeDecision($query, string $kind)
    {
        $kinds = $kind === 'all' ? array_keys(self::DECISIONS) : [$kind];

        return $query->where(function ($q) use ($kinds) {
            foreach ($kinds as $k) {
                [$actions, $reviewStatuses] = self::DECISIONS[$k] ?? [[], []];
                $q->orWhereIn('action', $actions ?: ['']);
                if ($reviewStatuses === null) {
                    // a `review` whose status is neither a match's verification nor its rejection (a copy's «kept»)
                    $q->orWhere(fn ($r) => $r->where('action', 'review')
                        ->whereNotIn('new_values->status', [SourceEntry::STATUS_VERIFIED, SourceEntry::STATUS_REJECTED]));
                } elseif ($reviewStatuses) {
                    $q->orWhere(fn ($r) => $r->where('action', 'review')->whereIn('new_values->status', $reviewStatuses));
                }
            }
        });
    }

    /** The kind of decision this log is (a key of DECISIONS), or null for a change that is no decision. */
    public function decisionKind(): ?string
    {
        if ($this->action === 'review') {
            return match ($this->new_values['status'] ?? null) {
                SourceEntry::STATUS_VERIFIED => 'approved',
                SourceEntry::STATUS_REJECTED => 'rejected',
                default => 'decided',
            };
        }
        foreach (self::DECISIONS as $kind => [$actions]) {
            if (in_array($this->action, $actions, true)) {
                return $kind;
            }
        }

        return null;
    }

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function actionLabel(): string
    {
        if (str_starts_with($this->action, 'rollback_')) {
            return 'بازگردانی ' . (self::ACTION_LABELS[substr($this->action, 9)] ?? substr($this->action, 9));
        }

        return self::ACTION_LABELS[$this->action] ?? $this->action;
    }

    /** Where the record of the log is read: a suggestion in the panel, a work, copy, person or library on the site. */
    public function recordUrl(): ?string
    {
        $permalink = [Work::class => 'works.permalink', Manuscript::class => 'manuscripts.permalink',
            Person::class => 'people.permalink', Library::class => 'libraries.permalink'][$this->auditable_type] ?? null;

        return match (true) {
            $this->auditable_type === FieldSuggestion::class => route('admin.suggestions.show', $this->auditable_id),
            $permalink !== null => route($permalink, $this->auditable_id),
            default => null,
        };
    }

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->auditable_type] ?? class_basename($this->auditable_type);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether a later rollback undid this change. Rollbacks name the log they undid; older field
     * rollbacks only swapped the values, so those are matched by their content.
     */
    public function isRolledBack(): bool
    {
        $rollbacks = self::where('auditable_type', $this->auditable_type)
            ->where('id', '>', $this->id)
            ->where('action', 'like', 'rollback%')
            ->get();

        return $rollbacks->contains(fn (self $r) => ($r->old_values['rolled_back_log_id'] ?? null) === $this->id
            || (in_array($r->action, ['rollback_verify', 'rollback_update'], true) && $r->auditable_id === $this->auditable_id
                && array_diff_key($r->old_values ?? [], ['rolled_back_log_id' => 0]) == $this->new_values));
    }

    /** A later field change to the same record that a rollback of this one would overwrite. */
    public function laterOverlappingChange(): ?self
    {
        if (! in_array($this->action, ['verify', 'update'], true) || empty($this->old_values)) {
            return null;
        }

        return self::where('auditable_type', $this->auditable_type)
            ->where('auditable_id', $this->auditable_id)
            ->where('id', '>', $this->id)
            ->whereIn('action', ['verify', 'update'])
            ->orderBy('id')
            ->get()
            ->first(fn (self $l) => array_intersect($l->changedKeys(), $this->changedKeys()) && ! $l->isRolledBack());
    }

    /**
     * What the change wrote: its columns, with `metadata` named by the lists in it that changed («metadata.incipits»).
     * A copy's incipits, explicits and seals share that one column, and a later change of one list is no change of
     * another (step 14.423): the incipit's approval could not be taken back after the explicit's.
     *
     * @return string[]
     */
    public function changedKeys(): array
    {
        // a copy's rows of incipits or explicits (step 14.544) go with their column, which the log holds beside them
        $keys = array_keys(array_diff_key($this->old_values ?? [], ['metadata' => 0, 'excerpts' => 0]));
        foreach (self::changedMetadata($this->old_values['metadata'] ?? null, $this->new_values['metadata'] ?? null) as $key) {
            $keys[] = 'metadata.' . $key;
        }

        return $keys;
    }

    /** The keys of the metadata that differ between the two states a log holds (an array, or its JSON). */
    public static function changedMetadata(mixed $old, mixed $new): array
    {
        if ($old === null && $new === null) {
            return [];
        }
        [$old, $new] = array_map(fn ($v) => is_string($v) ? (json_decode($v, true) ?: []) : (array) ($v ?? []), [$old, $new]);

        return array_values(array_filter(array_unique(array_merge(array_keys($old), array_keys($new))),
            fn ($key) => ($old[$key] ?? null) != ($new[$key] ?? null)));
    }

    /** The change an approved suggestion made, if it is still in force. */
    public static function activeForSuggestion(int $suggestionId): ?self
    {
        return self::whereIn('action', self::UNDOABLE)
            ->where('new_values->suggestion_id', $suggestionId)
            ->latest('id')
            ->get()
            ->first(fn (self $l) => ! $l->isRolledBack());
    }
}
