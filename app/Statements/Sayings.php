<?php

namespace App\Statements;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Manuscript;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\Property;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a record's page says under one of its rows: the sources of the value in effect, and the other sayings of its
 * sources (backlog item 206, step 14.919; docs/plans/statement-model-phase1a.md, step 8, sections الف, د and ه‍).
 *
 *   - The source stands under the value. A second-hand source (a union catalogue: Fankha, Dena) that says what a
 *     first-hand one says is neither written nor counted.
 *   - Where a union catalogue alone says it and cites a catalogue of the library that the site has not read for this
 *     row, the source is that catalogue, «به نقل» the union catalogue: we read the latter, not the former.
 *   - Another saying is a statement not in effect that a source still says, while no reviewer has decided; after a
 *     decision, only one the reviewer kept as «قول دیگر». A rejected one is not shown.
 *
 * Nothing while the property is not live: until then the row prints the record's columns, which the model does not
 * write, and a source printed under them could be the source of another value.
 */
final class Sayings
{
    /**
     * @return array{sources: list<array<string, mixed>>, others: list<array<string, mixed>>, judged: bool, independent: int}|null
     */
    public static function of(Model $record, string $property): ?array
    {
        if (! Registry::live($property)) {
            return null;
        }
        $entity = Entity::query()->where('type', Entity::typeOf($record))->where('record_id', $record->getKey())->first();
        if (! $entity) {
            return null;
        }
        $statements = Statement::query()->where('subject_entity_id', $entity->id)->where('property_id', Property::byKey($property)->id)
            ->where('status', '!=', Statement::STATUS_REJECTED)->orderBy('position')->orderBy('id')->get();
        if ($statements->isEmpty()) {
            return null;
        }
        $said = Attestation::query()->whereIn('statement_id', $statements->pluck('id'))->whereNull('retracted_at')
            ->where('stance', '!=', Attestation::STANCE_DENIES)->orderBy('id')->get();
        $entries = SourceEntry::query()->with(['source', 'sourceVolume', 'sourceItem'])
            ->where('citable_type', $record->getMorphClass())->where('citable_id', $record->getKey())
            ->where('status', '!=', SourceEntry::STATUS_REJECTED)->get()->keyBy('id');
        $said = $said->filter(fn (Attestation $a) => $a->source_entry_id === null || $entries->has($a->source_entry_id));
        // the catalogues a union catalogue cites for this record, which say nothing of this row themselves
        $speaking = $said->pluck('source_entry_id')->filter()->flip();
        $cited = $entries->filter(fn (SourceEntry $e) => in_array($e->origin, SourceEntry::CITED_ORIGINS, true) && ! $e->isSecondHand() && ! isset($speaking[$e->id]));

        $inEffect = $statements->filter(fn (Statement $s) => $s->basis !== null);
        $sources = self::sources($said->whereIn('statement_id', $inEffect->pluck('id')), $entries, $cited, $record);
        $people = self::people($statements);
        $judged = $inEffect->contains(fn (Statement $s) => $s->basis === Effective::JUDGED);
        $others = [];
        foreach ($statements->filter(fn (Statement $s) => $s->basis === null) as $statement) {
            $ofIt = $said->where('statement_id', $statement->id);
            $kept = $statement->status === Statement::STATUS_ALTERNATIVE;
            // a candidate no source says any more, or one only a user says, is not a saying of the page; nor, once a
            // reviewer has decided, what the decision left behind without keeping it as «قول دیگر» (the reading before
            // a correction stays in the record's history)
            if ($ofIt->isEmpty() || (! $kept && ($judged || $ofIt->where('kind', Attestation::KIND_SOURCE)->isEmpty()))) {
                continue;
            }
            $first = $ofIt->first();
            $others[] = [
                'absent' => $statement->value_key === ValueKey::ABSENT,
                'others' => $statement->value_key === ValueKey::OTHERS,
                'text' => $statement->value_text ?? $first->value_text,
                'person' => $people[$statement->value_entity_id] ?? null,
                'hedge' => $first->hedge_raw,
                'kept' => $kept,
                'sources' => self::sources($ofIt, $entries, $cited, $record),
            ];
        }

        return [
            'sources' => $sources,
            'others' => $others,
            'judged' => $judged,
            'independent' => count(array_filter($sources, fn (array $s) => ! $s['second_hand'])),
        ];
    }

    /**
     * @param  Collection<int, Attestation>  $said  the standing attestations of the statements asked of
     * @param  Collection<int, SourceEntry>  $entries  the record's, by id
     * @param  Collection<int, SourceEntry>  $cited
     * @return list<array{label: string, url: ?string, via: ?string, second_hand: bool, primary: bool, wording: ?string}>
     */
    private static function sources(Collection $said, Collection $entries, Collection $cited, Model $record): array
    {
        $bySource = $said->where('kind', Attestation::KIND_SOURCE)->filter(fn (Attestation $a) => $a->source_entry_id !== null);
        $own = $bySource->pluck('source_entry_id')->unique()
            ->map(fn (int $id) => $entries[$id])->sortBy(fn (SourceEntry $e) => [$e->source?->rank ?? PHP_INT_MAX, $e->id])->values();
        $wordings = self::wordings($bySource);
        $firstHand = $own->reject(fn (SourceEntry $e) => $e->isSecondHand());
        $row = fn (SourceEntry $e) => ['wording' => isset($wordings[$e->id]) ? implode('، ', $wordings[$e->id]) : null] + self::row($e, $record);
        if ($firstHand->isNotEmpty()) {
            // a second-hand source that agrees is not listed (the user's decision of 29 Azar 1405), but one that words
            // the name otherwise than every first-hand source is: its wording has to be within the reader's reach
            $spoken = $firstHand->flatMap(fn (SourceEntry $e) => array_map(NameForm::key(...), $wordings[$e->id] ?? []))->flip();
            $otherwise = $own->filter(fn (SourceEntry $e) => $e->isSecondHand() && isset($wordings[$e->id])
                && array_filter($wordings[$e->id], fn (string $w) => ! isset($spoken[NameForm::key($w)])) !== []);

            return $firstHand->map($row)->concat($otherwise->map(fn (SourceEntry $e) => ['second_hand' => true] + $row($e)))->values()->all();
        }
        $union = $own->first();
        if (! $union) {
            return [];
        }
        // two entries of a union catalogue that word the name differently (two records of one copy that were merged)
        $worded = $own->filter(fn (SourceEntry $e) => isset($wordings[$e->id]))->map(fn (SourceEntry $e) => ['second_hand' => true] + $row($e));
        if ($record instanceof Manuscript && $cited->isNotEmpty()) {
            return $cited->values()->map(fn (SourceEntry $e) => ['via' => $union->shownSourceName(), 'second_hand' => true, 'wording' => null] + self::row($e, $record))
                ->concat($worded)->values()->all();
        }

        return $worded->isNotEmpty() ? $worded->values()->all() : [['second_hand' => true, 'wording' => null] + self::row($union, $record)];
    }

    /**
     * The wording of each source, where the sources of one statement do not word its value alike (step 14.955): what a
     * source wrote is kept with its attestation, and a reader has to be able to see it («محمد جعفر حاجی رمضان» and
     * «محمد جواد بن حاجی رمضان» for one scribe). A difference of spacing or of «ابن» and «بن» is none.
     *
     * @param  Collection<int, Attestation>  $bySource
     * @return array<int, list<string>> by source entry
     */
    private static function wordings(Collection $bySource): array
    {
        $wordings = [];
        foreach ($bySource->filter(fn (Attestation $a) => filled($a->value_text))->groupBy('statement_id') as $ofOne) {
            if ($ofOne->map(fn (Attestation $a) => NameForm::key((string) $a->value_text))->unique()->count() < 2) {
                continue;
            }
            foreach ($ofOne as $attestation) {
                $wordings[$attestation->source_entry_id][] = (string) $attestation->value_text;
            }
        }

        return array_map(fn (array $list) => array_values(array_unique($list)), $wordings);
    }

    /** @return array{label: string, url: ?string, via: ?string, second_hand: bool, primary: bool} */
    private static function row(SourceEntry $entry, Model $record): array
    {
        return ['label' => $entry->cardLabel($record), 'url' => $entry->pageTextUrl() ?? $entry->textPageUrl() ?? $entry->recordUrl(),
            'via' => null, 'second_hand' => false, 'primary' => (bool) $entry->is_primary];
    }

    /**
     * @param  Collection<int, Statement>  $statements
     * @return array<int, int> the person's id by the entity a statement names
     */
    private static function people(Collection $statements): array
    {
        $ids = $statements->pluck('value_entity_id')->filter()->unique();

        return $ids->isEmpty() ? [] : DB::table('entities')->where('type', Entity::PERSON)->whereIn('id', $ids)->pluck('record_id', 'id')->all();
    }
}
