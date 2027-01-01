<?php

namespace App\Models;

use App\Support\Num;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

/**
 * Where a work, manuscript or person stands in a source, and the text printed there (step 13.1). The text keeps
 * the place it was taken from: when the entry's address is corrected, a text taken elsewhere is stale until it is
 * taken again at the new place or kept by a reviewer.
 */
class SourceEntry extends Model
{
    public const ROLE_ENTRY = 'entry';

    public const ROLE_ADDENDUM = 'addendum';

    public const ROLE_ERRATUM = 'erratum';

    public const ROLE_CITATION = 'citation';

    /** The record is only named inside another work's entry of the source (al-Dhari'a: the poet's divan). */
    public const ROLE_MENTION = 'mention';

    /** @i18n */
    public const ROLE_LABELS = [
        self::ROLE_ENTRY => 'مدخل',
        self::ROLE_ADDENDUM => 'استدراک',
        self::ROLE_ERRATUM => 'اصلاحیه',
        self::ROLE_CITATION => 'یادکرد',
        self::ROLE_MENTION => 'یاد شده در مدخل دیگر',
    ];

    /** Fankha's own entry of the record. */
    public const ORIGIN_FANKHA = 'fankha';

    /** A library catalogue page Fankha cites, «[ف: 30-576]». */
    public const ORIGIN_FANKHA_CITATION = 'fankha_citation';

    /** A library catalogue page another union catalogue cites for its copy (معجم المخطوطات العراقیة, step 14.936). */
    public const ORIGIN_UNION_CITATION = 'union_citation';

    /** The places known only from a union catalogue's citation of them. */
    public const CITED_ORIGINS = [self::ORIGIN_FANKHA_CITATION, self::ORIGIN_UNION_CITATION];

    /** A work's bibliography as Fankha gives it, «الذریعه 101/25». */
    public const ORIGIN_BIBLIOGRAPHY = 'bibliography';

    /** Found by matching the shelfmark in another printing (catalogs:match-edition). */
    public const ORIGIN_MATCH = 'match';

    public const ORIGIN_MANUAL = 'manual';

    /**
     * A printed catalogue's own entry of a copy made from that entry (catalogs:import-copies, step 14.450): the copy
     * comes from the page, so its place there is not in doubt and the entry is verified as made.
     */
    public const ORIGIN_CATALOGUE = 'catalogue';

    /** The entries that put a copy at a library catalogue without Fankha (step 14.967): firstHandCatalogued. */
    public const FIRST_HAND_ORIGINS = [self::ORIGIN_UNION_CITATION, self::ORIGIN_MATCH, self::ORIGIN_CATALOGUE, self::ORIGIN_MANUAL];

    public const TEXT_NONE = 'none';

    public const TEXT_AUTO = 'auto';

    public const TEXT_EDITED = 'edited';

    public const TEXT_STALE = 'stale';

    public const STATUS_UNVERIFIED = 'unverified';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    protected $guarded = ['id'];

    protected $attributes = ['role' => self::ROLE_ENTRY, 'text_status' => self::TEXT_NONE, 'status' => self::STATUS_UNVERIFIED];

    protected function casts(): array
    {
        return [
            'volume_number' => 'integer',
            'page_start' => 'integer',
            'page_end' => 'integer',
            'entry_number' => 'integer',
            'shelfmark_page' => 'integer',
            'is_primary' => 'boolean',
            'locations' => 'array',
            'text_volume_number' => 'integer',
            'text_page' => 'integer',
            'confidence' => 'integer',
            'reviewed_at' => 'datetime',
            'sort_order' => 'integer',
            'confirmed_fields' => 'array',
            'fields_read_at' => 'datetime',
        ];
    }

    /** What this entry's text says against the record, field by field (backlog item 147, step 14.249). */
    public function claims(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Claim::class);
    }

    public function citable(): MorphTo
    {
        return $this->morphTo();
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    public function sourceVolume(): BelongsTo
    {
        return $this->belongsTo(SourceVolume::class);
    }

    /** The printed entry this place is, when the source's entries are on the site (al-Dhari'a). */
    public function sourceItem(): BelongsTo
    {
        return $this->belongsTo(SourceItem::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function hasText(): bool
    {
        return filled($this->entry_text) || filled($this->copy_text);
    }

    /** «استدراک», «اصلاحیه»: the label a copied citation had, or its role's. */
    public function roleLabel(): string
    {
        return $this->notes && $this->legacy_type === 'source_citation' ? $this->notes : (isset(self::ROLE_LABELS[$this->role]) ? __(self::ROLE_LABELS[$this->role]) : $this->role);
    }

    private static ?bool $holdsCatalogue = null;

    /**
     * Whether the entries have the part and cataloger columns (step 14.401): a deploy brings the code up about a minute
     * before it migrates, and saves must not fail meanwhile. Readers move to these columns only in a later release.
     */
    public static function holdsCatalogue(): bool
    {
        return (self::$holdsCatalogue ??= \Illuminate\Support\Facades\Schema::hasColumn('source_entries', 'cataloger_id'))
            && CatalogVolumePart::ready();
    }

    /** The part of a catalogue volume a copy's citation entry is in (step 14.401, backlog item 170). */
    public function catalogVolumePart(): BelongsTo
    {
        return $this->belongsTo(CatalogVolumePart::class);
    }

    /** Who described the copy in the catalogue its citation entry names (step 14.401). */
    public function cataloger(): BelongsTo
    {
        return $this->belongsTo(Cataloger::class);
    }

    /** The citation entries of the copies: the one entry (legacy_index 0) Fankha gives each copy of its catalogue place. */
    public function scopeCitations(Builder $query): Builder
    {
        return $query->where('legacy_type', 'fankha_citation')->where('legacy_index', 0);
    }

    /**
     * The entries that say who catalogued a copy Fankha does not cite (step 14.967, App\Sources\FirstHandCatalogers):
     * its own place in a library catalogue, with the cataloger written on it. A machine match counts once it is verified.
     */
    public function scopeFirstHandCatalogued(Builder $query): Builder
    {
        return $query->firstHand()->whereNotNull('cataloger_id');
    }

    /** The same entries whether their cataloger is known or not: a part whose people the print does not name still has its copies. */
    public function scopeFirstHand(Builder $query): Builder
    {
        // by origin: a second citation Fankha gives (origin fankha_citation, no legacy_type) may hold a cataloger too
        return $query->whereIn('origin', self::FIRST_HAND_ORIGINS)->whereNull('legacy_type')->where('citable_type', Manuscript::class)
            ->where(fn ($q) => $q->where('status', self::STATUS_VERIFIED)
                ->orWhere(fn ($q) => $q->where('origin', '!=', self::ORIGIN_MATCH)->where('status', '!=', self::STATUS_REJECTED)));
    }

    /** The catalogue volume the entry is in, when it names one (source_volumes and catalog_volumes share ids). */
    public function catalogVolume(): BelongsTo
    {
        return $this->belongsTo(CatalogVolume::class, 'source_volume_id');
    }

    /**
     * Whether the record is already tied to this printed entry in this role by another row (step 14.438): two places of
     * one citation on the pages of one entry («الذریعة 290/11 و 292»), or two citations of it, are one tie. A row
     * someone has reviewed, or one made before $own, is the tie; $own is then the second and is not kept.
     */
    public static function tiedElsewhere(string $citableType, int $citableId, int $itemId, string $role, ?self $own = null): bool
    {
        return self::where('citable_type', $citableType)->where('citable_id', $citableId)
            ->where('source_item_id', $itemId)->where('role', $role)
            ->when($own, fn ($q) => $q->whereKeyNot($own->id)->where(fn ($q) => $q->where('id', '<', $own->id)
                ->orWhere('status', '!=', self::STATUS_UNVERIFIED)))
            ->exists();
    }

    /** Machine matches nobody has reviewed yet: the review queue, and the ⓘ badge on the record page. */
    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->where('origin', self::ORIGIN_MATCH)->where('status', self::STATUS_UNVERIFIED);
    }

    /** Verifies or rejects a match, in the admin queue or from its ⓘ badge (backlog item 59); the audit log keeps the review it replaced. */
    public function review(User $user, string $status, ?string $ip = null): AuditLog
    {
        return DB::transaction(function () use ($user, $status, $ip) {
            $old = $this->only(['status', 'reviewed_by', 'reviewed_at']);
            $this->update(['status' => $status, 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
            // the researchers' opinions on the match in «تصحیح جمعی» (backlog item 80)
            if ($decision = \App\Review\CatalogMatchQueue::decision($this)) {
                \App\Review\CollectiveReview::settle('catalog', $this->id, $decision, $user);
            }

            return $this->logReview(self::ACTION_REVIEW, $user, $old, $ip);
        });
    }

    /**
     * The «بازگردانی» of a review from the badge: back to the queue, only while the review is still the one this user
     * made. Returns null when someone has reviewed the entry again since.
     */
    public function reopen(User $user, string $expected, ?string $ip = null): ?AuditLog
    {
        return DB::transaction(function () use ($user, $expected, $ip) {
            $this->refresh();
            if ($this->origin !== self::ORIGIN_MATCH || $this->status !== $expected || (int) $this->reviewed_by !== $user->id) {
                return null;
            }
            $review = AuditLog::where('auditable_type', static::class)->where('auditable_id', $this->id)
                ->where('action', self::ACTION_REVIEW)->latest('id')->first();
            $old = $this->only(['status', 'reviewed_by', 'reviewed_at']) + ['rolled_back_log_id' => $review?->id];
            $this->update(['status' => self::STATUS_UNVERIFIED, 'reviewed_by' => null, 'reviewed_at' => null]);

            return $this->logReview(self::ACTION_REOPEN, $user, $old, $ip);
        });
    }

    /** Audit log actions of a bulk verification in a review queue and of its revert. */
    public const ACTION_BULK_VERIFY = 'bulk_verify';

    public const ACTION_BULK_REVERT = 'rollback_bulk_verify';

    /** Audit log actions of one match's review and of its «بازگردانی» (backlog item 59); not in AuditLog::UNDOABLE, the undo has its own route. */
    public const ACTION_REVIEW = 'review';

    public const ACTION_REOPEN = 'rollback_review';

    /**
     * The only match method the catalogue queue may verify in bulk: the title confirms the number. A close title on a
     * single page (shelfmark_single_page, 35 to 60), the number alone (shelfmark_only, 25) or several places
     * (ambiguous, 10) says nothing more than the number, so those are reviewed one by one.
     */
    public const BULK_METHOD = 'shelfmark_title';

    /**
     * The auditable_type of the audit logs written on manuscript_catalog_references rows before step 13.3. The table
     * and its model went in step 14.382 (backlog item 69); a bulk verification of then is still reverted
     * through the entries copied from its rows (legacy_type catalog_reference).
     */
    public const LEGACY_REFERENCE = 'App\\Models\\ManuscriptCatalogReference';

    /** The audit action of a tie moved to another printed entry by a reviewer (step 13.72). */
    public const ACTION_MOVE_ITEM = 'move_item';

    /** The columns a move to another printed entry changes, kept in its audit log. */
    public const ITEM_COLUMNS = ['source_item_id', 'page_start', 'page_end', 'entry_number', 'role', 'entry_text', 'text_status',
        'text_volume_number', 'text_page', 'status', 'reviewed_by', 'reviewed_at'];

    /**
     * Ties the record to another printed entry of the same volume, as an entry or a mention, and verifies the tie: the
     * reviewer chose it, so a later sources:link-items leaves it alone. A text written by hand stays.
     */
    public function moveToItem(SourceItem $item, string $role, User $user, ?string $ip = null): AuditLog
    {
        throw_unless($this->source_item_id && $item->source_volume_id === $this->source_volume_id, \InvalidArgumentException::class, 'The entry is not in the tie\'s volume.');
        throw_unless(in_array($role, [self::ROLE_ENTRY, self::ROLE_MENTION], true), \InvalidArgumentException::class, "Unknown role {$role}.");

        return DB::transaction(function () use ($item, $role, $user, $ip) {
            $at = fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v;
            $old = array_map($at, $this->only(self::ITEM_COLUMNS));
            $entry = $role === self::ROLE_ENTRY;
            $values = [
                'source_item_id' => $item->id, 'page_start' => $item->page_start,
                'page_end' => $item->page_end > $item->page_start ? $item->page_end : null, 'entry_number' => $item->entry_number, 'role' => $role,
                'status' => self::STATUS_VERIFIED, 'reviewed_by' => $user->id, 'reviewed_at' => now(),
            ];
            if ($this->text_status !== self::TEXT_EDITED) {
                $values += [
                    'entry_text' => $entry ? $item->text : null, 'text_status' => $entry ? self::TEXT_AUTO : self::TEXT_NONE,
                    'text_volume_number' => $entry ? $item->volume_number : null, 'text_page' => $entry ? $item->page_start : null,
                ];
            }
            $this->update($values);

            return AuditLog::create([
                'user_id' => $user->id,
                'auditable_type' => static::class,
                'auditable_id' => $this->id,
                'action' => self::ACTION_MOVE_ITEM,
                'old_values' => $old,
                'new_values' => array_map($at, $this->only(self::ITEM_COLUMNS)),
                'ip_address' => $ip,
                'created_at' => now(),
            ]);
        });
    }

    private function logReview(string $action, User $user, array $old, ?string $ip): AuditLog
    {
        $at = fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v;

        return AuditLog::create([
            'user_id' => $user->id,
            'auditable_type' => static::class,
            'auditable_id' => $this->id,
            'action' => $action,
            'old_values' => array_map($at, $old),
            'new_values' => array_map($at, $this->only(['status', 'reviewed_by', 'reviewed_at'])),
            'ip_address' => $ip,
            'created_at' => now(),
        ]);
    }

    /** The `review` prop of its ⓘ badge (backlog item 59); the key also marks the elements a rejection hides (data-machine-item). */
    public function badgeReview(): array
    {
        return [
            'key' => $this->reviewKey(),
            'verify' => route('admin.catalog-references.verify', $this),
            'reject' => route('admin.catalog-references.reject', $this),
        ];
    }

    public function reviewKey(): string
    {
        return 'source-entry-' . $this->id;
    }

    /**
     * Verifies every machine match of the query that awaits review, in one transaction and chunks of 1,000, with one
     * reviewed_at for the batch. The audit log row keeps the ids, the filters and that time: revertBulkVerify() undoes it.
     */
    public static function bulkVerify(Builder $query, User $user, array $filters, ?string $ip = null): AuditLog
    {
        return DB::transaction(function () use ($query, $user, $filters, $ip) {
            $ids = (clone $query)->awaitingReview()->lockForUpdate()->orderBy('id')->pluck('id')->all();
            $now = now()->startOfSecond();
            $values = ['status' => self::STATUS_VERIFIED, 'reviewed_by' => $user->id, 'reviewed_at' => $now, 'updated_at' => $now];
            foreach (array_chunk($ids, 1000) as $chunk) {
                static::whereIn('id', $chunk)->update($values);
            }
            $answered = \App\Models\FieldSuggestion::where('review_queue', 'catalog')->whereIn('review_item_id', $ids)->where('status', 'pending')
                ->distinct()->pluck('review_item_id');
            foreach ($answered as $id) {
                \App\Review\CollectiveReview::settle('catalog', (int) $id, 'yes', $user);
            }

            return AuditLog::create([
                'user_id' => $user->id,
                'auditable_type' => static::class,
                'auditable_id' => 0,
                'action' => self::ACTION_BULK_VERIFY,
                'old_values' => ['status' => self::STATUS_UNVERIFIED, 'ids' => $ids],
                'new_values' => ['status' => self::STATUS_VERIFIED, 'count' => count($ids), 'filters' => $filters, 'reviewed_at' => $now->toDateTimeString()],
                'ip_address' => $ip,
                'created_at' => $now,
            ]);
        });
    }

    /** A bulk verification, of entries or, before step 13.3, of manuscript_catalog_references rows. */
    public static function isBulkVerify(AuditLog $log): bool
    {
        return $log->action === self::ACTION_BULK_VERIFY && in_array($log->auditable_type, [static::class, self::LEGACY_REFERENCE], true);
    }

    /**
     * The latest bulk verification that has not been reverted, if any: of the queue its filters name («queue»), or,
     * with none, of the catalogue references' queue, whose batches name none.
     */
    public static function lastBulkVerify(?string $queue = null): ?AuditLog
    {
        return AuditLog::whereIn('auditable_type', [static::class, self::LEGACY_REFERENCE])->where('action', self::ACTION_BULK_VERIFY)
            ->whereNotIn('id', AuditLog::where('auditable_type', AuditLog::class)->where('action', self::ACTION_BULK_REVERT)->select('auditable_id'))
            ->when($queue, fn ($q) => $q->where('new_values', 'like', '%"queue":"' . $queue . '"%'),
                fn ($q) => $q->where('new_values', 'not like', '%"queue":%'))
            ->latest('id')->first();
    }

    /** The queue a bulk verification was made in («queue» of its filters), or null for the catalogue references'. */
    public static function bulkQueue(AuditLog $batch): ?string
    {
        return $batch->new_values['filters']['queue'] ?? null;
    }

    /**
     * Returns a bulk verification's entries to the queue: those still verified by the same reviewer at the batch's
     * time. An entry reviewed again since (rejected, or verified by hand) keeps its review. Returns [reverted, kept].
     */
    public static function revertBulkVerify(AuditLog $batch, ?User $user = null, ?string $ip = null): array
    {
        throw_unless(self::isBulkVerify($batch), new \InvalidArgumentException("Audit log #{$batch->id} is not a bulk verification."));

        return DB::transaction(function () use ($batch, $user, $ip) {
            throw_if(AuditLog::where('auditable_type', AuditLog::class)->where('action', self::ACTION_BULK_REVERT)->where('auditable_id', $batch->id)->lockForUpdate()->exists(),
                new \RuntimeException("تأیید گروهی #{$batch->id} پیش‌تر برگردانده شده است."));
            $ids = $batch->old_values['ids'] ?? [];
            // a batch of before step 13.3 names the references; their entries are the ones to revert
            if ($batch->auditable_type === self::LEGACY_REFERENCE) {
                $ids = collect(array_chunk($ids, 1000))->flatMap(fn ($chunk) => static::where('legacy_type', 'catalog_reference')->whereIn('legacy_id', $chunk)->pluck('id'))->all();
            }
            $reverted = [];
            foreach (array_chunk($ids, 1000) as $chunk) {
                $match = static::whereIn('id', $chunk)->where('origin', self::ORIGIN_MATCH)->where('status', self::STATUS_VERIFIED)
                    ->where('reviewed_by', $batch->user_id)->where('reviewed_at', $batch->new_values['reviewed_at']);
                $found = (clone $match)->pluck('id')->all();
                $match->update(['status' => self::STATUS_UNVERIFIED, 'reviewed_by' => null, 'reviewed_at' => null, 'updated_at' => now()]);
                $reverted = array_merge($reverted, $found);
            }
            $count = count($batch->old_values['ids'] ?? []);
            AuditLog::create([
                'user_id' => $user?->id,
                'auditable_type' => AuditLog::class,
                'auditable_id' => $batch->id,
                'action' => self::ACTION_BULK_REVERT,
                'new_values' => ['reverted' => count($reverted), 'kept' => $count - count($reverted)],
                'ip_address' => $ip,
            ]);

            return [count($reverted), $count - count($reverted)];
        });
    }

    /** Whether the record is only named inside another entry of the source. */
    public function isMention(): bool
    {
        return $this->role === self::ROLE_MENTION;
    }

    /** What the machine did, under the ⓘ badge: matched a copy by its shelfmark, or a work by its title and author. */
    public function machineNote(): string
    {
        if ($this->citable_type === Person::class) {
            return $this->match_method === 'via_works'
                ? __('این پیوند را هوشواره از روی آثار این شخص و نام او در سرعنوان زندگی‌نامه یافته است، و هنوز به دست انسان بازبینی نشده است.')
                : __('هوشواره این زندگی‌نامه را از روی نام و تاریخ‌های این شخص یافته و یک مدل زبانی آن را با متن مدخل سنجیده است. این پیوند هنوز به دست انسان بازبینی نشده است.');
        }
        if ($this->source_item_id && $this->match_method === 'llm') {
            return __('یک مدل زبانی این پیوند را با خواندن متن مدخل‌های صفحه‌ای که مآخذ اثر نشانی داده‌اند پیشنهاد کرده، و عبارتی که از متن مدخل شاهد آورده وارسی شده است. این پیوند هنوز به دست انسان بازبینی نشده است.');
        }
        if ($this->source_item_id) {
            return $this->isMention()
                ? __('هوشواره این اثر را در متن این مدخل یافته است، با سنجیدن عنوان و مؤلف آن. این پیوند هنوز به دست انسان بازبینی نشده است.')
                : __('هوشواره این مدخل را با سنجیدن عنوان و مؤلف اثر با مدخل‌های صفحه‌ای که مآخذ اثر نشانی داده‌اند برگزیده است. این پیوند هنوز به دست انسان بازبینی نشده است.');
        }

        if ($this->match_method === 'llm_copy') {
            return __('یک مدل زبانی این مدخل فهرست را با سنجیدن اثر، مؤلف و تاریخ کتابت نسخه برگزیده است، چون شمارۀ نسخه در این فهرست با شمارۀ کنونی یکی نیست. این پیوند هنوز به دست انسان بازبینی نشده است.');
        }

        return __('این نشانی را هوشواره با تطبیق شمارۀ نسخه استخراج کرده و هنوز به دست انسان بازبینی نشده است.');
    }

    /** «ش ۱۴۴۲»: the printed entry's number, or its heading when it has none. */
    public function itemLabel(): ?string
    {
        $item = $this->sourceItem;
        if (! $item) {
            return null;
        }

        return $item->entry_number ? Num::digits(__('ش :n', ['n' => $item->entry_number])) : '«' . $item->title . '»';
    }

    /** An entry of a union catalogue compiled from the printed catalogues (Fankha): a second-hand source (backlog item 147). */
    public function isSecondHand(): bool
    {
        return $this->source?->kind === Source::KIND_UNION_CATALOGUE;
    }

    /** The least confidence at which a life tied to a person by a model's reading alone is shown to readers before review (step 14.232). */
    public const LIFE_SHOWN_FROM = 90;

    /** A person's life the model tied with too little confidence: only reviewers see it until one of them settles it. */
    public function isUnsureLife(): bool
    {
        return $this->citable_type === Person::class && $this->match_method === 'name_llm'
            && $this->isAwaitingReview() && (int) $this->confidence < self::LIFE_SHOWN_FROM;
    }

    /** A machine match nobody has reviewed yet: the ⓘ badge on the record page. */
    public function isAwaitingReview(): bool
    {
        return $this->origin === self::ORIGIN_MATCH && $this->status === self::STATUS_UNVERIFIED;
    }

    /** The source as a page names it: «فنخا», «الذریعة», «فهرست نسخه‌های خطی کتابخانه مسجد اعظم قم». */
    public function sourceName(): string
    {
        return $this->source?->short_name ?: ($this->source?->title ?? '');
    }

    /** The same name as the page shows it (step 14.747): in the page's language, by Source::shown_name. */
    public function shownSourceName(): string
    {
        return $this->source?->shown_name ?? '';
    }

    public function volumeNumber(): ?int
    {
        return $this->volume_number ?? $this->sourceVolume?->volume_number;
    }

    /** The heading of several places in one volume of a source: «فهرست …، ج ۱، ص ۵۶۶ و ۷۴۳». */
    public static function groupLabel(iterable $entries): string
    {
        $entries = collect($entries);
        $first = $entries->first();
        $column = $first->source?->unit === 'ستون';
        $pages = $entries->pluck('page_start')->filter()->unique()->values();

        return Num::digits(implode(__('،') . ' ', array_filter([
            $first->sourceLabel(),
            $first->volumeNumber() ? __('ج :n', ['n' => $first->volumeNumber()]) : null,
            $pages->isNotEmpty() ? __($column ? 'ستون :pages' : 'ص :pages', ['pages' => $pages->implode(' ' . __('و') . ' ')]) : null,
        ])));
    }

    /** «ج 2، ص 414» (or «ستون» in the books numbered by column), with «–415» when the entry runs on. */
    public function placeLabel(bool $range = false): string
    {
        $column = $this->source?->unit === 'ستون';
        $span = $range && $this->page_end > $this->page_start;

        return Num::digits(implode(__('،') . ' ', array_filter([
            $this->volumeNumber() ? __('ج :n', ['n' => $this->volumeNumber()]) : null,
            $this->page_start ? ($span
                ? __($column ? 'ستون :a–:b' : 'ص :a–:b', ['a' => $this->page_start, 'b' => $this->page_end])
                : __($column ? 'ستون :n' : 'ص :n', ['n' => $this->page_start])) : null,
        ])));
    }

    /** «فنخا (استدراک)»: the source, and the entry's role when it is not an entry. */
    public function sourceLabel(): string
    {
        $name = in_array($this->origin, self::CITED_ORIGINS, true) ? ($this->sourceVolume?->shown_title ?: $this->shownSourceName()) : $this->shownSourceName();

        return $this->role === self::ROLE_ENTRY ? $name : __(':name (:role)', ['name' => $name, 'role' => $this->roleLabel()]);
    }

    /**
     * The entry on the record's side card: «فهرست نسخه‌های خطی کتابخانه مسجد اعظم قم، چاپ ۱۳۸۸، ج ۲، ص ۹»,
     * «فنخا، ج ۱، ص ۱۸۵، ردیف ۲» (the row of a copy in the entry its record was made from).
     */
    public function cardLabel(?Model $record = null): string
    {
        // the number the source gives the entry there: a copy's row under its work in Fankha, an entry's own number in
        // another source when no printed entry of the site's says it (step 14.405)
        $row = match (true) {
            ! $this->entry_number => null,
            $this->is_primary && $record instanceof Manuscript => __('ردیف :n', ['n' => $this->entry_number]),
            ! $this->is_primary && ! $this->source_item_id => __('ش :n', ['n' => $this->entry_number]),
            default => null,
        };

        return Num::digits(implode(__('،') . ' ', array_filter([
            $this->sourceLabel(),
            ! in_array($this->origin, self::CITED_ORIGINS, true) && $this->editionLabel() ? __('چاپ :edition', ['edition' => $this->shownEditionLabel()]) : null,
            $this->placeLabel($record instanceof Work),
            $this->itemLabel(),
            $row,
        ])));
    }

    /** The suggestion field of the entry's address: Fankha's own is the record's fankha_page, any other its own. */
    public function suggestionField(): ?string
    {
        if ($this->is_primary) {
            return 'fankha_page';
        }
        $name = \App\Suggestions\SuggestionRegistry::SOURCE_ENTRY_PREFIX . $this->id;

        return \App\Suggestions\SuggestionRegistry::sourceEntryField($name, $this) ? $name : null;
    }

    /**
     * The heading of the entry's text under «متن مأخذ»: «فهرست کتابخانه مسجد اعظم، چاپ ۱۳۸۸», «فهرستگان نسخه‌های خطی ایران
     * (فنخا)», «…، استدراک».
     */
    public function textTitle(): string
    {
        $title = (string) $this->source?->shown_title;
        $short = $this->source && filled($this->source->short_name) ? $this->source->shown_name : '';
        $title = match (true) {
            $this->source?->kind === Source::KIND_LIBRARY_CATALOGUE => $this->printedTextTitle(),
            $title !== '' => $title . ($short !== '' && ! str_contains($title, $short) ? " ({$short})" : ''),
            default => $this->shownSourceName(),
        };

        return $this->role === self::ROLE_ENTRY ? $title : __(':title، :role', ['title' => $title, 'role' => $this->roleLabel()]);
    }

    /**
     * The page the viewer opens: where the copy's number stands, when that is after the heading of its work (backlog
     * item 140: in Golpaygani's and the Majlis catalogue a copy may stand up to 18 pages on), else the entry's page.
     */
    public function viewerPage(): ?int
    {
        $page = $this->page_start;

        return $page && $this->shelfmark_page > $page && $this->shelfmark_page - $page <= 40 ? $this->shelfmark_page : $page;
    }

    /**
     * Whether viewer() opens a page, without making its detail: for the many entries of a work of which only a few are
     * shown (step 14.920).
     */
    public function hasViewer(): bool
    {
        return $this->hasPageImage() && (! isset($this->viewerConfig()['map']) || $this->viewer() !== null);
    }

    /** The viewer's settings of the entry's source in config/bibliography.php. */
    private function viewerConfig(): ?array
    {
        return config('bibliography.sources.' . ($this->source?->metadata['config'] ?? $this->source?->code) . '.viewer');
    }

    /** Whether the site has the image of the page the viewer opens. */
    private function hasPageImage(): bool
    {
        $volume = $this->sourceVolume;
        $page = $this->viewerPage();
        if (! $volume?->facsimile_code || ! $page || $this->source?->hasPageImages() === false) {
            return false;
        }
        // The images are the volume's: a page outside its scanned pages, or an entry that names another volume than
        // the one it hangs on, has no image here (step 14.325: «rasht-hamedan/v01/p1175», «dairat/v1043»).
        if (($volume->page_first && $this->page_start < $volume->page_first) || ($volume->page_last && $page > $volume->page_last)) {
            return false;
        }
        if ($this->volume_number !== null && $volume->volume_number !== null && (int) $this->volume_number !== (int) $volume->volume_number) {
            return false;
        }
        // The scan is of another printing than the one these citations count by (step 14.905): Fankha's pages of the
        // Mosul Awqaf vols. 1 and 7 and the Baghdad Awqaf vol. 3 hold other works in the scanned printing.

        return ! in_array($this->origin, (array) ($volume->metadata['facsimile']['other_printing_for'] ?? []), true);
    }

    /** The detail of the `open-catalog-viewer` event, or null when the volume has no page images. */
    public function viewer(): ?array
    {
        if (! $this->hasPageImage()) {
            return null;
        }
        $volume = $this->sourceVolume;
        $code = $volume->facsimile_code;
        $page = $this->viewerPage();
        // a cited page that is not the image's (Sezgin's German pages, step 14.527): the source's page map places it
        $config = $this->viewerConfig();
        if (isset($config['map'])) {
            $at = \App\Support\BibliographyLinks::mappedPage($config, (int) $volume->volume_number, $page);

            return $at ? ['catalogName' => $this->shownSourceName()] + \App\Support\BibliographyLinks::mappedViewer($config, (int) $volume->volume_number, $page, $at) : null;
        }

        return ['catalog' => $code, 'catalogName' => $this->shownSourceName(), 'volume' => $volume->volume_number ?? $this->volume_number ?? 1, 'page' => $page];
    }

    /**
     * The text of the cited page, for a source the site has as text only (plan docs/plans/source-page-text.md), or a
     * volume of it: Monzavi has images of volume 1 and text of all ten (step 14.840).
     */
    public function textPageUrl(): ?string
    {
        $page = $this->page_start ?: $this->sourceItem?->page_start;
        if (! $page || ! $this->source || ! ($volume = $this->volumeNumber())) {
            return null;
        }
        $textOnly = ! $this->source->hasPageImages() || ($this->sourceVolume && ! $this->sourceVolume->facsimile_code
            && config('bibliography.sources.' . ($this->source->metadata['config'] ?? $this->source->code) . '.text'));
        if (! $textOnly) {
            return null;
        }

        return route('source-pages.show', [$this->source->code, $volume, $page]);
    }

    /**
     * The text of the printed page the entry is on, for any source whose page texts or entries the site has: «متن
     * صفحه» beside «دیدن برگه» on the record page (step 13.80).
     */
    public function pageTextUrl(): ?string
    {
        $page = $this->text_page ?: $this->page_start ?: $this->sourceItem?->page_start;
        if (! $page || ! $this->source || ! $this->sourceVolume || ! \App\Support\PrintedPage::exists($this->sourceVolume, $page)) {
            return null;
        }

        return route('source-pages.show', [$this->source->code, $this->sourceVolume->volume_number, $page]);
    }

    /** The record's address in a catalogue on the web, where the entry has no page (Fihrist, step 14.498); only a web address. */
    public function recordUrl(): ?string
    {
        return preg_match('~^https?://\S+$~i', (string) $this->url) ? $this->url : null;
    }

    /** The page image the viewer opens, small enough for the side card. */
    public function thumbUrl(): ?string
    {
        $v = $this->viewer();

        return $v ? asset('storage/catalogs/' . $v['catalog'] . '/v' . str_pad($v['volume'], 2, '0', STR_PAD_LEFT) . '/p' . str_pad($v['page'], 4, '0', STR_PAD_LEFT) . '.webp') : null;
    }

    /** The printing as its volume, or else its source, names it: «۱۳۸۸، به کوشش رضا استادی». */
    public function editionLabel(): ?string
    {
        return $this->sourceVolume?->edition_label ?: $this->source?->edition_label;
    }

    /** The same in the page's language (step 14.778). */
    public function shownEditionLabel(): ?string
    {
        return $this->sourceVolume ? $this->sourceVolume->shown_edition_label : $this->source?->shown('edition_label');
    }

    /**
     * The heading of a library catalogue's text under «متن مأخذ» on the record page: «فهرست کتابخانه مسجد اعظم، چاپ ۱۳۸۸»,
     * the library's catalogue and the year of the printing when its volume's label gives one (vols 3 and 4 of
     * Masjid-e A'zam have none).
     */
    public function printedTextTitle(): string
    {
        $library = (string) $this->source?->library?->name;
        $name = $library !== ''
            ? __(str_starts_with($library, 'کتابخانه') ? 'فهرست :library' : 'فهرست کتابخانه :library', ['library' => $library])
            : ($this->sourceName() ?: __('فهرست کتابخانه'));

        return Num::digits(preg_match('/[0-9۰-۹]{4}/u', (string) $this->sourceVolume?->edition_label, $m) ? __(':name، چاپ :year', ['name' => $name, 'year' => $m[0]]) : $name);
    }

    /** The text as the page shows it: Fankha's page marks out, blank lines and spaces folded. */
    public static function cleanText(?string $text): ?string
    {
        if (blank($text)) {
            return null;
        }
        $cleaned = preg_replace('/<!--\s*page:\s*\d+\s*-->/u', '', $text);
        $cleaned = str_replace(["\r\n", "\r"], "\n", $cleaned);
        $cleaned = preg_replace('/^[ \t]+$/m', '', $cleaned);
        $cleaned = preg_replace('/[ \t]{2,}/u', ' ', $cleaned);
        $cleaned = preg_replace("/\n{3,}/u", "\n\n", $cleaned);

        return trim($cleaned);
    }

    /** The entry's own text, cleaned: a work's entry, or a copy's line. */
    public function cleanEntryText(): ?string
    {
        return self::cleanText($this->entry_text ?? $this->copy_text);
    }

    /** Whether the text was taken at another place than the one the entry now has. */
    public function textIsOutOfPlace(): bool
    {
        return $this->hasText() && $this->text_page !== null
            && ($this->text_page !== $this->page_start || $this->text_volume_number !== $this->volume_number);
    }
}
