<?php

namespace App\Statements\Checks;

use App\Models\Entity;
use App\Models\Property;
use Illuminate\Support\Facades\DB;

/**
 * The scribe in effect is a person who was dead when the copy was written, or not yet of an age to write it: the
 * attribution or the link to the person is wrong, or one of the two dates is (the user's example, 4 Dey 1405: a copy
 * of the fifth century given to a man of the first).
 *
 * Both dates are often approximate, so a few years over are let pass: the copy's earliest year later than the latest
 * year of death by more than YEARS_AFTER, or its latest year earlier than the earliest year of death by more than
 * LIFETIME.
 */
final class ScribeOutsideCopyDate implements Check
{
    public const YEARS_AFTER = 5;

    public const LIFETIME = 110;

    public function key(): string
    {
        return 'scribe_outside_copy_date';
    }

    public function find(): iterable
    {
        $rows = DB::table('statements as s')
            ->join('entities as e', 'e.id', '=', 's.subject_entity_id')
            ->join('entities as pe', 'pe.id', '=', 's.value_entity_id')
            ->join('manuscripts as m', 'm.id', '=', 'e.record_id')
            ->join('people as p', 'p.id', '=', 'pe.record_id')
            ->where('s.property_id', Property::byKey('scribe')->id)->whereNotNull('s.basis')
            ->where('e.type', Entity::MANUSCRIPT)->where('pe.type', Entity::PERSON)
            ->whereNotNull('m.copy_date_from')
            ->whereRaw('coalesce(p.death_to, p.death_year_hijri) is not null')
            ->whereRaw('(m.copy_date_from > coalesce(p.death_to, p.death_year_hijri) + ? or coalesce(m.copy_date_to, m.copy_date_from) < coalesce(p.death_from, p.death_year_hijri) - ?)',
                [self::YEARS_AFTER, self::LIFETIME])
            ->orderBy('m.id')
            ->get(['m.id', 'm.copy_date_from', 'm.copy_date_to', 'p.name', 'p.death_from', 'p.death_to', 'p.death_year_hijri']);

        foreach ($rows as $row) {
            $death = $row->death_to ?? $row->death_year_hijri;
            $copied = $row->copy_date_from === $row->copy_date_to || $row->copy_date_to === null ? $row->copy_date_from : "{$row->copy_date_from}-{$row->copy_date_to}";
            yield ['record' => (int) $row->id, 'why' => $row->copy_date_from > $death
                ? "copied {$copied}, " . ($row->copy_date_from - $death) . " years after the death of {$row->name} ({$death})"
                : "copied {$copied}, " . (($row->death_from ?? $row->death_year_hijri) - ($row->copy_date_to ?? $row->copy_date_from)) . " years before the death of {$row->name} ({$death})",
                'fa' => $row->copy_date_from > $death
                    ? "کتابت {$copied}، " . ($row->copy_date_from - $death) . " سال پس از درگذشت {$row->name} ({$death})"
                    : "کتابت {$copied}، " . (($row->death_from ?? $row->death_year_hijri) - ($row->copy_date_to ?? $row->copy_date_from)) . " سال پیش از درگذشت {$row->name} ({$death})"];
        }
    }
}
