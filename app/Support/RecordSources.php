<?php

namespace App\Support;

use App\Models\Source;
use App\Models\SourceEntry;
use Illuminate\Support\Collection;

/**
 * A record's source entries as its page shows them (steps 13.2 and 13.4): all of them alike, in the order of their
 * sources' rank, so a library's own catalogue comes before the bibliographies and Fankha, compiled from the others,
 * last. The entry the record was made from (is_primary) is data only and stands above no other.
 */
class RecordSources
{
    /** The relations to load with a record's sourceEntries. */
    public const RELATIONS = ['sourceEntries.source.library', 'sourceEntries.sourceVolume', 'sourceEntries.sourceItem'];

    /** @param  Collection<int, SourceEntry>  $entries */
    public function __construct(public readonly Collection $entries)
    {
    }

    /** The entry the record was made from: its Fankha entry. */
    public function primary(): ?SourceEntry
    {
        return $this->entries->first(fn (SourceEntry $e) => $e->is_primary);
    }

    /**
     * The language of the record's descriptions (step 14.604): that of the source the record was made from, its Fankha
     * entry or, for a record of another catalogue, its entry there. A record without either is in the site's language.
     */
    public function language(): string
    {
        $entry = $this->primary() ?? $this->entries->first(fn (SourceEntry $e) => $e->source_id && $e->role === SourceEntry::ROLE_ENTRY && $e->origin === SourceEntry::ORIGIN_CATALOGUE);

        return $entry?->source?->language ?: config('locales.default');
    }

    /**
     * The record's places in the sources for the side card, in the order of their sources' rank: every entry of a
     * registered source but the bibliography's, not rejected. No entry stands above another but by its source's rank.
     */
    public function cards(): Collection
    {
        // one card for one printed entry, though two rows tie the record to it (step 14.438): a reviewed one if any
        return $this->ranked($this->shown()->filter(fn (SourceEntry $e) => $e->source_id))
            ->sortBy(fn (SourceEntry $e) => $e->status === SourceEntry::STATUS_UNVERIFIED)
            ->unique(fn (SourceEntry $e) => $e->source_item_id ? $e->source_item_id . '|' . $e->role : 'e' . $e->id)
            ->sortKeys()->values();
    }

    /**
     * The cards with the places of one source and volume together (step 14.42): two pages of a volume a copy is
     * cited at, «ف: 1 - 566 و 743», are one heading, «…، ج ۱، ص ۵۶۶ و ۷۴۳», each page with its own image.
     *
     * @return Collection<int, array{label: ?string, entries: Collection<int, SourceEntry>}>
     */
    public function cardGroups(): Collection
    {
        return $this->cards()->groupBy(fn (SourceEntry $e) => $e->source_id . '|' . $e->sourceLabel() . '|' . $e->volumeNumber(), true)
            ->map(fn (Collection $entries) => ['label' => $entries->count() > 1 ? SourceEntry::groupLabel($entries) : null, 'entries' => $entries->values()])
            ->values();
    }

    /**
     * Whether the reader sees the record in a source every reader sees (steps 14.376 and 14.426): a card of such a
     * source with a page image, the text of its page, or its printed entry. A source shown only as a fallback (Fankha,
     * compiled from those sources) is then left out of the page, but for its audience (SourceVisibility). A bare
     * citation of a catalogue volume, with nothing to see, keeps Fankha in view; so does a mention («یاد شده ذیل»),
     * which does not describe the record.
     */
    public function seesFirstHand(): bool
    {
        return $this->cards()->contains(fn (SourceEntry $e) => SourceVisibility::isOpen($e->source) && ! $e->isMention()
            && ($e->viewer() || $e->hasText() || $e->pageTextUrl() || $e->textPageUrl()));
    }

    /** The texts printed at those places, in the same order. */
    public function texts(): Collection
    {
        return $this->ranked($this->shown()->filter(fn (SourceEntry $e) => $e->hasText()));
    }

    /** The work's bibliography (مآخذ کتاب‌شناسی) as Fankha gives it, in its order. */
    public function bibliography(): Collection
    {
        return $this->entries->filter(fn (SourceEntry $e) => $e->role === SourceEntry::ROLE_CITATION)->sortBy('sort_order')->values();
    }

    /**
     * Whether a line of the bibliography says nothing the cards do not: it is source names and citations, with at most
     * a note (BibliographyLinks::note), and every place it cites is in the printed entry of a card the page shows (an
     * entry, or a mention «یاد شده در …»). The page then leaves the line out but in suggestion mode, and shows its note
     * under the card (notesFor); the entry stays as Fankha's words.
     */
    public function isCovered(SourceEntry $citation): bool
    {
        $places = $this->places($citation);
        if (! $places || BibliographyLinks::note((string) $citation->citation_text) === null) {
            return false;
        }
        $items = $this->cards()->filter(fn (SourceEntry $e) => $e->sourceItem);

        return collect($places)->every(fn ($p) => $items->contains(fn (SourceEntry $e) => $this->holds($e, $p)));
    }

    /**
     * The notes of the covered bibliography lines that cite a place in this card's entry: «با انتساب به قوام الدین یوسف
     * فرزند حسن» of «فهرستواره منزوی 663/6 با انتساب به …» under the card of that entry.
     *
     * @return list<string>
     */
    public function notesFor(SourceEntry $card): array
    {
        if (! $card->sourceItem) {
            return [];
        }

        return $this->bibliography()->filter(fn (SourceEntry $c) => $this->isCovered($c)
            && collect($this->places($c))->contains(fn ($p) => $this->holds($card, $p)))
            ->map(fn (SourceEntry $c) => BibliographyLinks::note((string) $c->citation_text))->filter()->unique()->values()->all();
    }

    /** @return list<array{source_id: int, volume: int, page: int}> */
    private function places(SourceEntry $citation): array
    {
        return $citation->locations ?? ($citation->source_id ? [['source_id' => $citation->source_id, 'volume' => $citation->volume_number, 'page' => $citation->page_start]] : []);
    }

    /** Whether the card's printed entry holds the cited place. */
    private function holds(SourceEntry $card, array $place): bool
    {
        return (int) $card->source_id === (int) $place['source_id'] && (int) $card->volumeNumber() === (int) $place['volume']
            && $place['page'] >= $card->sourceItem->page_start && $place['page'] <= ($card->sourceItem->page_end ?? $card->sourceItem->page_start);
    }

    private function shown(): Collection
    {
        return $this->entries->filter(fn (SourceEntry $e) => $e->role !== SourceEntry::ROLE_CITATION && $e->status !== SourceEntry::STATUS_REJECTED);
    }

    private function ranked(Collection $entries): Collection
    {
        // within a rank, a page seen in the source before one known only from a union catalogue's citation of it
        return $entries->sortBy(fn (SourceEntry $e) => [$e->source?->rank ?? Source::KIND_RANKS[Source::KIND_OTHER], in_array($e->origin, SourceEntry::CITED_ORIGINS, true),
            $e->source_id, $e->volumeNumber() ?? 0, $e->page_start ?? 0, $e->id])->values();
    }
}
