<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Person;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Suggestions\ProtectedColumns;
use App\Suggestions\RecordCreator;
use App\Support\EntryColumns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A work whose author is named (works.author_name) but tied to no person (step 14.470, backlog item 179). The seed
 * made a person only for a name it judged a person's, and step 14.61 took 96 authors out of their descriptions
 * without one, so «ازهری، خالد بن عبدالله» (838–905, ten works) had no page. For each such name:
 *
 * - one person of exactly that name: the works are tied to it (1a), unless the dates the entry gives after the name
 *   disagree with the person's (the death year more than a year apart, or another century): those go to review;
 * - several people of that name: the works go to review (1b);
 * - no person, and the entry gives dates after the name («، 838 - 905 قمری», «، - 527 قمری», «، ق 12 قمری»): a
 *   person is made with those dates and the transliteration that follows them (RecordCreator::createPerson, as the
 *   panel makes one), and the works are tied to it (1c); a name that has a near namesake (PersonNameMatcher), or whose
 *   works give different dates, goes to review instead;
 * - no person and no dates: left as the name alone (1d, the user's choice).
 *
 * A work is tied through its author column (SyncsPrimaryContributor writes the author row), and an author row that
 * holds the bare name gets the person. Every change is in the audit log («update» of the work, «create» of the
 * person) and can be undone there. Without --apply nothing is written; --review=FILE writes the cases left for review
 * (TSV). Safe to run again: a tied work has its author.
 *
 * A work whose author a reviewer set or cleared (an approved suggestion or a direct edit, ProtectedColumns) is left
 * as the reviewer left it and reported (step 14.679): the run of 28 Nov 2026 gave work 26711 back the author that
 * step 14.341 had taken away on the catalogue's own word.
 */
class LinkNamedAuthorsCommand extends Command
{
    protected $signature = 'works:link-named-authors
        {--apply : Write; without it the command only reports}
        {--review= : Write the cases left for review to this TSV file}
        {--file=database/data/item179_entry_people.json : The people the entry text of a work of no author names (part 2)}';

    protected $description = 'Tie works whose author is only a name to a person, making the person the entry dates (step 14.470)';

    public const STEP = 'link-named-authors (step 14.470)';

    private array $counts = [];

    private array $review = [];

    private ProtectedColumns $guard;

    public function handle(RecordCreator $creator): int
    {
        $apply = (bool) $this->option('apply');
        $this->counts = [];
        $this->review = [];
        $this->guard = ProtectedColumns::for(Work::class);

        $run = function () use ($creator, $apply) {
            // the review list's cases, judged one by one, before the rules (part 3)
            $this->reviewed($creator, $apply);
            $works = EntryColumns::query('works', ['id', 'author_name', 'raw_text', 'manuscripts_count'])
                ->whereNull('works.author_id')->whereNotNull('works.author_name')->where('works.author_name', '!=', '')
                ->orderBy('works.id')->get()->groupBy(fn ($w) => self::key($w->author_name));
            $this->line(sprintf('%d works under %d names with no person', $works->flatten(1)->count(), $works->count()));

            foreach ($works as $group) {
                // the spellings of one name (with or without its half-space) are one person, named as most works write it
                $spellings = $group->groupBy(fn ($w) => trim($w->author_name))->sortByDesc(fn ($g) => $g->count());
                $name = (string) $spellings->keys()->first();
                $people = Person::whereIn('name', $spellings->keys()->all())->get();
                $lives = $group->mapWithKeys(fn ($w) => [$w->id => self::life((string) $w->raw_text, trim($w->author_name))]);
                if ($people->count() > 1) {
                    $this->toReview('namesakes', $name, $group, $people->map(fn ($p) => "#{$p->id} {$p->name}" . ($p->death_year_hijri ? " (-{$p->death_year_hijri})" : ''))->implode('؛ '));

                    continue;
                }
                // a bare given name («محمد باقر», «علی بن محمد») is many people: tied only by a reviewer
                if ($people->count() === 1 && ! self::fullName($name)) {
                    $this->toReview('given name only', $name, $group, '#' . $people->first()->id . ' ' . $people->first()->name . ' (' . $people->first()->works_count . ' works, ' . $people->first()->manuscripts_count . ' copies)');

                    continue;
                }
                if ($people->count() === 1) {
                    $person = $people->first();
                    $fits = $group->filter(fn ($w) => self::agrees($person, $lives[$w->id]));
                    if ($fits->count() < $group->count()) {
                        $this->toReview('dates differ', $name, $group->diffKeys($fits), "#{$person->id} {$person->name} " . ($person->life_dates_raw ?? ''));
                    }
                    foreach ($fits as $w) {
                        $this->tie($w, $person, 'link', $apply);
                    }

                    continue;
                }
                $dated = $lives->filter();
                if ($dated->isEmpty()) {
                    $this->counts['name only'] = ($this->counts['name only'] ?? 0) + $group->count();

                    continue;
                }
                if ($dated->pluck('dates')->map(fn ($d) => preg_replace('/\s+/u', '', $d))->unique()->count() > 1) {
                    $this->toReview('works give different dates', $name, $group, $dated->pluck('dates')->unique()->implode('؛ '));

                    continue;
                }
                if (($near = $creator->personDuplicates($name))->isNotEmpty()) {
                    $this->toReview('near namesake', $name, $group, $near->take(5)->map(fn ($p) => "#{$p->id} {$p->name}")->implode('؛ '));

                    continue;
                }
                $life = $dated->first();
                // a Gregorian year written as قمری («1864 - 1906 قمری»), or a century past the fifteenth
                if (($life['death'] ?? 0) > 1450 || ($life['century'] ?? 0) > 15) {
                    $this->toReview('date out of range', $name, $group, $life['dates']);

                    continue;
                }
                $this->counts['person made'] = ($this->counts['person made'] ?? 0) + 1;
                $this->line("  make «{$name}» {$life['dates']}" . ($life['transliteration'] ? " ({$life['transliteration']})" : '') . ' ← ' . $group->count() . ' works');
                $person = $apply ? $this->make($creator, $name, $life) : null;
                foreach ($group as $w) {
                    $this->tie($w, $person, 'link to a new person', $apply);
                }
            }
            $this->entryPeople($creator, $apply);
        };
        $apply ? DB::transaction($run) : $run();

        $this->line(collect($this->counts)->map(fn ($n, $k) => "{$k} {$n}")->implode(', ') ?: 'nothing to do');
        $this->line(sprintf('%d works under %d names left for review', collect($this->review)->sum('works'), count($this->review)));
        if ($file = $this->option('review')) {
            $rows = array_map(fn ($r) => implode("\t", [$r['why'], $r['name'], $r['works'], $r['copies'], $r['ids'], $r['detail']]), $this->review);
            file_put_contents($file, "why\tname\tworks\tcopies\twork_ids\tdetail\n" . implode("\n", $rows) . "\n");
            $this->line("review written to {$file}");
        }
        $this->guard->printTo($this, 'work');
        $this->info($apply ? 'Done.' : 'Dry run: nothing written.');

        return self::SUCCESS;
    }

    /** A name as the catalogue writes an author it knows: «نسبت، نام» */
    public static function fullName(string $name): bool
    {
        return (bool) preg_match('/\S\s*،\s*\S/u', $name);
    }

    /** A name compared without its spaces, half-spaces and letter forms */
    public static function key(string $name): string
    {
        return preg_replace('/[\s\x{200C}]+/u', '', \App\Helpers\TextNormalizer::normalize(trim($name)));
    }

    /**
     * The dates the entry gives right after the name: «، 838 - 905 قمری azharī, … (1435 - 1500)», «، - 527 قمری»,
     * «، ق 12 قمری», «، 1100 - 1180 ؟ قمری»; with the numbers they hold and the transliteration after them.
     *
     * @return array{dates: string, birth: ?int, death: ?int, century: ?int, transliteration: ?string}|null
     */
    public static function life(string $entry, string $name): ?array
    {
        $at = $name === '' ? 0 : mb_strpos($entry, $name);
        if ($at === false) {
            return null;
        }
        $after = mb_substr($entry, $at + mb_strlen($name), 200);
        if (! preg_match('/^\s*[،,]\s*(?<dates>(?:\d{1,4}\s*؟?\s*)?[-–]\s*\d{1,4}\s*؟?\s*قمری|(?:ق|قرن)\s*\d{1,2}\s*قمری)(?<rest>.*)/us', $after, $m)) {
            return null;
        }
        $dates = trim(preg_replace('/\s+/u', ' ', $m['dates']));
        $life = ['dates' => $dates, 'birth' => null, 'death' => null, 'century' => null, 'transliteration' => null];
        if (preg_match('/^(?:ق|قرن)\s*(\d{1,2})/u', $dates, $c)) {
            $life['century'] = (int) $c[1];
        } elseif (preg_match('/^(?:(\d{1,4})\s*؟?\s*)?[-–]\s*(\d{1,4})/u', $dates, $d)) {
            $life['birth'] = $d[1] !== '' ? (int) $d[1] : null;
            $life['death'] = (int) $d[2];
        }
        // the transliteration: Latin letters up to the Gregorian years in brackets
        if (preg_match('/^\s*([^\p{Arabic}\(\[<]*[a-zA-Zāīūḥṣḍṭẓʿ‘’\']+[^\p{Arabic}\(\[<]*?)\s*(?:\(|$|\s{2})/u', $m['rest'], $t)) {
            $life['transliteration'] = mb_substr(trim($t[1]), 0, 255) ?: null;
        }

        return $life;
    }

    /** Whether the entry's dates do not contradict the person's: a death a year apart at most, the same century */
    public static function agrees(Person $person, ?array $life): bool
    {
        if (! $life) {
            return true;
        }
        if ($life['death'] && $person->death_year_hijri && abs($life['death'] - (int) $person->death_year_hijri) > 1) {
            return false;
        }
        $century = $life['century'] ?? ($life['death'] ? (int) ceil($life['death'] / 100) : null);

        return ! ($century && $person->century_hijri && $century !== (int) $person->century_hijri);
    }

    private function make(RecordCreator $creator, string $name, array $life): Person
    {
        $person = $creator->createPerson(['name' => $name, 'transliteration' => $life['transliteration'],
            'birth_year_hijri' => $life['birth'], 'death_year_hijri' => $life['death'], 'century_hijri' => $life['century']]);
        // the entry's own words for the dates, as the seeded people have them; the model reads the death range from them
        $person->update(['life_dates_raw' => $life['dates']]);
        $log = AuditLog::where('auditable_type', Person::class)->where('auditable_id', $person->id)->where('action', 'create')->latest('id')->first();
        $log?->update(['new_values' => (array) $log->new_values + ['corpus_fix' => self::STEP]]);

        return $person;
    }

    private function tie(object $row, ?Person $person, string $what, bool $apply): void
    {
        if ($this->reviewedAuthor((int) $row->id, "#{$row->id} «{$row->author_name}»")) {
            return;
        }
        $this->counts[$what] = ($this->counts[$what] ?? 0) + 1;
        if (! $apply || ! $person) {
            return;
        }
        $work = Work::find($row->id);
        if (! $work || $work->author_id !== null) {
            return;
        }
        // as an approved «پدیدآور این اثر شخص دیگری است»: the author row that held only the name gives way to the person
        $result = app(\App\Suggestions\ContributorRelations::class)->set($work, $person);
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'verify',
            'old_values' => $result['old'] + ['author_id' => null], 'new_values' => $result['new'] + ['corpus_fix' => self::STEP]]);
    }

    /**
     * Part 2: the people the entry text names for a work of no author (--file), approved one by one: the author, or
     * alternative authors of certainty «doubtful» (none the primary), or the translator. A person is the one of exactly
     * that full name whose dates agree, or one made from the dates, or else the name alone.
     */
    private function entryPeople(RecordCreator $creator, bool $apply): void
    {
        $file = (string) $this->option('file');
        $file = str_starts_with($file, '/') ? $file : base_path($file);
        if (! is_file($file)) {
            $this->warn("no file {$file}");

            return;
        }
        $relations = app(\App\Suggestions\ContributorRelations::class);
        foreach (json_decode(file_get_contents($file), true)['works'] ?? [] as $plan) {
            $work = Work::find($plan['work_id']);
            if (! $work || $work->primary_title !== $plan['title']) {
                $this->count('file: missing', "#{$plan['work_id']} «{$plan['title']}»");

                continue;
            }
            foreach ($plan['people'] as $i => $named) {
                // «غفاری ، رضا»: no space before the comma, as the people's names are written
                $named['name'] = trim(preg_replace(['/\s+،/u', '/\s+/u'], ['،', ' '], $named['name']));
                $role = $plan['role'] === 'translator' ? 'translator' : 'author';
                $rows = DB::table('work_people')->where('work_id', $work->id)->where('role', $role);
                $known = Person::where('name', $named['name'])->get();
                if ((clone $rows)->where(fn ($q) => $q->where('name', $named['name'])->orWhereIn('person_id', $known->pluck('id')))->exists()
                    || ($plan['role'] === 'author' && $work->author_id !== null)) {
                    $this->count('file: already', "#{$work->id} {$role} «{$named['name']}»");

                    continue;
                }
                if ($plan['role'] === 'author' && $this->reviewedAuthor($work->id, "#{$work->id} «{$work->primary_title}» ← «{$named['name']}»")) {
                    continue;
                }
                $life = self::life('، ' . $named['dates'], '');
                $person = $known->count() === 1 && self::fullName($named['name']) && self::agrees($known->first(), $life) ? $known->first() : null;
                $make = ! $person && $known->isEmpty() && $life && self::fullName($named['name']) && ($life['death'] ?? 0) <= 1450 && ($life['century'] ?? 0) <= 15;
                $who = $person ? "#{$person->id}" : ($make ? 'new person' : 'name only');
                $this->count("file: {$plan['role']}", "#{$work->id} «{$work->primary_title}» ← «{$named['name']}» {$named['dates']} ({$who})");
                if (! $apply) {
                    continue;
                }
                if ($make) {
                    $person = $this->make($creator, $named['name'], $life);
                }
                if ($plan['role'] === 'author' && $person) {
                    $result = $relations->set($work, $person);
                    $work->refresh();
                    AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'verify',
                        'old_values' => $result['old'] + ['author_id' => null], 'new_values' => $result['new'] + ['corpus_fix' => self::STEP]]);
                } elseif ($plan['role'] === 'author') {
                    // a name with no person: the work's author name, as the catalogue writes it
                    $work->update(['author_name' => $named['name']]);
                    AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'update',
                        'old_values' => ['author_name' => null], 'new_values' => ['author_name' => $named['name'], 'corpus_fix' => self::STEP]]);
                } elseif ($plan['role'] === 'translator') {
                    $result = $relations->addRole($work, 'translator', $person, $person ? null : $named['name'], null, null);
                    AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'verify',
                        'old_values' => $result['old'], 'new_values' => $result['new'] + ['corpus_fix' => self::STEP]]);
                } else {
                    // one of several attributions: an author row after any other, never the primary
                    $id = DB::table('work_people')->insertGetId(['work_id' => $work->id, 'person_id' => $person?->id,
                        'name' => $person ? null : mb_substr($named['name'], 0, 600), 'role' => 'author', 'certainty' => 'doubtful',
                        // the page reads «(یکی از چند انتساب)» where a doubt alone reads «(؟)»: the names are alternatives, not co-authors
                        'hedge_raw' => 'یکی از چند انتساب',
                        'position' => (int) (clone $rows)->max('position') + 1, 'created_at' => now(), 'updated_at' => now()]);
                    $person?->recountContributions();
                    $work->searchable();
                    AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'verify',
                        'old_values' => ['contributors' => []], 'new_values' => ['added_contributor' => ['table' => 'work_people', 'id' => $id, 'person_id' => $person?->id], 'corpus_fix' => self::STEP]]);
                }
            }
        }
    }

    /**
     * Part 3: the cases of the first dry run's review list that the user approved (the file's person_fixes, links and
     * new). A work is tied only while it has no author and still bears that author name; a person by id only while
     * its name is the one the review saw. On a dry run a work under «new» or a fixed person is reported, not tied.
     */
    private function reviewed(RecordCreator $creator, bool $apply): void
    {
        $file = (string) $this->option('file');
        $file = str_starts_with($file, '/') ? $file : base_path($file);
        $plan = is_file($file) ? json_decode(file_get_contents($file), true) : [];
        $open = fn (array $ids, string $name) => Work::whereIn('id', $ids)->whereNull('author_id')->where('author_name', $name)->get();

        foreach ($plan['person_fixes'] ?? [] as $fix) {
            $person = Person::find($fix['person_id']);
            [$from, $to] = $fix['life_dates_raw'];
            if (! $person || $person->name !== $fix['person_name'] || $person->life_dates_raw !== $from) {
                $this->count($person?->life_dates_raw === $to ? 'reviewed: already' : 'reviewed: missing', "person #{$fix['person_id']} «{$fix['person_name']}» {$from} → {$to}");

                continue;
            }
            $this->count('reviewed: person fixed', "#{$person->id} «{$person->name}» {$from} → {$to}");
            if ($apply) {
                $old = $person->only(['life_dates_raw', 'death_year_hijri', 'century_hijri', 'death_year_gregorian', 'death_from', 'death_to']);
                $person->update(['life_dates_raw' => $to] + array_intersect_key($fix, ['death_year_gregorian' => 0]));
                AuditLog::create(['user_id' => null, 'auditable_type' => Person::class, 'auditable_id' => $person->id, 'action' => 'update',
                    'old_values' => $old, 'new_values' => $person->fresh()->only(array_keys($old)) + ['corpus_fix' => self::STEP]]);
            }
        }
        foreach ($plan['links'] ?? [] as $link) {
            $person = Person::find($link['person_id']);
            $works = $open($link['work_ids'], $link['name']);
            if (! $person || $person->name !== $link['person_name'] || $works->isEmpty()) {
                $this->count('reviewed: already or missing', "«{$link['name']}» → #{$link['person_id']}");

                continue;
            }
            foreach ($works as $work) {
                $this->count('reviewed: link', "#{$work->id} «{$work->primary_title}» → #{$person->id} «{$person->name}»");
                $this->tie($work, $person, 'reviewed link', $apply);
            }
        }
        foreach ($plan['new'] ?? [] as $new) {
            $works = $open($new['work_ids'], $new['name']);
            if ($works->isEmpty()) {
                $this->count('reviewed: already or missing', "new «{$new['name']}»");

                continue;
            }
            $this->count('reviewed: person made', "«{$new['name']}» {$new['life_dates_raw']} ← " . $works->count() . ' works');
            $person = null;
            if ($apply) {
                $person = $creator->createPerson(['name' => $new['name'], 'century_hijri' => $new['century_hijri'] ?? null,
                    'death_year_gregorian' => $new['death_year_gregorian'] ?? null]);
                $person->update(['life_dates_raw' => $new['life_dates_raw']]);
                $log = AuditLog::where('auditable_type', Person::class)->where('auditable_id', $person->id)->where('action', 'create')->latest('id')->first();
                $log?->update(['new_values' => (array) $log->new_values + ['corpus_fix' => self::STEP]]);
            }
            foreach ($works as $work) {
                $this->tie($work, $person, 'reviewed link to a new person', $apply);
            }
        }
    }

    /** Whether a reviewed correction set the work's author columns; such a work is counted and left alone. */
    private function reviewedAuthor(int $workId, string $line): bool
    {
        $columns = ['author_id' => null, 'author_name' => null];
        if (count($this->guard->strip($workId, $columns)) === count($columns)) {
            return false;
        }
        $this->count('reviewed author kept', $line);

        return true;
    }

    private function count(string $what, string $line): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + 1;
        $this->line("  {$what}: {$line}");
    }

    private function toReview(string $why, string $name, $works, string $detail): void
    {
        $this->review[] = ['why' => $why, 'name' => $name, 'works' => $works->count(), 'copies' => $works->sum('manuscripts_count'),
            'ids' => $works->pluck('id')->implode(','), 'detail' => $detail];
    }
}
