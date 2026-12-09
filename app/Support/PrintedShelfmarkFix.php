<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Sources\Extractors\Extractors;
use App\Sources\TextRefresh;
use App\Suggestions\SuggestionApplier;
use App\Suggestions\SuggestionRegistry;
use InvalidArgumentException;

/**
 * A shelfmark that a printed library catalogue gives another way than Fankha (backlog item 64, step 14.554): the
 * panel's queue «شمارۀ نسخه از روی فهرست چاپی» holds one copy each, with the entry or entries of the catalogue that
 * may be it. The reviewer's reading is written as an approved suggestion writes a shelfmark (its sort keys follow);
 * the number the copy had stays on it as another number, «در فنخا» (metadata.other_shelfmarks), since Fankha and the
 * works that cite it give it; and the copy's entries in that catalogue take their printed text again for the new
 * number, at the page of the entry the reviewer took. One «verify» in the audit log undoes all three.
 */
class PrintedShelfmarkFix
{
    public const TYPE = 'printed_shelfmark';

    /** The levels the list gives each copy, as the panel names them. */
    public const LEVELS = [
        'high' => 'مطمئن',
        'low' => 'عنوان عام یا مؤلف ناهمخوان',
        'ambiguous' => 'چند مدخل',
        'taken' => 'شماره از آنِ نسخۀ دیگر',
        'twin' => 'شماره از آنِ رکورد دیگری از همان اثر',
    ];

    public const GROUPS = [
        'not found' => 'شماره روی صفحۀ ارجاع نیست',
        'taken by a misprint' => 'برداشته با یک عدد اختلاف',
        'match: shelfmark_only' => 'تطبیق «فقط شماره»',
        'match: ambiguous' => 'تطبیق مبهم',
        'match: none' => 'بی‌تطبیق',
    ];

    /** The copy of the same library that holds this shelfmark now, if any. */
    public static function holder(Manuscript $copy, string $shelfmark): ?Manuscript
    {
        return FankhaOcrFix::shelfmarkHolder($copy, $shelfmark);
    }

    /**
     * Writes $reading as the copy's shelfmark; $option is the list's entry the reviewer took (its page), or null for a
     * typed reading, whose entries are sought near their own page.
     *
     * @return array{written: list<array>, copies: list<int>, retexts: int}
     */
    public static function write(ManuscriptReview $review, string $reading, ?array $option, ?int $userId, ?string $ip): array
    {
        $copy = $review->manuscript;
        if (! $copy) {
            throw new InvalidArgumentException('این نسخه دیگر وجود ندارد.');
        }
        $old = (string) $copy->shelfmark;
        if ($old === $reading) {
            throw new InvalidArgumentException('شمارۀ نسخه همین است.');
        }
        if ($holder = self::holder($copy, $reading)) {
            throw new InvalidArgumentException('شمارۀ «' . $reading . '» از آنِ نسخۀ #' . Fa::digits((string) $holder->id) . ' از همین کتابخانه است؛ نخست شمارۀ آن را درست کنید یا دو نسخه را ادغام کنید.');
        }
        $metaBefore = $copy->metadata;
        $result = app(SuggestionApplier::class)->apply($copy, SuggestionRegistry::field(Manuscript::class, 'shelfmark'), ['applied_value' => $reading]);
        $copy->refresh();

        // the number Fankha gave stays on the copy
        $meta = (array) ($copy->metadata ?? []);
        $others = array_values(array_filter((array) ($meta['other_shelfmarks'] ?? []), fn ($o) => ($o['shelfmark'] ?? null) !== $reading));
        if ($old !== '' && ! collect($others)->contains(fn ($o) => ($o['shelfmark'] ?? null) === $old)) {
            $others[] = ['shelfmark' => $old, 'in' => 'fankha', 'review' => $review->id];
        }
        $meta['other_shelfmarks'] = $others;
        $copy->forceFill(['metadata' => $meta])->save();

        // the copy's entries in the catalogue, read again for the new number
        $retexts = [];
        $added = null;
        $source = Source::where('code', $review->suggestion['source'] ?? '')->first();
        if ($source) {
            // the page of the copy's own line: an extractor finds a number on the page it stands
            $at = fn (SourceEntry $e) => $option && (int) ($option['volume'] ?? 0) === (int) $e->volume_number ? (int) ($option['shelf_page'] ?: $option['page']) : null;
            $read = function (SourceEntry $e) use ($at, $reading) {
                $page = $at($e);

                return $page ? (Extractors::extract($e, $page, $reading, true) ?? TextRefresh::find($e->forceFill(['page_start' => $page]), $reading)) : TextRefresh::find($e, $reading);
            };
            $entries = SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->where('source_id', $source->id)->get();
            foreach ($entries as $entry) {
                $entry->setRelation('source', $source)->setRelation('citable', $copy);
                if (! Extractors::canRead($entry)) {
                    continue;
                }
                $before = $entry->getOriginal('page_start');
                // a machine match in another volume of the printing goes to the volume of the entry taken
                $moved = null;
                if ($option && $entry->origin === SourceEntry::ORIGIN_MATCH && (int) $entry->volume_number !== (int) $option['volume']
                    && ($volume = $source->volumes()->where('volume_number', (int) $option['volume'])->first())) {
                    $moved = $entry->only(['source_volume_id', 'volume_number']);
                    $entry->forceFill(['source_volume_id' => $volume->id, 'volume_number' => $volume->volume_number])->setRelation('sourceVolume', $volume);
                }
                $text = $read($entry);
                $entry->page_start = $before;
                if (! $text && $moved) {
                    $entry->forceFill($moved);
                    $moved = null;
                }
                if ($text && ($columns = TextRefresh::apply($entry, null, null, $text))) {
                    $columns += $moved ?? [];
                    // a machine match the reviewer has now seen at its page is confirmed
                    if ($entry->origin === SourceEntry::ORIGIN_MATCH) {
                        $columns += $entry->only(['status', 'reviewed_by', 'reviewed_at', 'match_method']);
                        $entry->forceFill(['status' => SourceEntry::STATUS_VERIFIED, 'reviewed_by' => $userId, 'reviewed_at' => now(), 'match_method' => self::TYPE])->save();
                    }
                    $retexts[] = $columns;
                }
            }
            // a copy the matching of this printing left out (backlog item 64): its entry there, at the page taken
            if ($entries->isEmpty() && $option && str_starts_with((string) ($review->suggestion['group'] ?? ''), 'match')
                && ($volume = $source->volumes()->where('volume_number', (int) $option['volume'])->first())) {
                $entry = (new SourceEntry)->forceFill(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
                    'source_volume_id' => $volume->id, 'volume_number' => $volume->volume_number, 'page_start' => (int) $option['page'],
                    'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_MATCH, 'match_method' => self::TYPE,
                    'status' => SourceEntry::STATUS_VERIFIED, 'reviewed_by' => $userId, 'reviewed_at' => now()]);
                $entry->setRelation('source', $source)->setRelation('citable', $copy);
                if ($text = $read($entry)) {
                    $entry->page_start = (int) $option['page'];
                    $entry->save();
                    TextRefresh::apply($entry, null, null, $text);
                    $added = $entry->id;
                }
            }
            Extractors::forget();
        }

        AuditLog::create(['user_id' => $userId, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'verify',
            'old_values' => $result['old'] + ['metadata' => $metaBefore] + ($retexts ? ['retexts' => $retexts] : []),
            'new_values' => $result['new'] + ['metadata' => $meta, 'review' => self::TYPE . ':' . $review->id] + ($added ? ['added_source_entry' => $added] : []),
            'ip_address' => $ip]);

        return [
            'written' => [['model' => 'Manuscript', 'id' => $copy->id, 'column' => 'shelfmark'],
                ...array_map(fn ($r) => ['model' => 'SourceEntry', 'id' => $r['id'], 'column' => 'text'], $retexts),
                ...($added ? [['model' => 'SourceEntry', 'id' => $added, 'column' => 'created']] : [])],
            'copies' => [$copy->id],
            'retexts' => count($retexts) + ($added ? 1 : 0),
        ];
    }
}
