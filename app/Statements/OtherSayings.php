<?php

namespace App\Statements;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Person;
use App\Models\Property;
use App\Models\SourceEntry;
use App\Models\Statement;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The people a copy's scribe is by a saying that is not in effect, and the copies of such a person: they come on the
 * person's page and in the scribe search with the mark «قول دیگر» (the user's decision of 2 Dey 1405; step 14.924).
 *
 * The saying is what App\Statements\Sayings prints under the copy's scribe row: while no reviewer has decided, a
 * statement a source still says; after a decision, only what the reviewer kept as «قول دیگر». Nothing while the scribe
 * is not live.
 */
final class OtherSayings
{
    /** @return list<int> the people */
    public static function scribesOf(int $manuscriptId): array
    {
        if (! Registry::live('scribe')) {
            return [];
        }

        return self::rows()->where('subject.record_id', $manuscriptId)->distinct()->orderBy('named.record_id')
            ->pluck('named.record_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> the copies, by id */
    public static function copiesOf(Person|int $person): array
    {
        if (! Registry::live('scribe')) {
            return [];
        }

        return self::rows()->where('named.record_id', $person instanceof Person ? $person->id : $person)->distinct()->orderBy('subject.record_id')
            ->pluck('subject.record_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> every copy that has such a saying: what the search index must hold once the scribe is live */
    public static function copies(): array
    {
        return Registry::live('scribe') ? self::rows()->distinct()->pluck('subject.record_id')->map(fn ($id) => (int) $id)->all() : [];
    }

    private static function rows(): Builder
    {
        return DB::table('statements as s')
            ->join('entities as subject', fn ($j) => $j->on('subject.id', '=', 's.subject_entity_id')->where('subject.type', Entity::MANUSCRIPT))
            ->join('entities as named', fn ($j) => $j->on('named.id', '=', 's.value_entity_id')->where('named.type', Entity::PERSON))
            ->where('s.property_id', Property::byKey('scribe')->id)->whereNull('s.basis')
            ->whereIn('s.status', [Statement::STATUS_ALTERNATIVE, Statement::STATUS_CANDIDATE])
            ->whereExists(fn (Builder $q) => $q->from('attestations as a')->whereColumn('a.statement_id', 's.id')->whereNull('a.retracted_at')
                ->where('a.stance', '!=', Attestation::STANCE_DENIES)
                ->where(fn (Builder $w) => $w->where('s.status', Statement::STATUS_ALTERNATIVE)->orWhere('a.kind', Attestation::KIND_SOURCE))
                ->whereNotExists(fn (Builder $e) => $e->from('source_entries as e')->whereColumn('e.id', 'a.source_entry_id')
                    ->where('e.status', SourceEntry::STATUS_REJECTED)))
            ->where(fn (Builder $w) => $w->where('s.status', Statement::STATUS_ALTERNATIVE)
                ->orWhereNotExists(fn (Builder $q) => $q->from('statements as j')->whereColumn('j.subject_entity_id', 's.subject_entity_id')
                    ->whereColumn('j.property_id', 's.property_id')->where('j.basis', Effective::JUDGED)));
    }
}
