<?php

namespace App\Statements\Readers;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Property;
use App\Statements\Gateway;
use App\Statements\Projector;
use App\Statements\Refused;
use App\Statements\Registry;
use App\Statements\Value;
use Illuminate\Support\Facades\DB;

/**
 * Brings the attestations read from the records' own columns (`method = record`) in step with what the columns say
 * now (backlog item 206, step 14.803; docs/plans/statement-model-phase2.md, step 2). For each copy it reads the
 * drafts again and compares them with the attestations of that method still standing: a draft with none is attested,
 * an attestation with no draft is retracted (the row stays), and what is the same is left alone. So a second run
 * writes nothing, and a run that stopped goes on from any copy.
 *
 * It writes through the gateway and only the statement model's tables.
 */
final class RecordFill
{
    public function __construct(private readonly Gateway $gateway = new Gateway(), private readonly ScribeRecord $reader = new ScribeRecord())
    {
    }

    /**
     * @param  iterable<int>  $ids  manuscripts
     * @param  bool  $force  read the columns even where they are as the model left them (`Refresh`, for a record of which nothing is said)
     * @return array{copies: int, kept: int, added: int, retracted: int, echoed: int, refused: array<int, string>}
     */
    public function scribes(iterable $ids, bool $dry = false, bool $force = false): array
    {
        $tally = ['copies' => 0, 'kept' => 0, 'added' => 0, 'retracted' => 0, 'echoed' => 0, 'refused' => []];
        $read = $this->reader->many($ids);
        $standing = $this->standing(array_keys($read), $read);
        $people = array_filter(array_unique(array_merge(...array_map(fn (array $r) => array_column($r['drafts'], 'person_id'), array_values($read)) ?: [[]])));
        $entities = $people === [] ? collect()
            : DB::table('entities')->where('type', Entity::PERSON)->whereIn('record_id', $people)->pluck('id', 'record_id');

        foreach ($read as $id => $one) {
            $tally['copies']++;
            $left = $standing[$id] ?? [];
            $new = [];
            foreach ($one['drafts'] as $draft) {
                $signature = self::ofDraft($draft, $entities);
                $found = array_search($signature, array_column($left, 'signature', 'id'), true);
                if ($found === false) {
                    $new[] = $draft;
                } else {
                    unset($left[$found]);
                    $tally['kept']++;
                }
            }
            $tally['retracted'] += count($left);
            $tally['added'] += count($new);
            // with the property live the columns are written from the statements: a change found in columns that are as
            // the model left them is the model's own writing (a verdict on another source's saying, a new reading), not
            // something the record's entry said, and is not read back (step 14.886). Columns that are not were written
            // by other code, and are read as before.
            if (! $force && ($left !== [] || $new !== []) && $this->echoed($id)) {
                $tally['kept'] += count($left);
                $tally['retracted'] -= count($left);
                $tally['added'] -= count($new);
                $tally['echoed']++;

                continue;
            }
            if ($dry || ($left === [] && $new === [])) {
                continue;
            }
            try {
                DB::transaction(function () use ($left, $new, $one, $id) {
                    foreach (Attestation::query()->whereIn('id', array_keys($left))->get() as $attestation) {
                        $this->gateway->retract($attestation);
                    }
                    foreach ($new as $draft) {
                        $attestation = $this->gateway->attest(...$this->reader->arguments($draft, $one, $id));
                        // one reading in the place of one: the new one says which it replaced (a corrected wording)
                        if (count($new) === 1 && count($left) === 1) {
                            $attestation->forceFill(['replaces_id' => array_key_first($left)])->save();
                        }
                    }
                });
            } catch (Refused $e) {
                $tally['added'] -= count($new);
                $tally['retracted'] -= count($left);
                $tally['refused'][$id] = $e->getMessage();
            }
        }

        return $tally;
    }

    /** Whether the copy's columns are, with the property live, as the model itself left them (`entities.laid_hash`, step 14.890). */
    private function echoed(int $id): bool
    {
        if (! Registry::live('scribe')) {
            return false;
        }
        $entity = Entity::query()->where('type', Entity::MANUSCRIPT)->where('record_id', $id)->whereNull('merged_into_id')->first();

        return $entity !== null && $entity->laid_hash !== null && $entity->laid_hash === (new Projector())->held($entity);
    }

    /**
     * The attestations of this method that still stand, by copy and then by id, each with its signature.
     *
     * @param  list<int>  $ids
     * @param  array<int, array{entry_id: ?int}>  $read
     * @return array<int, array<int, array{id: int, signature: string}>>
     */
    private function standing(array $ids, array $read): array
    {
        $property = Property::byKey('scribe')->id;
        // an attestation follows its entry, and an entry may have moved to another copy since: every entry of these copies
        $byEntry = DB::table('source_entries')->where('citable_type', \App\Models\Manuscript::class)->whereIn('citable_id', $ids)->pluck('citable_id', 'id');
        $byEntity = DB::table('entities')->where('type', Entity::MANUSCRIPT)->whereIn('record_id', $ids)->pluck('record_id', 'id');
        $columns = ['id', 'source_entry_id', 'subject_entity_id', 'stance', 'value_entity_id', 'value_text', 'value_term', 'raw_text', 'certainty', 'hedge_raw'];
        $query = fn () => DB::table('attestations')->where('property_id', $property)->where('method', ScribeRecord::METHOD)->whereNull('retracted_at');
        $rows = $query()->whereIn('source_entry_id', $byEntry->keys())->get($columns)
            ->merge($byEntity->isEmpty() ? [] : $query()->whereNull('source_entry_id')->whereIn('subject_entity_id', $byEntity->keys())->get($columns));
        $qualifiers = $rows->isEmpty() ? collect() : DB::table('attestation_qualifiers')->whereIn('attestation_id', $rows->pluck('id'))
            ->whereIn('qualifier', ['order', 'named_as'])->get(['attestation_id', 'qualifier', 'value_number', 'value_term'])->groupBy('attestation_id');

        $standing = [];
        foreach ($rows as $row) {
            $copy = $row->source_entry_id ? $byEntry[$row->source_entry_id] : $byEntity[$row->subject_entity_id];
            $q = $qualifiers->get($row->id, collect())->keyBy('qualifier');
            $standing[$copy][$row->id] = ['id' => $row->id, 'signature' => self::signature($row->stance, $row->value_entity_id, self::text($row),
                $row->raw_text, $row->certainty, $row->hedge_raw, isset($q['order']) ? (int) $q['order']->value_number : null, $q['named_as']->value_term ?? null,
                // an attestation that hangs on another entry than the record's own is not what the reader would write now
                $row->source_entry_id === null || $row->source_entry_id === ($read[$copy]['entry_id'] ?? null))];
        }

        return $standing;
    }

    /** @param  \Illuminate\Support\Collection<int, int>  $entities  the entity of each person who has one */
    public static function ofDraft(array $draft, $entities): string
    {
        $absent = $draft['stance'] === Attestation::STANCE_ABSENT;

        return self::signature($draft['stance'],
            // a person with no entity yet has no attestation either
            $draft['person_id'] ? $entities[$draft['person_id']] ?? -1 : null,
            $absent ? null : (! empty($draft['others']) ? '@' . Value::OTHERS : Value::name((string) $draft['name'])->text),
            $draft['raw_text'], $draft['certainty'], $draft['hedge_raw'], $draft['order'], $draft['named_as'], true);
    }

    /** The value of a stored attestation as a draft's signature has it. */
    public static function text(object $row): ?string
    {
        return $row->value_term === Value::OTHERS ? '@' . Value::OTHERS : $row->value_text;
    }

    public static function signature(string $stance, ?int $entity, ?string $text, ?string $wording, ?string $certainty, ?string $hedge, ?int $order,
        ?string $namedAs, bool $ownEntry): string
    {
        return json_encode([$stance, $entity, $text, $wording, $certainty, $hedge, $order, $namedAs, $ownEntry], JSON_UNESCAPED_UNICODE);
    }
}
