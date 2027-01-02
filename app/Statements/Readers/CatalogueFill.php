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
        $phrases = $this->phrases($entries->pluck('citable_id')->unique()->all());
        foreach ($phrases as $ofCopy) {
            foreach ($ofCopy as $phrase) {
                foreach ($phrase['people'] as $person) {
                    $people[$person['person']] = $person['entity'];
                }
            }
        }
        $standing = $this->standing($entries->pluck('id')->all(), $reader);

        foreach ($entries as $entry) {
            $tally['entries']++;
            $drafts = $this->drafts($read->read((string) $entry->copy_text), $authors[$entry->citable_id] ?? null, $reader);
            $drafts = self::bothScribes($drafts, $phrases[$entry->citable_id] ?? []);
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

    /**
     * The phrases under which another source of a copy names two scribes or more, each with its persons in their order
     * (step 14.986): Fankha took «صادق حسینی و محمد حسین حسینی» from the catalogue and its record names both men.
     *
     * @param  list<int>  $copies
     * @return array<int, list<array{phrase: string, people: list<array{person: int, entity: int, order: ?float}>}>> by copy
     */
    private function phrases(array $copies): array
    {
        $rows = DB::table('attestations as a')
            ->join('source_entries as subject', fn ($j) => $j->on('subject.id', '=', 'a.source_entry_id')->where('subject.citable_type', Manuscript::class))
            ->join('entities as named', fn ($j) => $j->on('named.id', '=', 'a.value_entity_id')->where('named.type', Entity::PERSON))
            ->leftJoin('attestation_qualifiers as q', fn ($j) => $j->on('q.attestation_id', '=', 'a.id')->where('q.qualifier', 'order'))
            ->whereIn('subject.citable_id', $copies)->where('a.property_id', \App\Models\Property::byKey('scribe')->id)
            ->whereNull('a.retracted_at')->where('a.method', '!=', self::METHOD)->where('a.stance', Attestation::STANCE_ASSERTS)
            ->whereNotNull('a.source_entry_id')->whereNotNull('a.raw_text')->orderBy('q.value_number')->orderBy('a.id')
            ->get(['subject.citable_id as copy', 'a.source_entry_id', 'a.raw_text', 'named.record_id as person', 'named.id as entity', 'q.value_number as order']);
        $phrases = [];
        foreach ($rows->groupBy(fn ($r) => $r->copy . '|' . $r->source_entry_id . '|' . $r->raw_text) as $group) {
            $people = $group->unique('person');
            if ($people->count() > 1) {
                $phrases[$group->first()->copy][] = ['phrase' => (string) $group->first()->raw_text,
                    'people' => $people->map(fn ($r) => ['person' => (int) $r->person, 'entity' => (int) $r->entity, 'order' => $r->order])->values()->all()];
            }
        }

        return $phrases;
    }

    /**
     * The catalogue's one name is the phrase under which another source names two scribes or more: it says them all,
     * not the first alone, or taking its saying whole would drop the second scribe.
     *
     * @param  list<array<string, mixed>>  $drafts
     * @param  list<array{phrase: string, people: list<array{person: int, entity: int, order: ?float}>}>  $phrases
     * @return list<array<string, mixed>>
     */
    private static function bothScribes(array $drafts, array $phrases): array
    {
        $out = [];
        foreach ($drafts as $draft) {
            $phrase = $draft['stance'] === Attestation::STANCE_ASSERTS && $draft['person_id'] === null && empty($draft['others']) && $draft['named_as'] === null
                ? collect($phrases)->first(fn (array $p) => \App\Statements\NameForm::sameBearer((string) $draft['name'], $p['phrase'])) : null;
            if ($phrase === null) {
                $out[] = $draft;

                continue;
            }
            // in the order the other source gave them: the attestations are written, and shown, in this order
            foreach ($phrase['people'] as $person) {
                $out[] = ['person_id' => $person['person']] + $draft;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function drafts(CopyLine $line, ?int $author, string $reader): array
    {
        $draft = null;
        $more = [];
        if ($line->has('autograph')) {
            $draft = self::byRole((string) $line->raw['autograph'], $author);
        } elseif ($line->has('scribe')) {
            $said = self::tidy((string) $line->values['scribe']);
            $raw = (string) $line->raw['scribe'];
            if (preg_match('/^(?:بی|بدون)\s*کاتب$/u', CopyLine::normalize($said))) {
                $draft = ScribeRecord::draft(Attestation::STANCE_ABSENT, wording: $raw);
            } elseif (self::role($said) !== null) {
                // «بخط مولف», «به خط شاعر»: the reader took the words for a name
                $draft = self::byRole($said, $author);
            } elseif (! self::notAName($said)) {
                // a word of doubt that opens the name is the scribe's certainty, not part of the name; the catalogue may
                // write it in brackets: «(شاید) محمد بن …»
                [$name, $hedge] = \App\Support\Certainty::splitName(preg_replace('/^\(([^()]{2,15})\)\s*/u', '$1 ', $said));
                if (! $hedge) {
                    $name = $said;
                }
                // «… و دیگران»: the others are said beside the name (step 14.842)
                [$name, $others, $doubt] = ScribeRecord::splitOthers($name);
                if ($others) {
                    $more[] = ScribeRecord::others($raw, $doubt);
                }
                // «گویا به خط مولف», «احتمالاً مولف»: the author, with the catalogue's doubt; the wording is the role's words, as
                // without the doubt, and the word of doubt is kept beside it (step 14.828)
                $draft = $hedge && self::role((string) $name) !== null ? self::byRole((string) $name, $author, $hedge) : ScribeRecord::draft(Attestation::STANCE_ASSERTS, name: $name, wording: $raw,
                    certainty: $hedge ? \App\Support\Certainty::of($hedge) : null, hedge: $hedge ?: null);
            }
        } elseif ($line->has('bika')) {
            $draft = ScribeRecord::draft(Attestation::STANCE_ABSENT, wording: (string) $line->raw['bika']);
        }

        return $draft === null ? [] : array_map(fn (array $d) => $d + ['method' => self::METHOD, 'reader' => $reader], [$draft, ...$more]);
    }

    /** The scribe named by a role in the work: its author is the person (the user's decision), another role stays a word. */
    private static function byRole(string $word, ?int $author, ?string $hedge = null): array
    {
        $role = self::role($word) ?? 'author';
        $draft = ScribeRecord::draft(Attestation::STANCE_ASSERTS, name: $word, person: $role === 'author' ? $author : null, wording: $word,
            certainty: $hedge ? \App\Support\Certainty::of($hedge) : null, hedge: $hedge ?: null);
        $draft['named_as'] = $role;

        return $draft;
    }

    /** «مؤلف», «بخط مولف», «به خط شاعر», «مترجم»: the role the words name, or null for a name. */
    public static function role(string $said): ?string
    {
        // «مولّف»: the marks over the letters are not part of the word
        $word = preg_replace('/^(?:به\s*|ب)?خط\s*(?:خود\s*)?/u', '', trim(preg_replace('/\p{Mn}+/u', '', CopyLine::normalize($said)), " .\t"));

        return match (true) {
            in_array($word, ['مولف', 'مصنف', 'شاعر', 'ناظم', 'گردآورنده', 'جامع', 'شارح', 'محشی'], true) => 'author',
            $word === 'مترجم' => 'translator',
            default => null,
        };
    }

    /** «at the request of», «by order of», «for»: what follows is the one the copy was made for. */
    private const FOR_WHOM = 'به ?درخواست|بدرخواست|به ?دستور|بدستور|به ?خواهش|بخواهش|به ?فرمایش|بفرمایش|به ?امر|بامر|به ?همت|به ?جهت|برای';

    /** The pieces around the scribe that the reader took along: «مولف جلد:مقوا». */
    private static function tidy(string $said): string
    {
        $said = preg_replace('/\s*(?:جلد|کاغذ|عناوین)\s*:.*$/u', '', trim($said));
        // «کاتب: ملا محمد علی بن کربلائی رجب»
        $said = preg_replace('/^کاتب\s*:\s*/u', '', $said);
        // a second script before the name («ونستعلیق قربان علی») and the year after it («محمد کریم بن محمد رحیم در1230»)
        $said = preg_replace('/^و\s*(?:نستعلیق|نسخ|شکسته|ثلث|رقاع|تعلیق)\s+(?=\S+\s+\S)/u', '', $said);

        $said = trim(preg_replace('/\s+در\s*\.?\d{3,4}\s*(?:ق|ه)?\.?$/u', '', $said));
        // what the line went on to say, cut off after its first word: «… تبریزی در», «… برغانی که», «… الانصاری المتوفی»; the
        // part of the copy the scribe wrote («… بن سیف الله قسمت اول») is not his name either (step 14.848)
        $said = trim(preg_replace('/(?<=\S)\s+(?:(?:قسمت|بخش)\s+(?:اول|دوم|سوم|نخست)|در|که|المتوفی|متوفی)$/u', '', $said));
        // a bracket closed that was never opened
        $said = str_contains($said, '(') ? $said : rtrim($said, ') ');

        // for whom it was copied is not the scribe's name: «علی رضا قمی بدرخواست ملا محمد صادق» (the user, 4 Dey 1405)
        return trim(preg_replace('/(?<=\S)\s+(?:' . self::FOR_WHOM . ')\s+\S.*$/u', '', $said));
    }

    /**
     * What the reader took for the scribe and is none: a script («وسیاق», «ونستعلیق»), a month or a day, a note on the
     * copy («افتادگی از انجام», «بی جلد», «زیبا»), words about another copy («از روی خط مولف»).
     */
    public static function notAName(string $said): bool
    {
        $word = CopyLine::normalize($said);
        $scripts = array_map([CopyLine::class, 'normalize'], array_merge(\App\Support\ScriptNameCleaner::KNOWN_SCRIPTS, \App\Support\ScriptNameCleaner::SECOND_HANDS));
        $bare = preg_replace('/^و\s*/u', '', $word);

        return $word === ''
            || in_array($bare, $scripts, true) || CopyLine::scriptsAt($bare) !== [] && mb_strlen($bare) < 25
            || (bool) preg_match('/^(?:و?(?:نستعلق|سیاق)|زیبا|کهن|ناقص|ناخوانا|مقوا|بی ?نقطه|بی ?جلد|تیماج|میشن|مجیز|بدون مولف|شنبه|یکشنبه|دوشنبه|سه ?شنبه|چهارشنبه|پنجشنبه|پنج شنبه|جمعه)$/u', $word)
            || (bool) preg_match('/^(?:محرم|صفر|ربیع|جمادی|رجب|شعبان|رمضان|شوال|ذی ?قعده|ذی ?حجه|ذیقعده|ذیحجه)(?:\s+(?:الاول|الثانی|الاخر|الاولی|الثانیه|المرجب|المعظم|المبارک|المکرم|الحرام))?$/u', $word)
            // in brackets too: «(از روی نسخه محمد برادرزاده مولف)»
            || (bool) preg_match('/^[(\[]?\s*(?:افتادگی|از روی|عبارات|با |بدون |دارای |نسخه |در حاشیه|به خطهای |به خط های |(?:' . self::FOR_WHOM . ') )/u', $word)
            || CopyLine::isNote($word) || CopyLine::isDate($word);
    }

    /**
     * @param  list<int>  $entryIds
     * @return array<int, array<int, string>>  by entry and then attestation id, the signature
     */
    private function standing(array $entryIds, string $reader): array
    {
        $rows = DB::table('attestations')->where('property_id', Property::byKey('scribe')->id)->where('method', self::METHOD)->where('reader', $reader)
            ->whereNull('retracted_at')->whereIn('source_entry_id', $entryIds)
            ->get(['id', 'source_entry_id', 'stance', 'value_entity_id', 'value_text', 'value_term', 'raw_text', 'certainty', 'hedge_raw']);
        $named = $rows->isEmpty() ? collect() : DB::table('attestation_qualifiers')->whereIn('attestation_id', $rows->pluck('id'))
            ->where('qualifier', 'named_as')->pluck('value_term', 'attestation_id');
        $standing = [];
        foreach ($rows as $row) {
            $standing[$row->source_entry_id][$row->id] = RecordFill::signature($row->stance, $row->value_entity_id, RecordFill::text($row), $row->raw_text,
                $row->certainty, $row->hedge_raw, null, $named[$row->id] ?? null, true);
        }

        return $standing;
    }
}
