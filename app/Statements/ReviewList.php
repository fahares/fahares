<?php

namespace App\Statements;

use App\Models\Entity;
use App\Models\Property;
use App\Statements\Checks\Checks;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The reviewer's list of a property (backlog item 206, step 14.853): the records its checks point at, the decisions
 * that wait for a reviewer after a rebuild, and the copies whose «and others» the record and its wording tell
 * differently. The nightly sweep brings the list in step; a reviewer closes an item, and a closed item stays closed
 * when the sweep finds it again. Nothing here decides: the page writes a judgement through the Gateway.
 */
final class ReviewList
{
    public const TABLE = 'statement_review_items';

    /** A decision whose ground changed: Rebuild marked it `needs_review`. */
    public const NEEDS_REVIEW = 'needs_review';

    /** The record's «and others» flag and its wording differ (the shadow log). */
    public const OTHERS_FLAG = 'others_flag';

    /** The reasons in the order of the page's tabs, each with its name and what the reviewer is asked. */
    public const REASONS = [
        self::NEEDS_REVIEW => ['label' => 'داوری نیازمند بازبینی',
            'hint' => 'داوری‌ای که پیش‌تر ثبت شده و زمینه‌اش عوض شده است: گزاره‌ای که «قول دیگر» خوانده شده بود اکنون گفتۀ منبع دیگری را هم پشت سر دارد، یا گواهی‌هایش از هم جدا شده‌اند. گزارۀ درست را بپذیرید یا دوباره «قول دیگر» کنید.'],
        'absent_and_named' => ['label' => '«بی‌کا» در برابر کاتب',
            'hint' => 'یک منبع می‌گوید نسخه نام کاتب ندارد و منبع دیگر کاتبی را نام می‌برد. هیچ قاعده‌ای این را حل نمی‌کند؛ آن را که درست است بپذیرید و دیگری را «قول دیگر» یا رد کنید.'],
        'bare_name_beside_person' => ['label' => 'نامی کنار شخص',
            'hint' => 'یک منبع کاتب را شخصی شناخته و منبع دیگر نامی آورده که به آن شخص نمی‌خورد: یا صورت دیگر نام همان شخص است، یا کاتب دیگری است، یا یکی از دو منبع خطا کرده است.'],
        'scribe_outside_copy_date' => ['label' => 'کتابت بیرون از زندگی کاتب',
            'hint' => 'تاریخ کتابت با درگذشت کاتبِ پیوندخورده نمی‌خواند: پیوند به هم‌نام، نسبت نادرست فهرست، یا یکی از دو تاریخ خطاست.'],
        'autograph_not_by_author' => ['label' => 'دستخط مؤلف، کاتب دیگر',
            'hint' => 'نسخه «دستخط مؤلف» ثبت شده ولی کاتبش مؤلف اثر نیست: مؤلف اثر عوض شده، نسخه به اثر دیگری رفته، یا اثر پس از ثبت نسخه مؤلف گرفته است. کاتب یا مؤلف را در صفحۀ خودشان اصلاح کنید و مورد را ببندید.'],
        self::OTHERS_FLAG => ['label' => '«و دیگران»',
            'hint' => 'نشان «و دیگران» در رکورد با عبارت نام کاتب نمی‌خواند: عبارت می‌گوید دیگرانی هم بوده‌اند و نشان خاموش است، یا نشان روشن است و عبارت کسی جز نام‌برده‌ها را نمی‌گوید.'],
    ];

    /**
     * Brings the list of a property in step with what is found now.
     *
     * @return array{found: int, new: int, gone: int}
     */
    public function sweep(string $property = 'scribe'): array
    {
        $found = $this->find($property);
        $tally = ['found' => 0, 'new' => 0, 'gone' => 0];
        $now = now();
        $rows = DB::table(self::TABLE)->where('property', $property)->get(['id', 'entity_id', 'reason', 'why', 'gone_at'])
            ->keyBy(fn ($row) => "{$row->reason} {$row->entity_id}");

        foreach ($found as $reason => $entities) {
            foreach (array_chunk($entities, 500, true) as $chunk) {
                $new = [];
                $seen = [];
                foreach ($chunk as $entity => $why) {
                    $tally['found']++;
                    $row = $rows->get("{$reason} {$entity}");
                    if (! $row) {
                        $new[] = ['entity_id' => $entity, 'property' => $property, 'reason' => $reason, 'why' => $why,
                            'first_seen_at' => $now, 'last_seen_at' => $now];
                    } elseif ($row->why !== $why || $row->gone_at !== null) {
                        DB::table(self::TABLE)->where('id', $row->id)->update(['why' => $why, 'last_seen_at' => $now, 'gone_at' => null]);
                    } else {
                        $seen[] = $row->id;
                    }
                }
                DB::table(self::TABLE)->insert($new);
                DB::table(self::TABLE)->whereIn('id', $seen)->update(['last_seen_at' => $now]);
                $tally['new'] += count($new);
            }
        }
        foreach ($rows as $row) {
            // an item may be found with nothing to say of it (null): the key is what counts
            if ($row->gone_at === null && ! array_key_exists($row->entity_id, $found[$row->reason] ?? [])) {
                DB::table(self::TABLE)->where('id', $row->id)->update(['gone_at' => $now]);
                $tally['gone']++;
            }
        }

        return $tally;
    }

    /** @return array<string, array<int, ?string>> by reason and entity id, what was seen */
    private function find(string $property): array
    {
        $found = array_fill_keys(array_keys(self::REASONS), []);
        $id = Property::byKey($property)->id;

        foreach (Checks::of($property) as $check) {
            // a check that is not a reason of the page lists too much for one reviewer to close copy by copy (the dated copies
            // of every scribe that several namesakes were folded into: thousands), and stays with `statements:review-list`
            if (! isset(self::REASONS[$check->key()])) {
                continue;
            }
            $byRecord = [];
            foreach ($check->find() as $one) {
                $byRecord[$one['record']] = $one['fa'] ?? $one['why'];
            }
            foreach (array_chunk($byRecord, 1000, true) as $chunk) {
                foreach (Entity::query()->where('type', Entity::MANUSCRIPT)->whereIn('record_id', array_keys($chunk))->pluck('id', 'record_id') as $record => $entity) {
                    $found[$check->key()][$entity] = $chunk[$record];
                }
            }
        }

        $waiting = DB::table('judgements as j')->join('judgement_attestations as ja', 'ja.judgement_id', '=', 'j.id')
            ->join('attestations as a', 'a.id', '=', 'ja.attestation_id')->join('statements as s', 's.id', '=', 'a.statement_id')
            ->where('j.needs_review', true)->where('s.property_id', $id)->distinct()->get(['s.subject_entity_id', 'j.review_why']);
        foreach ($waiting as $row) {
            $found[self::NEEDS_REVIEW][$row->subject_entity_id] = $row->review_why;
        }

        foreach (ShadowLog::open()->where('property', $property)->where('columns', 'like', '%"has_other_scribes"%')->pluck('entity_id') as $entity) {
            $found[self::OTHERS_FLAG][$entity] = null;
        }

        return array_filter($found, fn (string $reason) => $reason !== self::OTHERS_FLAG || $property === 'scribe', ARRAY_FILTER_USE_KEY);
    }

    /** What waits for a reviewer: found by the last sweep and not closed. */
    public static function open(): Builder
    {
        return DB::table(self::TABLE)->whereNull('gone_at')->whereNull('closed_at');
    }

    public function close(int $id, ?int $userId, ?string $note): void
    {
        DB::table(self::TABLE)->where('id', $id)->update(['closed_at' => now(), 'closed_by' => $userId, 'close_note' => $note]);
    }

    public function reopen(int $id): void
    {
        DB::table(self::TABLE)->where('id', $id)->update(['closed_at' => null, 'closed_by' => null, 'close_note' => null]);
    }
}
