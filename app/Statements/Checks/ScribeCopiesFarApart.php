<?php

namespace App\Statements\Checks;

use App\Models\Entity;
use App\Models\Property;
use Illuminate\Support\Facades\DB;

/**
 * The dated copies of one scribe lie further apart than a man writes (step 14.822): several scribes of one name were
 * linked to one person, or one of the dates is wrong. Unlike the scribe's own dates (ScribeOutsideCopyDate), this
 * needs no year of death, which few scribes have.
 *
 * The span is from the latest year the earliest copy may have (a copy «of the 12th century» counts as 1200) to the
 * earliest year of the latest one. Every dated copy of such a person is listed, with the person and the span, so the
 * list sorts by person.
 */
final class ScribeCopiesFarApart implements Check
{
    public const WORKING_LIFE = 70;

    public function key(): string
    {
        return 'scribe_copies_far_apart';
    }

    public function find(): iterable
    {
        $copies = fn () => DB::table('statements as s')
            ->join('entities as e', 'e.id', '=', 's.subject_entity_id')
            ->join('manuscripts as m', 'm.id', '=', 'e.record_id')
            ->where('s.property_id', Property::byKey('scribe')->id)->whereNotNull('s.basis')->whereNotNull('s.value_entity_id')
            ->where('e.type', Entity::MANUSCRIPT)->whereNotNull('m.copy_date_from');

        $people = $copies()->groupBy('s.value_entity_id')
            ->havingRaw('max(m.copy_date_from) - min(coalesce(m.copy_date_to, m.copy_date_from)) > ?', [self::WORKING_LIFE])
            ->get(['s.value_entity_id', DB::raw('count(*) as copies'), DB::raw('min(coalesce(m.copy_date_to, m.copy_date_from)) as first'),
                DB::raw('max(m.copy_date_from) as last')])->keyBy('value_entity_id');
        if ($people->isEmpty()) {
            return;
        }
        $names = DB::table('entities as pe')->join('people as p', 'p.id', '=', 'pe.record_id')->where('pe.type', Entity::PERSON)
            ->whereIn('pe.id', $people->keys())->pluck('p.name', 'pe.id');

        foreach ($copies()->whereIn('s.value_entity_id', $people->keys())->orderBy('m.id')
            ->get(['m.id', 'm.copy_date_from', 'm.copy_date_to', 's.value_entity_id']) as $row) {
            $person = $people[$row->value_entity_id];
            $copied = $row->copy_date_to === null || $row->copy_date_to === $row->copy_date_from ? $row->copy_date_from : "{$row->copy_date_from}-{$row->copy_date_to}";
            yield ['record' => (int) $row->id, 'why' => ($names[$row->value_entity_id] ?? 'person') . ": {$person->copies} dated copies from {$person->first} to {$person->last}"
                . ' (' . ($person->last - $person->first) . " years); this one {$copied}",
                'fa' => ($names[$row->value_entity_id] ?? 'شخص') . ": {$person->copies} نسخۀ تاریخ‌دار از {$person->first} تا {$person->last}"
                    . ' (' . ($person->last - $person->first) . " سال)؛ این نسخه {$copied}"];
        }
    }
}
