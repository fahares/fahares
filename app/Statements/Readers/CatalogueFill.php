<?php

namespace App\Statements\Readers;

use App\Console\Commands\ReadCopyLinesCommand;
use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Manuscript;
use App\Models\Property;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Sources\FirstHand\CopyLine;
use App\Statements\Gateway;
use App\Statements\Refused;
use Illuminate\Support\Facades\DB;

/**
 * What a library's own catalogue says of the scribe of its copies, read again from the catalogue's line
 * (`source_entries.copy_text`) with the catalogue's reader (backlog item 206, step 14.804; the user's decision of 30
 * Azar 1405). `confirmed_fields` only says that the catalogue agreed with the record on the day it was read, and a
 * claim only what differed: neither is used. Every entry with a line is read, and its attestations of the method
 * `rule` by this reader are brought in step with the reading, as RecordFill does for the records' columns.
 *
 * «مؤلف» for the scribe is the work's author, the person, named as the author (the user's decision of 29 Azar 1405);
 * a name is a bare name: the catalogue links it to nobody.
 */
final class CatalogueFill
{
    public const METHOD = 'rule';

    public function __construct(private readonly Gateway $gateway = new Gateway(), private readonly ScribeRecord $arguments = new ScribeRecord())
    {
    }

    /**
     * @param  iterable<int>  $entryIds  entries of the source
     * @return array{entries: int, said: int, kept: int, added: int, retracted: int, refused: array<int, string>}
     */
    public function scribes(Source $source, string $reader, iterable $entryIds, bool $dry = false): array
    {
        $tally = ['entries' => 0, 'said' => 0, 'kept' => 0, 'added' => 0, 'retracted' => 0, 'refused' => []];
        $class = ReadCopyLinesCommand::READERS[$reader];
        $read = new $class();
        $entries = DB::table('source_entries')->where('source_id', $source->id)->where('citable_type', Manuscript::class)
            ->where('status', '!=', SourceEntry::STATUS_REJECTED)->whereIn('id', collect($entryIds)->all())->whereNotNull('copy_text')
            ->where('copy_text', '!=', '')->orderBy('id')->get(['id', 'citable_id', 'copy_text']);
        $authors = DB::table('manuscripts')->join('works', 'works.id', '=', 'manuscripts.work_id')
            ->whereIn('manuscripts.id', $entries->pluck('citable_id'))->pluck('works.author_id', 'manuscripts.id');
        $people = DB::table('entities')->where('type', Entity::PERSON)->whereIn('record_id', $authors->filter()->unique())->pluck('id', 'record_id');
        $standing = $this->standing($entries->pluck('id')->all(), $reader);

        foreach ($entries as $entry) {
            $tally['entries']++;
            $drafts = $this->drafts($read->read((string) $entry->copy_text), $authors[$entry->citable_id] ?? null, $reader);
            $tally['said'] += $drafts === [] ? 0 : 1;
            $left = $standing[$entry->id] ?? [];
            $new = [];
            foreach ($drafts as $draft) {
                $found = array_search(RecordFill::ofDraft($draft, $people), $left, true);
                if ($found === false) {
                    $new[] = $draft;
                } else {
                    unset($left[$found]);
                    $tally['kept']++;
                }
            }
            if ($dry || ($left === [] && $new === [])) {
                $tally['added'] += count($new);
                $tally['retracted'] += count($left);

                continue;
            }
            try {
                DB::transaction(function () use ($left, $new, $entry) {
                    foreach (Attestation::query()->whereIn('id', array_keys($left))->get() as $attestation) {
                        $this->gateway->retract($attestation);
                    }
                    foreach ($new as $draft) {
                        $this->gateway->attest(...$this->arguments->arguments($draft, ['entry_id' => $entry->id], $entry->citable_id));
                    }
                });
                $tally['added'] += count($new);
                $tally['retracted'] += count($left);
            } catch (Refused $e) {
                $tally['refused'][$entry->id] = $e->getMessage();
            }
        }

        return $tally;
    }

    /** @return list<array<string, mixed>> */
    private function drafts(CopyLine $line, ?int $author, string $reader): array
    {
        $draft = null;
        if ($line->has('autograph')) {
            $word = (string) $line->raw['autograph'];
            $isAuthor = (bool) preg_match('/م[ؤو]لف|مصنف/u', $word);
            $draft = ScribeRecord::draft(Attestation::STANCE_ASSERTS, name: $word, person: $isAuthor ? $author : null, wording: $word);
            $draft['named_as'] = $isAuthor ? 'author' : 'translator';
        } elseif ($line->has('scribe')) {
            // a word of doubt that opens the name is the scribe's certainty, not part of the name (as the record's own column is kept)
            // the catalogue may write the word in brackets: «(شاید) محمد بن …»
            $said = trim((string) $line->values['scribe']);
            [$name, $hedge] = \App\Support\Certainty::splitName(preg_replace('/^\(([^()]{2,15})\)\s*/u', '$1 ', $said));
            if (! $hedge) {
                $name = $said;
            }
            $draft = ScribeRecord::draft(Attestation::STANCE_ASSERTS, name: $name, wording: (string) $line->raw['scribe'],
                certainty: $hedge ? \App\Support\Certainty::of($hedge) : null, hedge: $hedge ?: null);
        } elseif ($line->has('bika')) {
            $draft = ScribeRecord::draft(Attestation::STANCE_ABSENT, wording: (string) $line->raw['bika']);
        }

        return $draft === null ? [] : [$draft + ['method' => self::METHOD, 'reader' => $reader]];
    }

    /**
     * @param  list<int>  $entryIds
     * @return array<int, array<int, string>>  by entry and then attestation id, the signature
     */
    private function standing(array $entryIds, string $reader): array
    {
        $rows = DB::table('attestations')->where('property_id', Property::byKey('scribe')->id)->where('method', self::METHOD)->where('reader', $reader)
            ->whereNull('retracted_at')->whereIn('source_entry_id', $entryIds)
            ->get(['id', 'source_entry_id', 'stance', 'value_entity_id', 'value_text', 'raw_text', 'certainty', 'hedge_raw']);
        $named = $rows->isEmpty() ? collect() : DB::table('attestation_qualifiers')->whereIn('attestation_id', $rows->pluck('id'))
            ->where('qualifier', 'named_as')->pluck('value_term', 'attestation_id');
        $standing = [];
        foreach ($rows as $row) {
            $standing[$row->source_entry_id][$row->id] = RecordFill::signature($row->stance, $row->value_entity_id, $row->value_text, $row->raw_text,
                $row->certainty, $row->hedge_raw, null, $named[$row->id] ?? null, true);
        }

        return $standing;
    }
}
