<?php

namespace App\Statements\Readers;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Statements\Value;
use Illuminate\Support\Facades\DB;

/**
 * What a copy's own columns say of its scribe today, as drafts of attestations (backlog item 206, step 14.802;
 * docs/plans/statement-model-phase2.md, step 1). It reads `manuscripts.is_bika`, `scribe_id`, `scribe_name` with its
 * doubt, and the `manuscript_people` rows of the role «scribe», and writes nothing.
 *
 * The speaker is the entry the record was made from: its first entry (Fankha's), or the one catalogue entry of a copy
 * that came from a library's catalogue. The method is `record`: read from today's columns, not from the source's text.
 *
 * A scribe the source named as the work's author («کاتب = مؤلف») is kept as the person he is (the user's decision,
 * 29 Azar 1405), with the qualifier `named_as` on the attestation.
 */
final class ScribeRecord
{
    public const METHOD = 'record';

    /** The record says «no scribe is named» and names one. */
    public const BIKA_AND_SCRIBE = 'bika_and_scribe';

    /** Two scribes' rows hold one position. */
    public const SHARED_POSITION = 'shared_position';

    /** The first scribe's row is not the person of `scribe_id`. */
    public const FIRST_ROW_DIFFERS = 'first_row_differs';

    /** `scribe_id` is set and the copy has no scribes' row. */
    public const PERSON_WITHOUT_ROW = 'person_without_row';

    /** A bare name that is a role, not a name: «مؤلف», «به خط مؤلف», «مترجم». */
    public const ROLE_WORD = 'role_word';

    /** A bare name that points at someone through a role: «پسر مؤلف». */
    public const KIN_OF_ROLE = 'kin_of_role';

    /** A bare name that says nothing: «نامشخص». */
    public const NOT_A_NAME = 'not_a_name';

    /** One bare name that reads as two («الف و ب») and has not been split into rows. */
    public const MAYBE_SEVERAL = 'maybe_several';

    /** Marked as the author's own hand, and the scribe is someone else than the work's author. */
    public const AUTOGRAPH_OTHER_SCRIBE = 'autograph_other_scribe';

    /** Marked as the author's own hand, and no scribe is recorded. */
    public const AUTOGRAPH_NO_SCRIBE = 'autograph_no_scribe';

    /** «No scribe named», and scribes' rows that a merged record brought: the rows are not read as this record's saying. */
    public const MERGED_ROWS = 'merged_rows';

    /** The first scribe's row holds a doubt that the record's own columns do not. */
    public const DOUBT_ONLY_ON_ROW = 'doubt_only_on_row';

    /** A reviewer changed the scribe: the drafts are what the record held before. */
    public const DECIDED = 'decided';

    /**
     * What a source writes after the names for scribes it does not name: «و دیگران», «و غیره», «و چند کاتب دیگر», «و
     * برادرش», «با دو پسرش» (step 14.842). The «و» stands alone: the one that ends «دو» or a name is not it. A word of doubt may stand before it: «و احتمالاً دیگران».
     */
    private const OTHERS = '(?:دیگران|غیره|غیر ?هما?|غیرهم|جز او|دیگری|\\.{2,}|…|چند (?:نفر|تن|کاتب) دیگر|(?:بقیه )?(?:از )?کاتب(?:ی|ان|انی)? دیگر|کس(?:ی|ان|انی) دیگر'
        . '|(?:برادر|پسر|فرزند|فرزندان|پدر|شاگرد|شاگردان)(?:ش|شان| وی| او))';

    private const ROLES = 'م[ؤو]لف|مصنف|مترجم|ناظم|شارح|محشی|جامع|گردآورنده|مصحح';

    /**
     * @param  iterable<int>  $ids  manuscripts
     * @return array<int, array{entry_id: ?int, drafts: list<array{stance: string, name: ?string, person_id: ?int, order: ?int, raw_text: ?string, certainty: ?string, hedge_raw: ?string, named_as: ?string}>, flags: list<string>}>
     */
    public function many(iterable $ids, bool $asFirstSaid = true): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->all();
        // where a reviewer changed the scribe, the entry said what the record held before (ScribeDecisions)
        $before = $asFirstSaid ? ScribeDecisions::of($ids) : [];
        $copies = DB::table('manuscripts')->join('works', 'works.id', '=', 'manuscripts.work_id')->whereIn('manuscripts.id', $ids)
            ->get(['manuscripts.id', 'is_bika', 'scribe_id', 'scribe_name', 'scribe_certainty', 'scribe_hedge_raw', 'is_autograph', 'works.author_id'])
            ->keyBy('id');
        $rows = DB::table('manuscript_people')->whereIn('manuscript_id', $ids)->where('role', ManuscriptPerson::SCRIBE)
            ->orderBy('position')->orderBy('id')->get(['manuscript_id', 'person_id', 'name', 'certainty', 'hedge_raw', 'position'])
            ->groupBy('manuscript_id');
        $names = DB::table('people')->whereIn('id', $rows->flatten(1)->pluck('person_id')->merge($copies->pluck('scribe_id'))->filter()->unique())
            ->pluck('name', 'id');
        foreach ($before as $one) {
            if (($one['before']['scribe_id'] ?? null) && ! isset($names[$one['before']['scribe_id']])) {
                $names[$one['before']['scribe_id']] = DB::table('people')->where('id', $one['before']['scribe_id'])->value('name');
            }
        }
        $entries = [];
        foreach (DB::table('source_entries')->where('citable_type', Manuscript::class)->whereIn('citable_id', $ids)
            ->where(fn ($q) => $q->where('is_primary', 1)->orWhere('origin', SourceEntry::ORIGIN_CATALOGUE))
            ->orderByDesc('is_primary')->orderBy('id')->get(['id', 'citable_id']) as $entry) {
            $entries[$entry->citable_id] ??= $entry->id;
        }

        $read = [];
        foreach ($ids as $id) {
            if ($copy = $copies->get($id)) {
                if (isset($before[$id])) {
                    foreach ($before[$id]['before'] as $column => $value) {
                        $copy->{$column} = $value;
                    }
                    // a person who has since been merged away or deleted: the name is what is left of what the entry said
                    if ($copy->scribe_id && empty($names[$copy->scribe_id])) {
                        $copy->scribe_id = null;
                    }
                    // the scribes' rows are of today: before the decision the record's columns were all there is to go by
                    $read[$id] = ['entry_id' => $entries[$id] ?? null] + $this->one($copy, [], $names, decided: true);
                    $read[$id]['flags'][] = self::DECIDED;

                    continue;
                }
                $read[$id] = ['entry_id' => $entries[$id] ?? null] + $this->one($copy, $rows->get($id, collect())->values()->all(), $names);
            }
        }

        return $read;
    }

    /** @return array{entry_id: ?int, drafts: list<array<string, mixed>>, flags: list<string>} */
    public function of(int $id): array
    {
        return $this->many([$id])[$id] ?? ['entry_id' => null, 'drafts' => [], 'flags' => []];
    }

    /**
     * A draft as the gateway takes it: `(new Gateway)->attest(...$reader->arguments($draft, $read, $copyId))`.
     *
     * @param  array<string, mixed>  $draft
     * @param  array{entry_id: ?int}  $read
     * @return array<string, mixed>
     */
    public function arguments(array $draft, array $read, int $copy): array
    {
        $entry = $read['entry_id'] ? SourceEntry::query()->find($read['entry_id']) : null;
        $person = $draft['person_id'] ? Person::query()->find($draft['person_id']) : null;

        return [
            'property' => 'scribe',
            'kind' => Attestation::KIND_SOURCE,
            'method' => $draft['method'] ?? self::METHOD,
            'stance' => $draft['stance'],
            'value' => $draft['stance'] === Attestation::STANCE_ABSENT ? null
                : (! empty($draft['others']) ? Value::others() : Value::name((string) $draft['name'], $person ? Entity::for($person)->id : null)),
            'qualifiers' => array_filter([
                'order' => $draft['order'] ? ['value_number' => $draft['order']] : null,
                'named_as' => $draft['named_as'] ? ['value_term' => $draft['named_as']] : null,
            ]),
            'more' => array_filter(['raw_text' => $draft['raw_text'], 'certainty' => $draft['certainty'], 'hedge_raw' => $draft['hedge_raw'],
                'reader' => $draft['reader'] ?? null])
                // a copy with no entry of its own (eight of them) speaks for itself
                + ($entry ? [] : ['citation_raw' => 'record']),
        ] + ($entry ? ['entry' => $entry] : ['subject' => Entity::for(Manuscript::query()->findOrFail($copy))]);
    }

    /**
     * @param  list<object>  $rows
     * @param  \Illuminate\Support\Collection<int, string>  $names
     * @return array{drafts: list<array<string, mixed>>, flags: list<string>}
     */
    private function one(object $copy, array $rows, $names, bool $decided = false): array
    {
        $drafts = [];
        $flags = [];
        $wording = self::blank($copy->scribe_name);
        // «شیخ آقا بزرگ و دیگران»: the name is what stands before, and the others are said beside it
        [$named, $others, $doubt] = self::splitOthers($wording);

        if ($copy->is_bika) {
            $drafts[] = self::draft(Attestation::STANCE_ABSENT);
        }
        // a record that says «no scribe is named» and names none in its own columns holds scribes' rows only from a
        // record merged into it (RecordMerger adds them): they are that record's entry's saying, not this one's
        if ($copy->is_bika && ! $copy->scribe_id && $wording === null && $rows !== []) {
            $rows = [];
            $flags[] = self::MERGED_ROWS;
        }
        foreach ($rows as $i => $row) {
            // the first scribe's row is kept by the record's columns: his name as the source wrote it and his doubt
            $first = $i === 0 && $row->person_id !== null && $row->person_id === $copy->scribe_id;
            $drafts[] = self::draft(Attestation::STANCE_ASSERTS,
                name: self::blank($row->name) ?? ($first ? $named : null) ?? ($row->person_id ? $names[$row->person_id] ?? null : null),
                person: $row->person_id,
                order: $i + 1,
                wording: $wording,
                certainty: self::blank($row->certainty) ?? ($first ? self::blank($copy->scribe_certainty) : null),
                hedge: self::blank($row->hedge_raw) ?? ($first ? self::blank($copy->scribe_hedge_raw) : null),
            );
        }
        if ($rows === [] && ($wording !== null || $copy->scribe_id)) {
            $drafts[] = self::draft(Attestation::STANCE_ASSERTS, name: $named ?? $names[$copy->scribe_id] ?? null, person: $copy->scribe_id,
                wording: $wording, certainty: self::blank($copy->scribe_certainty), hedge: self::blank($copy->scribe_hedge_raw));
            if ($copy->scribe_id && ! $decided) {
                $flags[] = self::PERSON_WITHOUT_ROW;
            }
        }

        // a word for «not known» in the place of the name is flagged for the reviewer and not attested
        foreach ($drafts as $i => $draft) {
            if ($draft['stance'] === Attestation::STANCE_ASSERTS && $draft['person_id'] === null && self::saysNothing($draft['name'])) {
                $flags[] = self::NOT_A_NAME;
                unset($drafts[$i]);
            }
        }
        $drafts = array_values($drafts);

        $said = array_values(array_filter($drafts, fn (array $d) => $d['stance'] === Attestation::STANCE_ASSERTS));
        if ($others && $said !== []) {
            $drafts[] = self::others($wording, $doubt);
        }
        if ($copy->is_bika && $said !== []) {
            $flags[] = self::BIKA_AND_SCRIBE;
        }
        if (count($rows) !== count(array_unique(array_map(fn ($r) => (int) $r->position, $rows)))) {
            $flags[] = self::SHARED_POSITION;
        }
        if ($rows !== [] && $rows[0]->person_id !== $copy->scribe_id) {
            $flags[] = self::FIRST_ROW_DIFFERS;
        }
        if ($rows !== [] && $rows[0]->person_id === $copy->scribe_id && $rows[0]->person_id !== null
            && (self::blank($rows[0]->certainty) ?? self::blank($rows[0]->hedge_raw)) !== null
            && (self::blank($copy->scribe_certainty) ?? self::blank($copy->scribe_hedge_raw)) === null) {
            $flags[] = self::DOUBT_ONLY_ON_ROW;
        }
        foreach ($said as $draft) {
            if ($draft['person_id'] === null && ($flag = self::wordFlag((string) $draft['name'], count($said)))) {
                $flags[] = $flag;
            }
        }
        if ($copy->is_autograph) {
            $flags = array_merge($flags, $this->asAuthor($drafts, $said, $copy->author_id));
        }

        return ['drafts' => $drafts, 'flags' => array_values(array_unique($flags))];
    }

    /**
     * The copy is marked as the author's own hand: the scribe who is the work's author was named as «the author».
     *
     * @param  list<array<string, mixed>>  $drafts  changed in place
     * @param  list<array<string, mixed>>  $said
     * @return list<string>
     */
    private function asAuthor(array &$drafts, array $said, ?int $author): array
    {
        if ($said === []) {
            return [self::AUTOGRAPH_NO_SCRIBE];
        }
        foreach ($drafts as &$draft) {
            if ($draft['stance'] === Attestation::STANCE_ASSERTS && $author !== null && $draft['person_id'] === $author) {
                $draft['named_as'] = 'author';

                return [];
            }
        }
        unset($draft);
        // a bare «مؤلف» of a work with no author's record is still the author
        foreach ($drafts as &$draft) {
            if ($draft['person_id'] === null && preg_match('/^(?:به )?(?:خط )?(?:م[ؤو]لف|مصنف)$/u', trim((string) $draft['name']))) {
                $draft['named_as'] = 'author';

                return [];
            }
        }

        return [self::AUTOGRAPH_OTHER_SCRIBE];
    }

    /**
     * «نامشخص», «نامعلوم»: the source did not know the scribe. It is no name and no «the copy names no scribe» either,
     * so nothing is attested of it (the user's decision of 6 Dey 1405, step 14.851).
     */
    public static function saysNothing(?string $name): bool
    {
        return (bool) preg_match('/^(?:نامشخص|نامعلوم|ناشناس|ناشناخته|مجهول|نامعین|\?|؟|-|—)$/u', trim(preg_replace('/\s+/u', ' ', str_replace("\u{200C}", ' ', (string) $name))));
    }

    private static function wordFlag(string $name, int $said): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', str_replace("\u{200C}", ' ', $name)));

        return match (true) {
            (bool) preg_match('/^(?:به )?(?:خط )?(?:' . self::ROLES . ')(?: کتاب| رساله| اثر)?$/u', $name) => self::ROLE_WORD,
            (bool) preg_match('/^(?:پسر|فرزند|نواده|نوه|برادر|پدر|شاگرد|داماد|سبط)\S* (?:' . self::ROLES . ')$/u', $name) => self::KIN_OF_ROLE,
            self::saysNothing($name) => self::NOT_A_NAME,
            $said === 1 && (bool) preg_match('/\S{2,} \S.* و \S{2,} \S/u', $name) && ! preg_match('/معروف|مشهور|شهیر|ملقب|متخلص|مدعو/u', $name) => self::MAYBE_SEVERAL,
            default => null,
        };
    }

    /**
     * A scribe's wording without the words for those it does not name, whether it had them, and the word of doubt on them.
     *
     * @return array{0: ?string, 1: bool, 2: ?string}
     */
    public static function splitOthers(?string $wording): array
    {
        if ($wording === null || ! preg_match('/^(.*?\S)(?:\s*[،,]\s*|\s+)(?:و|با(?: مساعدت| کمک| همکاری)?)\s+(?:(' . \App\Support\Certainty::NAME_WORDS . ')\s+)?(?:دو |سه |چند )?' . self::OTHERS . '\s*[.]?$/us',
            trim(str_replace("\u{200C}", ' ', $wording)), $m)) {
            return [$wording, false, null];
        }
        // nothing is left to name: «و دیگران» alone names no one, and the wording stays as it is
        $name = trim(preg_replace('/[\s،,]+$/u', '', $m[1]));

        return $name === '' ? [$wording, false, null] : [$name, true, ($m[2] ?? '') !== '' ? $m[2] : null];
    }

    /** The draft of «and others, not named». */
    public static function others(?string $wording, ?string $doubt = null): array
    {
        return ['others' => true] + self::draft(Attestation::STANCE_ASSERTS, wording: $wording,
            certainty: $doubt ? \App\Support\Certainty::of($doubt) : null, hedge: $doubt);
    }

    /** @return array{stance: string, name: ?string, person_id: ?int, order: ?int, raw_text: ?string, certainty: ?string, hedge_raw: ?string, named_as: ?string} */
    public static function draft(string $stance, ?string $name = null, ?int $person = null, ?int $order = null, ?string $wording = null,
        ?string $certainty = null, ?string $hedge = null): array
    {
        return ['stance' => $stance, 'name' => $name, 'person_id' => $person, 'order' => $order, 'raw_text' => $wording,
            'certainty' => $certainty, 'hedge_raw' => $hedge, 'named_as' => null];
    }

    private static function blank(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : $value;
    }
}
