<?php

namespace App\Statements;

use App\Models\Entity;
use Illuminate\Support\Facades\DB;

/**
 * The scribe of a copy in today's tables (step 14.796): `manuscripts.is_bika`, `scribe_id`, `scribe_name`,
 * `scribe_certainty`, `scribe_hedge_raw`, and the `manuscript_people` rows with the role «scribe».
 *
 * `manuscripts.has_other_scribes` is «and others, not named» (the user's decision, 5 Dey 1405; step 14.842): it is on
 * where the source in effect says so after its names.
 */
final class ScribeProjection implements Projection
{
    public function property(): string
    {
        return 'scribe';
    }

    public function compute(Entity $entity, array $effective): array
    {
        $people = [];
        $absent = false;
        $wording = null;
        $own = null;
        $read = null;
        $others = false;
        foreach ($effective as $row) {
            if ($row['statement']->value_key === ValueKey::OTHERS) {
                $others = true;

                continue;
            }
            if ($row['statement']->value_key === ValueKey::ABSENT) {
                $absent = true;

                continue;
            }
            $wording ??= $row['attestation']?->raw_text;
            $own ??= $row['attestation']?->method === 'record';
            $read ??= $row['attestation']?->method === Readers\CatalogueFill::METHOD && $row['attestation']->reader !== null;
            $people[] = [
                'person_id' => $row['statement']->value_entity_id ? $this->personId($row['statement']->value_entity_id) : null,
                // the wording of the source in effect, not of whichever attestation came first
                'name' => $row['attestation']?->value_text ?? $row['statement']->value_text,
                'certainty' => $row['attestation']?->certainty,
                'hedge_raw' => $row['attestation']?->hedge_raw,
            ];
        }

        // today's child table holds the scribes that are people, and every scribe of a copy that has more than one; a
        // single bare name is only in the record's wording
        $rows = count($people) > 1 ? $people : array_values(array_filter($people, fn (array $p) => $p['person_id'] !== null));

        // a catalogue's line is read by rule, by a reader of that catalogue, and its wording holds what is not the scribe's name (a second script before
        // it, for whom the copy was made after it): the column takes the names as read, not the line (step 14.848)
        if ($read && $people !== []) {
            $wording = implode(' و ', array_filter(array_column($people, 'name'), fn ($name) => $name !== null && $name !== '')) ?: $wording;
        }

        return [
            'is_bika' => $absent && $people === [],
            'scribe_id' => $people[0]['person_id'] ?? null,
            // the record's column holds the source's whole wording («الف و ب» for two scribes), and nothing where the
            // source's wording was not kept and the scribe is a person
            // nor where another source than the record's own columns only names the scribe by a role («مؤلف») and
            // the person is found; the record's own «ناظم» stays as it is written
            'scribe_name' => (($people[0]['person_id'] ?? null) !== null && $wording !== null && ! $own && Readers\CatalogueFill::role($wording) !== null ? null : $wording)
                ?? (($people[0]['person_id'] ?? null) === null ? $people[0]['name'] ?? null : null),
            'scribe_certainty' => $people[0]['certainty'] ?? null,
            'scribe_hedge_raw' => $people[0]['hedge_raw'] ?? null,
            'has_other_scribes' => $others && $people !== [],
            // a row holds a name of its own only where it has no person
            'manuscript_people' => array_map(fn (array $p) => ['person_id' => $p['person_id'],
                'name' => $p['person_id'] === null ? $p['name'] : null, 'certainty' => $p['certainty'], 'hedge_raw' => $p['hedge_raw']], $rows),
        ];
    }

    public function current(Entity $entity): array
    {
        $copy = DB::table('manuscripts')->where('id', $entity->record_id)
            ->first(['is_bika', 'scribe_id', 'scribe_name', 'scribe_certainty', 'scribe_hedge_raw', 'has_other_scribes']);
        $people = DB::table('manuscript_people')->where('manuscript_id', $entity->record_id)->where('role', 'scribe')
            ->orderBy('position')->orderBy('id')->get(['person_id', 'name', 'certainty', 'hedge_raw']);

        $people = $people->map(fn ($p) => ['person_id' => $p->person_id, 'name' => $p->person_id === null ? self::blank($p->name) : null,
            'certainty' => self::blank($p->certainty), 'hedge_raw' => self::blank($p->hedge_raw)])->all();
        // the first scribe's row is kept by the record's own columns (Manuscript::saved): the doubt and its word are
        // on the record.
        if ($people !== [] && $people[0]['person_id'] === $copy?->scribe_id) {
            $people[0]['certainty'] ??= self::blank($copy?->scribe_certainty);
            $people[0]['hedge_raw'] ??= self::blank($copy?->scribe_hedge_raw);
        }

        return [
            'is_bika' => (bool) $copy?->is_bika,
            'scribe_id' => $copy?->scribe_id,
            'scribe_name' => self::blank($copy?->scribe_name),
            'scribe_certainty' => self::blank($copy?->scribe_certainty),
            'scribe_hedge_raw' => self::blank($copy?->scribe_hedge_raw),
            'has_other_scribes' => (bool) $copy?->has_other_scribes,
            'manuscript_people' => $people,
        ];
    }

    public function write(Entity $entity, array $computed, array $current): array
    {
        $columns = array_diff_key($computed, ['manuscript_people' => true]);
        $changed = [];
        foreach ($columns as $column => $value) {
            if ($value != ($current[$column] ?? null)) {
                $changed[$column] = ['old' => $current[$column] ?? null, 'new' => $value];
            }
        }
        $rowsDiffer = $computed['manuscript_people'] != $current['manuscript_people'];
        if ($changed === [] && ! $rowsDiffer) {
            return [];
        }
        $id = $entity->record_id;

        DB::transaction(function () use ($id, $changed, $computed, $current, $rowsDiffer) {
            if ($changed !== []) {
                // past the record's hooks: they derive one of these from another, and the statements already say each
                DB::table('manuscripts')->where('id', $id)->update(array_map(fn (array $c) => $c['new'], $changed) + ['updated_at' => now()]);
            }
            if ($rowsDiffer) {
                $this->writeRows($id, $computed['manuscript_people']);
            }
            \App\Models\AuditLog::create(['user_id' => auth()->id(), 'auditable_type' => \App\Models\Manuscript::class, 'auditable_id' => $id,
                'action' => 'projection',
                'old_values' => array_map(fn (array $c) => $c['old'], $changed) + ($rowsDiffer ? ['manuscript_people' => $current['manuscript_people']] : []),
                'new_values' => array_map(fn (array $c) => $c['new'], $changed) + ($rowsDiffer ? ['manuscript_people' => $computed['manuscript_people']] : []) + ['property' => 'scribe']]);
        });
        if ($rowsDiffer) {
            $changed['manuscript_people'] = ['old' => $current['manuscript_people'], 'new' => $computed['manuscript_people']];
        }

        // what is counted and indexed from these columns follows
        $people = array_merge(array_column($current['manuscript_people'], 'person_id'), array_column($computed['manuscript_people'], 'person_id'),
            [$current['scribe_id'] ?? null, $computed['scribe_id'] ?? null]);
        \App\Models\Person::recountMany($people);
        \App\Models\Manuscript::query()->whereKey($id)->get()->searchable();

        return $changed;
    }

    /**
     * The copy's scribe rows become the rows given, in their order. A row that stays (the same person, or the same
     * bare name) keeps its id and what the statements do not hold of it: its note, its label and the suggestion it
     * came from.
     */
    private function writeRows(int $copyId, array $rows): void
    {
        $existing = DB::table('manuscript_people')->where('manuscript_id', $copyId)->where('role', 'scribe')->orderBy('position')->orderBy('id')->get()->all();
        $key = fn ($personId, $name) => $personId !== null ? "p{$personId}" : 'n' . ($name ?? '');
        $kept = [];
        foreach ($rows as $position => $row) {
            $match = null;
            foreach ($existing as $i => $old) {
                if ($key($old->person_id, $old->name) === $key($row['person_id'], $row['name'])) {
                    $match = $old;
                    unset($existing[$i]);
                    break;
                }
            }
            $values = ['person_id' => $row['person_id'], 'name' => $row['name'], 'certainty' => $row['certainty'], 'hedge_raw' => $row['hedge_raw'],
                'position' => $position, 'updated_at' => now()];
            if ($match) {
                DB::table('manuscript_people')->where('id', $match->id)->update($values);
                $kept[] = $match->id;
            } else {
                $kept[] = DB::table('manuscript_people')->insertGetId($values + ['manuscript_id' => $copyId, 'role' => 'scribe', 'created_at' => now()]);
            }
        }
        DB::table('manuscript_people')->where('manuscript_id', $copyId)->where('role', 'scribe')->whereNotIn('id', $kept ?: [0])->delete();
    }

    private function personId(int $entityId): ?int
    {
        return Entity::query()->whereKey($entityId)->where('type', Entity::PERSON)->value('record_id');
    }

    private static function blank(?string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
