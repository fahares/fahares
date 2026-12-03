<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Person;
use App\Models\WorkPerson;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The VIAF ids of the authors of the Fihrist copies (step 14.522, backlog item 184). A copy imported from Fihrist
 * (catalogs:import-copies, steps 14.498 and 14.512) keeps the record in Fihrist's words in metadata.fihrist: the
 * author's VIAF address (author_viaf, «http://viaf.org/viaf/57523601/») and, in the later imports, Fihrist's key of
 * the person (author_key), which is mostly «person_<VIAF id>» («person_f…» for a person with none). Not always: Ibn
 * al-Zubayr's key «person_85091963» is his LC number. So the address wins, and an id read from the key alone is used
 * only when Wikidata knows it as a VIAF id (--wikidata, the file fahares:fetch-wikidata-ids writes), when another
 * copy gives it in a VIAF address, or when a reviewer accepted it (--decisions, after seeing the VIAF cluster).
 *
 * The id goes to the author of the copy's work (people.authority_ids.viaf) only when that is one person and certain:
 * the work has one author row, with that person and no doubt («certainty» empty), and no other authors; and Fihrist's
 * heading of the author names that person (namesAgree: its first part against the person's transliterations). Fihrist
 * often names the author of the text a commentary explains («Jighmīnī» for Qāḍī-zāde Rūmī's commentary on his
 * Mulakhkhaṣ) while the site's work is the commentary. Left for review, never guessed:
 *
 * - a copy whose Fihrist author is not the site's person by name, or a person with no transliteration (or only common words) to compare;
 * - a copy with no address whose key Wikidata does not know as a VIAF id;
 * - a person whose copies give two different ids;
 * - an id that two people would get, or that another person already has (namesakes, or a duplicate person);
 * - a person who already has another id.
 *
 * A reviewer's decisions on such cases (--decisions, a JSON file of {person_id, name, viaf, decision, why, use?}) settle
 * the name check: «accept» gives the id although the names differ («Iṣfahānī» for Shufurwa), «reject» leaves the
 * person without it and out of the review list (Fihrist names the author of the text a commentary explains). A
 * decision whose name is not the person's (another database's ids) is ignored with a warning. «use» on an accept
 * is the id written instead, when viaf.org redirects the given id to a newer cluster.
 *
 * With the id come the person's Wikidata item and LC id from the --wikidata file, where the person has none; a
 * person who has another one is left for review. The LC heading («lc_label») comes with the LC id it is the heading
 * of, for the English site. A person who has the VIAF id gets them on a later run.
 *
 * Every person given an id is an «update» in the audit log and can be undone there. --dry-run writes nothing;
 * --review=FILE writes the cases left for review (TSV). Safe to run again after every new Fihrist collection
 * (backlog item 181): a person who has the id is left as is.
 */
class LinkViafCommand extends Command
{
    protected $signature = 'fahares:link-viaf
        {--dry-run : Report only; write nothing}
        {--review= : Write the cases left for review to this TSV file}
        {--decisions=database/data/viaf_decisions.json : The reviewer decisions on the name check}
        {--wikidata=database/data/viaf_wikidata.json : The Wikidata and LC ids of the VIAF ids (fahares:fetch-wikidata-ids)}';

    protected $description = 'Give the authors of the Fihrist copies their VIAF ids (step 14.522, backlog item 184)';

    public const STEP = 'link-viaf (step 14.522)';

    public const KEY_UNCONFIRMED = 'Fihrist key not known as a VIAF id';

    public const OTHER_ID = 'person already has another Wikidata or LC id';

    public const TWO_FOR_PERSON = 'person gets two VIAF ids';

    public const SHARED = 'one VIAF id, several people';

    public const TAKEN = 'VIAF id already on another person';

    public const HAS_OTHER = 'person already has another VIAF id';

    public const NAME_DIFFERS = 'Fihrist names another author';

    public const NO_NAME = 'no name to compare';

    public const ACCEPT = 'accept';

    public const REJECT = 'reject';

    private array $counts = [];

    private array $review = [];

    /** person id => VIAF id => the id to write instead: VIAF moved the cluster («use» of an accept decision) */
    private array $uses = [];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $this->counts = array_fill_keys(['fihrist copies', 'with a VIAF id', 'work of no author', 'author not certain',
            'accepted by decision', 'rejected by decision', 'people given an id', 'wikidata ids added', 'lc ids added', 'lc labels added',
            'people unchanged', 'people for review'], 0);
        $this->review = [];
        $this->uses = [];

        $copies = DB::table('manuscripts as m')->join('works as w', 'w.id', '=', 'm.work_id')
            ->whereRaw("JSON_EXISTS(m.metadata, '$.fihrist')")
            ->orderBy('m.id')
            ->get(['m.id', 'm.work_id', 'w.author_id', 'w.has_other_authors',
                DB::raw("JSON_VALUE(m.metadata, '$.fihrist.author_viaf') as viaf_url"),
                DB::raw("JSON_VALUE(m.metadata, '$.fihrist.author_key') as author_key"),
                DB::raw("JSON_VALUE(m.metadata, '$.fihrist.author') as fihrist_author")]);
        $this->counts['fihrist copies'] = $copies->count();

        $authorRows = DB::table('work_people')->where('role', WorkPerson::AUTHOR)
            ->whereIn('work_id', $copies->pluck('work_id')->unique()->all())
            ->get(['work_id', 'person_id', 'certainty'])->groupBy('work_id');
        $people = Person::whereIn('id', $copies->pluck('author_id')->filter()->unique()->all())
            ->get(['id', 'name', 'transliteration', 'alias_transliterations', 'authority_ids'])->keyBy('id');

        $decisions = $this->decisions($people);
        // VIAF id => its Wikidata item and LC id; null with no file, when no key-only id is known
        $wikidataFile = (string) $this->option('wikidata');
        $wikidata = $wikidataFile !== '' && is_file($wikidataFile)
            ? array_map(fn ($ids) => (array) $ids, (array) (json_decode((string) file_get_contents($wikidataFile), true)['ids'] ?? []))
            : null;

        // person id => VIAF id => the copies that give it; VIAF id => the people it would go to
        $byPerson = [];
        $byViaf = [];
        $fihristNames = [];
        $unnamed = [];
        // the ids some copy gives in a VIAF address: a key with one of them is confirmed by Fihrist itself
        $addressIds = [];
        foreach ($copies as $copy) {
            foreach (self::viafIds($copy->viaf_url, null) as $id) {
                $addressIds[$id] = true;
            }
        }
        foreach ($copies as $copy) {
            $ids = self::viafIds($copy->viaf_url, null);
            $fromKey = ! $ids;
            $ids = $ids ?: self::viafIds(null, $copy->author_key);
            if (! $ids) {
                continue;
            }
            $this->counts['with a VIAF id']++;
            if (! $copy->author_id) {
                $this->counts['work of no author']++;

                continue;
            }
            $rows = $authorRows->get($copy->work_id, collect());
            if ($copy->has_other_authors || $rows->count() !== 1 || (int) $rows->first()->person_id !== (int) $copy->author_id
                || $rows->first()->certainty !== null) {
                $this->counts['author not certain']++;

                continue;
            }
            $viaf = $ids[0];
            $person = $people->get($copy->author_id);
            if (! $person) {
                continue;
            }
            $decision = $decisions[$person->id][$viaf] ?? null;
            if ($fromKey && ! isset($wikidata[$viaf]) && ! isset($addressIds[$viaf]) && $decision !== self::ACCEPT) {
                $this->toReview(self::KEY_UNCONFIRMED, $person, [$viaf], [$copy->id], (string) $copy->fihrist_author);

                continue;
            }
            if ($decision === self::REJECT) {
                $this->counts['rejected by decision']++;

                continue;
            }
            $agree = self::namesAgree((string) $copy->fihrist_author,
                array_merge([(string) $person->transliteration], array_values((array) ($person->alias_transliterations ?? []))));
            if ($agree !== true && $decision === self::ACCEPT) {
                $this->counts['accepted by decision']++;
                $agree = true;
            }
            if ($agree !== true) {
                $reason = $agree === null ? self::NO_NAME : self::NAME_DIFFERS;
                $unnamed[$reason][$person->id][$viaf]['copies'][] = $copy->id;
                $unnamed[$reason][$person->id][$viaf]['heading'] = (string) $copy->fihrist_author;

                continue;
            }
            // the cluster VIAF now redirects the id to, where the reviewer saw one
            $viaf = $decision === self::ACCEPT ? ($this->uses[$person->id][$viaf] ?? $viaf) : $viaf;
            $byPerson[$copy->author_id][$viaf][] = $copy->id;
            $byViaf[$viaf][$copy->author_id] = true;
            $fihristNames[$viaf] ??= (string) $copy->fihrist_author;
        }

        foreach ($unnamed as $reason => $byReason) {
            foreach ($byReason as $personId => $ids) {
                foreach ($ids as $viaf => $case) {
                    $this->toReview($reason, $people->get($personId), [(string) $viaf], $case['copies'], $case['heading']);
                }
            }
        }

        // the ids people have already, to keep one id on one person
        $holders = [];
        Person::whereNotNull('authority_ids')->get(['id', 'authority_ids'])->each(function (Person $p) use (&$holders) {
            if ($id = trim((string) ($p->authority_ids['viaf'] ?? ''))) {
                $holders[$id][] = $p->id;
            }
        });

        $changes = [];
        foreach ($byPerson as $personId => $ids) {
            $person = $people->get($personId);
            $copyIds = array_merge(...array_values($ids));
            if (! $person) {
                continue;
            }
            if (count($ids) > 1) {
                $this->toReview(self::TWO_FOR_PERSON, $person, array_keys($ids), $copyIds, implode(' | ', array_intersect_key($fihristNames, $ids)));

                continue;
            }
            $viaf = (string) array_key_first($ids);
            if (count($byViaf[$viaf]) > 1) {
                $others = Person::whereIn('id', array_keys($byViaf[$viaf]))->where('id', '!=', $personId)->get(['id', 'name']);
                $this->toReview(self::SHARED, $person, [$viaf], $copyIds, $fihristNames[$viaf] . ' — ' . $others->map(fn ($o) => "#{$o->id} {$o->name}")->implode('؛ '));

                continue;
            }
            $held = array_values(array_diff($holders[$viaf] ?? [], [$personId]));
            if ($held) {
                $this->toReview(self::TAKEN, $person, [$viaf], $copyIds, $fihristNames[$viaf] . ' — ' . Person::whereIn('id', $held)->get(['id', 'name'])->map(fn ($o) => "#{$o->id} {$o->name}")->implode('؛ '));

                continue;
            }
            $current = trim((string) ($person->authority_ids['viaf'] ?? ''));
            if ($current !== '' && $current !== $viaf) {
                $this->toReview(self::HAS_OTHER, $person, [$current, $viaf], $copyIds, $fihristNames[$viaf]);

                continue;
            }
            $new = $current === '' ? ['viaf' => $viaf] : [];
            // ...and the Wikidata item and LC id of the VIAF id, where the person has none
            foreach (['wikidata', 'lc'] as $key) {
                $id = trim((string) ($wikidata[$viaf][$key] ?? ''));
                $has = trim((string) ($person->authority_ids[$key] ?? ''));
                if ($id === '' || $has === $id) {
                    continue;
                }
                if ($has !== '') {
                    $this->toReview(self::OTHER_ID, $person, [$viaf], $copyIds, "{$key}: {$has} on the person, {$id} in Wikidata");

                    continue;
                }
                $new[$key] = $id;
                $this->counts[$key . ' ids added']++;
            }
            // ...and the LC heading, with the LC id it is the heading of
            $label = trim((string) ($wikidata[$viaf]['lc_label'] ?? ''));
            $lcNow = $new['lc'] ?? trim((string) ($person->authority_ids['lc'] ?? ''));
            if ($label !== '' && $lcNow === ($wikidata[$viaf]['lc'] ?? null) && trim((string) ($person->authority_ids['lc_label'] ?? '')) === '') {
                $new['lc_label'] = $label;
                $this->counts['lc labels added']++;
            }
            if (! $new) {
                $this->counts['people unchanged']++;

                continue;
            }
            $changes[] = [$person, $new];
            if (isset($new['viaf'])) {
                $this->counts['people given an id']++;
            }
        }
        $this->counts['people for review'] = count(array_unique(array_filter(array_column($this->review, 'person_id'))));

        if (! $dry) {
            DB::transaction(function () use ($changes) {
                foreach ($changes as [$person, $new]) {
                    $old = $person->authority_ids;
                    $person->authority_ids = array_merge((array) ($old ?? []), $new);
                    // only the ids change: no hook of the names or dates, nothing for the search index
                    $person->saveQuietly();
                    AuditLog::create(['user_id' => null, 'auditable_type' => Person::class, 'auditable_id' => $person->id, 'action' => 'update',
                        'old_values' => ['authority_ids' => $old], 'new_values' => ['authority_ids' => $person->authority_ids, 'corpus_fix' => self::STEP]]);
                }
            });
        }

        $this->table(['', 'count'], collect($this->counts)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $byReason = collect($this->review)->countBy('reason');
        foreach ($byReason as $reason => $n) {
            $this->line("review: {$reason}: {$n}");
        }
        foreach ($this->review as $row) {
            $this->line(sprintf('  [%s] #%s %s — VIAF %s — copies %s — %s', $row['reason'], $row['person_id'] ?? '-', $row['person'],
                $row['viaf'], $row['copies'], $row['note']));
        }
        if ($file = $this->option('review')) {
            $lines = [implode("\t", ['reason', 'person_id', 'person', 'viaf', 'copies', 'note'])];
            foreach ($this->review as $row) {
                $lines[] = implode("\t", array_map(fn ($v) => str_replace(["\t", "\n"], ' ', (string) $v), $row));
            }
            file_put_contents($file, implode("\n", $lines) . "\n");
            $this->line('Review list written to ' . $file);
        }
        $this->line($dry ? 'Dry run: nothing written' : $this->counts['people given an id'] . ' people given a VIAF id; ' . count($changes) . ' people changed');

        return self::SUCCESS;
    }

    /**
     * The decisions of the --decisions file, person id => VIAF id => accept or reject. A decision for a person who is
     * not here or has another name is left out with a warning.
     *
     * @return array<int, array<string, string>>
     */
    private function decisions($people): array
    {
        $file = (string) $this->option('decisions');
        if ($file === '' || ! is_file($file)) {
            return [];
        }
        $out = [];
        foreach ((array) (json_decode((string) file_get_contents($file), true)['decisions'] ?? []) as $d) {
            $id = (int) ($d['person_id'] ?? 0);
            $decision = $d['decision'] ?? null;
            if (! in_array($decision, [self::ACCEPT, self::REJECT], true) || ! isset($d['viaf'])) {
                continue;
            }
            $person = $people->get($id) ?? Person::find($id, ['id', 'name']);
            if (! $person || trim((string) $person->name) !== trim((string) ($d['name'] ?? ''))) {
                $this->warn("decision for #{$id} «" . ($d['name'] ?? '') . '» ignored: ' . ($person ? "the person is «{$person->name}»" : 'no such person'));

                continue;
            }
            $out[$id][(string) $d['viaf']] = $decision;
            if ($decision === self::ACCEPT && preg_match('/^\d+$/', (string) ($d['use'] ?? ''))) {
                $this->uses[$id][(string) $d['viaf']] = (string) $d['use'];
            }
        }

        return $out;
    }

    /**
     * The VIAF ids a copy gives its author: the number of the VIAF address, and that of Fihrist's key «person_<id>».
     *
     * @return array<int, string>
     */
    public static function viafIds(?string $url, ?string $key): array
    {
        $ids = [];
        if ($url && preg_match('~viaf\.org/viaf/(\d+)~i', $url, $m)) {
            $ids[] = $m[1];
        }
        if ($key && preg_match('/^person_(\d+)$/', trim($key), $m)) {
            $ids[] = $m[1];
        }

        return array_values(array_unique($ids));
    }

    /** Words of a name that tell no one apart (given names, «ibn», «al-»…) and of the dates, as skeletons. */
    private const COMMON = ['ibn', 'bin', 'b', 'al', 'ol', 'od', 'or', 'ad', 'ud', 'din', 'abu', 'abd', 'allah', 'muhammad', 'ali',
        'ahmad', 'hasan', 'husayn', 'mahmud', 'umar', 'ibrahim', 'musa', 'shaykh', 'mirza', 'mawlana', 'khan',
        'd', 'ca', 'fl', 'active', 'century', 'cent', 'known', 'of', 'prince', 'emperor', 'india', 'hajji'];

    /**
     * The consonants of each word of a romanized name, so that Fihrist's LC romanization («Zamakhsharī, Maḥmūd ibn
     * ʿUmar») and the site's («zamaxšarī, mahmūd ebn-e ‘omar») meet: marks, vowels, w/v/y and doubled letters go, kh/gh/
     * sh/th/dh/ch/zh become one letter each, ḍ is z (as Persian reads it), a final h goes. Words of COMMON are left out.
     *
     * @return array<int, string>
     */
    public static function skeletons(string $name): array
    {
        static $common = null;
        $common ??= array_flip(array_map(fn ($w) => self::skeleton($w), self::COMMON));
        // marks and ʿayn/hamza signs off first (Fihrist writes «ā» as a and a combining macron), ḍ and ẓ as z
        $name = preg_replace(['/[dDzZ]\x{0323}/u', '/[\p{Mn}ʿʾʻʼ‘’\'`]/u', '/\([^)]*\)/u'], ['z', '', ' '], \Normalizer::normalize($name, \Normalizer::FORM_D));
        $words = preg_split('/[^\p{L}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(array_map(fn ($w) => self::skeleton($w), $words), fn ($s) => $s !== '' && ! isset($common[$s])));
    }

    private static function skeleton(string $word): string
    {
        $word = mb_strtolower($word);
        $word = strtr($word, ['kh' => 'x', 'gh' => 'q', 'sh' => 's', 'th' => 's', 'dh' => 'z', 'ch' => 'c', 'zh' => 'z']);
        $word = preg_replace(['/[^a-z]/', '/[aeiouwvy]/', '/(.)\1+/', '/h$/'], ['', '', '$1', ''], $word);

        return $word;
    }

    /**
     * Whether Fihrist's heading of the author names the person: a word of the heading's first part (the part before
     * the comma, «Jighmīnī» of «Jighmīnī, Maḥmūd ibn Muḥammad»), or of the whole heading when that part has only
     * common words, is a word of the person's transliteration or of the transliteration of another name; a word of
     * three letters or more may be part of one («Dāmād» in «mīrdāmād»). Null when either side has nothing to compare.
     */
    public static function namesAgree(string $heading, array $transliterations): ?bool
    {
        $heading = preg_replace(['/\([^)]*\)?/u', '/[\d?]+.*$/u'], ' ', $heading);
        $first = self::skeletons(explode(',', $heading)[0]) ?: self::skeletons($heading);
        $own = array_merge(...array_map(fn ($t) => self::skeletons((string) $t), $transliterations ?: ['']));
        if (! $first || ! $own) {
            return null;
        }
        // the first part written as one word on the site («Dārā Shikūh», «dārāšokūh»)
        $first[] = implode('', $first);
        $own[] = implode('', $own);
        foreach ($first as $f) {
            foreach ($own as $o) {
                if ($f === $o || (min(strlen($f), strlen($o)) >= 3 && (str_contains($o, $f) || str_contains($f, $o)))) {
                    return true;
                }
            }
        }

        return false;
    }

    private function toReview(string $reason, Person|int|null $person, array $viaf, array $copies, string $note): void
    {
        $id = $person instanceof Person ? $person->id : $person;
        $name = $person instanceof Person ? $person->name : ($id ? (string) Person::whereKey($id)->value('name') : '');
        $this->review[] = ['reason' => $reason, 'person_id' => $id, 'person' => $name, 'viaf' => implode(', ', $viaf),
            'copies' => implode(', ', $copies), 'note' => $note];
    }
}
