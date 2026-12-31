<?php

namespace App\Statements;

use App\Models\Attestation;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Statement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The statements of one entity and property that are in effect: what its page and its columns show (backlog item 206,
 * step 14.796; docs/plans/statement-model.md, section 6).
 *
 *   - What a reviewer accepted, if anything was: `judged`.
 *   - Otherwise what the first of the record's sources says: `source`. The sources stand in the order of the record's
 *     page (RecordSources): by the rank of the source, so a library's own catalogue, written by one who saw the copy,
 *     comes before Fankha and Dena, compiled from the others; and a page seen before one known from a citation. The
 *     entry the record was made from stands above no other (the user's decision, 29 Azar 1405). An entry tied to
 *     the record by an automatic match that no reviewer has confirmed comes after all the others: what it says is
 *     no surer than that it is about this record. One of a link that was rejected says nothing here. One source's saying
 *     is taken whole: its two scribes, not one of its and one of another's. A user's attestation is never in effect
 *     before a reviewer decides.
 *
 * A value in effect without a decision may change when a source is added; a decided one does not.
 */
final class Effective
{
    public const JUDGED = 'judged';

    public const SOURCE = 'source';

    /**
     * @param  Collection<int, Statement>  $statements  of one entity and one property, with their status
     * @param  Collection<int, Attestation>|null  $attestations  the entity's, where the caller has read them already
     * @param  Collection<int, mixed>|null  $order  the «order» qualifier by attestation id, with them
     * @return list<array{statement: Statement, attestation: ?Attestation, basis: string}> in the order they are shown
     */
    public static function among(Collection $statements, ?Collection $attestations = null, ?Collection $order = null): array
    {
        $ids = $statements->pluck('id')->flip();
        $attestations = ($attestations ?? Attestation::query()->whereIn('statement_id', $ids->keys())->orderBy('id')->get())
            ->filter(fn (Attestation $a) => isset($ids[$a->statement_id]) && $a->retracted_at === null && $a->stance !== Attestation::STANCE_DENIES);
        $entries = $attestations->pluck('source_entry_id')->filter()->unique();
        $entries = $entries->isEmpty() ? collect() : SourceEntry::query()->with('source')->whereIn('id', $entries)->get()->keyBy('id');
        // a link a reviewer rejected says nothing of this record
        $attestations = $attestations->reject(fn (Attestation $a) => $entries->get($a->source_entry_id)?->status === SourceEntry::STATUS_REJECTED);
        $ranks = self::ranks($attestations, $entries);
        $attestations = $attestations->sortBy(fn (Attestation $a) => $ranks[$a->id])->values();
        $order ??= DB::table('attestation_qualifiers')->whereIn('attestation_id', $attestations->pluck('id'))
            ->where('qualifier', 'order')->pluck('value_number', 'attestation_id');

        $accepted = $statements->where('status', Statement::STATUS_ACCEPTED);
        if ($accepted->isNotEmpty()) {
            // the wording of an accepted value is the reviewer's or the user's own, the latest, where they wrote one: a
            // decision may keep the person and change how the name is written
            $chosen = $accepted->map(fn (Statement $s) => ['statement' => $s, 'basis' => self::JUDGED,
                'attestation' => $attestations->where('statement_id', $s->id)->where('kind', '!=', Attestation::KIND_SOURCE)->sortByDesc('id')->first()
                    ?? $attestations->firstWhere('statement_id', $s->id)]);
        } else {
            $candidates = $statements->where('status', Statement::STATUS_CANDIDATE)->keyBy('id');
            $said = $attestations->filter(fn (Attestation $a) => $a->kind === Attestation::KIND_SOURCE && $candidates->has($a->statement_id));
            $first = self::linkKept($said, $candidates) ?? $said->first();
            // every attestation of the first source: of its entry, or that one attestation where it has no entry
            $chosen = $said->filter(fn (Attestation $a) => $first->source_entry_id ? $a->source_entry_id === $first->source_entry_id : $a->id === $first->id)
                ->unique('statement_id')
                ->map(fn (Attestation $a) => ['statement' => $candidates[$a->statement_id], 'basis' => self::SOURCE, 'attestation' => $a]);
        }

        return $chosen->sortBy(fn (array $row) => [
            // «none» after the names, the preferred one first, then the order its source gave
            $row['statement']->value_key === ValueKey::ABSENT,
            $row['statement']->value_key === ValueKey::OTHERS,
            ! $row['statement']->preferred,
            (float) ($order[$row['attestation']?->id] ?? PHP_INT_MAX),
            $row['attestation']?->id ?? PHP_INT_MAX,
            $row['statement']->id,
        ])->values()->all();
    }

    /**
     * The first source names one man with no person of the table, and a later source names a person in a wording a few
     * letters from it (NameForm::near): the two are not folded, since a reviewer says which is right, and until then
     * the later source's saying stays in effect, so the person is not lost to a misread letter (the user's decision of
     * 8 Dey 1405, step 14.911).
     *
     * @param  Collection<int, Attestation>  $said  the sources' attestations of the candidates, first source first
     * @param  Collection<int, Statement>  $candidates  by id
     */
    private static function linkKept(Collection $said, Collection $candidates): ?Attestation
    {
        $first = $said->first();
        if (! $first || $first->source_entry_id === null) {
            return null;
        }
        $own = $said->where('source_entry_id', $first->source_entry_id)->unique('statement_id');
        $bare = $candidates[$first->statement_id];
        if ($own->count() !== 1 || $bare->value_entity_id !== null || ! str_starts_with((string) $bare->value_key, 'n:')) {
            return null;
        }

        return $said->first(fn (Attestation $a) => $a->source_entry_id !== $first->source_entry_id
            && $candidates[$a->statement_id]->value_entity_id !== null
            && NameForm::near((string) $first->value_text, (string) $a->value_text));
    }

    /**
     * @param  Collection<int, Attestation>  $attestations
     * @param  Collection<int, SourceEntry>  $entries  by id
     * @return array<int, list<int|bool>> a sort key by attestation id: sources before the rest, in the order of their entries
     */
    private static function ranks(Collection $attestations, Collection $entries): array
    {
        $ranks = [];
        foreach ($attestations as $a) {
            $entry = $entries[$a->source_entry_id] ?? null;
            $ranks[$a->id] = [
                $a->kind !== Attestation::KIND_SOURCE,
                $entry === null,
                $entry?->origin === SourceEntry::ORIGIN_MATCH && $entry->status !== SourceEntry::STATUS_VERIFIED,
                $entry?->source?->rank ?? Source::KIND_RANKS[Source::KIND_OTHER],
                in_array($entry?->origin, SourceEntry::CITED_ORIGINS, true),
                // among entries that rank alike (two of Fankha's after a merge), the one the record was made from
                $entry !== null && ! $entry->is_primary,
                $entry?->id ?? 0,
                $a->id,
            ];
        }

        return $ranks;
    }
}
