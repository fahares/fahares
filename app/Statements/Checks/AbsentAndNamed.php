<?php

namespace App\Statements\Checks;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Property;
use App\Models\Statement;
use App\Statements\ValueKey;
use Illuminate\Support\Facades\DB;

/**
 * One source says the copy names no scribe, another names one, and no reviewer has decided (the user's decision, 4
 * Dey 1405). No rule settles it: «بی‌کا» may be the cataloguer's formula for one part of a collection whose scribe
 * signed another part, and the name may be a wrong attribution. Until it is decided the order of the sources says
 * which is in effect, as for any other disagreement.
 *
 * A record whose own columns hold both (backlog item 211) is not this: there one source says the two.
 */
final class AbsentAndNamed implements Check
{
    public function key(): string
    {
        return 'absent_and_named';
    }

    public function find(): iterable
    {
        $property = Property::byKey('scribe')->id;
        $subjects = DB::table('statements as a')
            ->join('statements as n', fn ($j) => $j->on('n.subject_entity_id', '=', 'a.subject_entity_id')->on('n.property_id', '=', 'a.property_id'))
            ->where('a.property_id', $property)->where('a.value_key', ValueKey::ABSENT)->where('n.value_key', '!=', ValueKey::ABSENT)
            ->where('a.status', Statement::STATUS_CANDIDATE)->where('n.status', Statement::STATUS_CANDIDATE)
            ->distinct()->orderBy('a.subject_entity_id')->pluck('a.subject_entity_id');

        foreach ($subjects->chunk(500) as $chunk) {
            $decided = DB::table('statements')->whereIn('subject_entity_id', $chunk)->where('property_id', $property)
                ->where('status', Statement::STATUS_ACCEPTED)->pluck('subject_entity_id')->flip();
            $said = DB::table('attestations as t')->join('statements as s', 's.id', '=', 't.statement_id')
                ->whereIn('s.subject_entity_id', $chunk)->where('s.property_id', $property)->where('s.status', Statement::STATUS_CANDIDATE)
                ->whereNull('t.retracted_at')->where('t.kind', Attestation::KIND_SOURCE)->whereNotNull('t.source_entry_id')
                ->get(['s.subject_entity_id', 's.value_key', 's.value_text', 't.source_entry_id'])->groupBy('subject_entity_id');
            $records = Entity::query()->whereIn('id', $chunk)->where('type', Entity::MANUSCRIPT)->pluck('record_id', 'id');

            foreach ($chunk as $subject) {
                $rows = $said[$subject] ?? collect();
                $absent = $rows->where('value_key', ValueKey::ABSENT)->pluck('source_entry_id')->unique();
                $named = $rows->where('value_key', '!=', ValueKey::ABSENT);
                $names = $named->pluck('source_entry_id')->unique();
                if (isset($decided[$subject]) || ! isset($records[$subject]) || $absent->diff($names)->isEmpty() || $names->diff($absent)->isEmpty()) {
                    continue;
                }
                yield ['record' => (int) $records[$subject], 'why' => 'one source names no scribe, another says: '
                    . $named->pluck('value_text')->filter()->unique()->implode(' / '),
                    'fa' => 'یک منبع «بی‌کا» می‌گوید و منبع دیگر: ' . $named->pluck('value_text')->filter()->unique()->implode(' / ')];
            }
        }
    }
}
