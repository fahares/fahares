<?php

namespace App\Statements\Checks;

use App\Models\Entity;
use App\Models\Property;
use App\Models\Statement;
use Illuminate\Support\Facades\DB;

/**
 * One source of the copy names its scribe as a person the site knows, and another gives a name that is not that
 * person's by any spelling the model folds (NameForm::sameBearer, the person's own names): another form of the same
 * man's name, another scribe, or a slip of one of the two (step 14.853; the 213 copies of the shadow comparison whose
 * catalogue's name differs from the linked person's by a letter or a word are among them). No reviewer has decided.
 */
final class BareNameBesidePerson implements Check
{
    public function key(): string
    {
        return 'bare_name_beside_person';
    }

    public function find(): iterable
    {
        $rows = DB::table('statements as n')
            ->join('statements as p', fn ($j) => $j->on('p.subject_entity_id', '=', 'n.subject_entity_id')->on('p.property_id', '=', 'n.property_id'))
            ->join('entities as e', 'e.id', '=', 'n.subject_entity_id')
            ->join('entities as pe', 'pe.id', '=', 'p.value_entity_id')
            ->join('people', 'people.id', '=', 'pe.record_id')
            ->where('n.property_id', Property::byKey('scribe')->id)->where('n.value_key', 'like', 'n:%')->where('p.value_key', 'like', 'e:%')
            ->where('n.status', Statement::STATUS_CANDIDATE)->where('p.status', Statement::STATUS_CANDIDATE)
            ->where('e.type', Entity::MANUSCRIPT)->where('pe.type', Entity::PERSON)
            ->whereRaw("json_extract(n.support, '$.attestations') > 0")
            ->orderBy('e.record_id')->get(['e.record_id', 'n.value_text', 'people.name']);

        foreach ($rows->groupBy('record_id') as $record => $group) {
            $names = $group->pluck('value_text')->filter()->unique()->implode(' / ');
            $people = $group->pluck('name')->unique()->implode(' / ');
            yield ['record' => (int) $record, 'why' => "a name beside a person: {$names}; the person: {$people}",
                'fa' => "نام: {$names} · شخص: {$people}"];
        }
    }
}
