<?php

namespace App\Console\Commands;

use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\Person;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Suggestions\ContributorRelations;
use App\Suggestions\HeldIndexEngine;
use App\Suggestions\ProtectedColumns;
use App\Suggestions\RecordCreator;
use App\Suggestions\RecordRemover;
use App\Suggestions\ReviewedRecordLocked;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\EngineManager;

/**
 * Works whose author is only a name are tied to the person a judged data file names, or to a person the file describes
 * and the site lacks (step 14.943, backlog item 29: the authors of the Iraqi mu'jam's works).
 *
 * The file: {fix, links: [{person_id, person_name, works: [[id, author_name], …]}],
 *            people: [{name, name_ar, aliases, life, birth, death, century, gregorian, works: [[id, author_name], …]}]}.
 * (gregorian: the year of death, where the catalogue dates him so.)
 *
 * A work may carry a third value, the catalogue's hedge («منسوب به»): the tie is then marked doubtful with it.
 *
 * Unlike works:link-named-authors, which works out the person from the name by rule, this one decides nothing: a work is
 * tied only while it has no author and bears the very name that was judged (a merged work is followed by its redirect),
 * a person only while its name is the one judged, and a new person is made only if the site has nobody of that name and
 * those dates. A work whose author columns a reviewer set is left alone (ProtectedColumns, ReviewedLock).
 *
 * Without --apply nothing is written. With it every person's works are one transaction and one line of the backup, which
 * --revert undoes: the works lose the person, the bare name comes back, and a person this run made goes unless something
 * else names it by then. Safe to run again. The search index gets each record as the database has it at the end, read
 * afresh (as step 14.938 taught); after a broken run --reindex=BACKUP sends them again.
 */
class LinkAuthorsFromFileCommand extends Command
{
    protected $signature = 'works:link-authors-from-file
        {--data=database/data/iraq_work_authors.json : The judged file}
        {--apply : Write; without it the command only reports}
        {--limit=0 : Only the first people of each list}
        {--backup= : Where to write the backup (default storage/app/private/backups/)}
        {--revert= : Undo what a backup of this command wrote}
        {--reindex= : Send the works and people of a backup to the search index again}';

    protected $description = 'Tie works whose author is only a name to the people of a judged file, making the ones it describes';

    private const ROW = 'removed_name_row';

    private array $counts = [];

    private string $fix;

    private ProtectedColumns $guard;

    /** @var array<int, string> work id => the catalogue's hedge on its author */
    private array $hedges = [];

    public function handle(RecordCreator $creator): int
    {
        $this->counts = [];
        if ($file = $this->option('reindex')) {
            return ($lines = $this->backup($file)) === null ? self::FAILURE : $this->reindex($lines);
        }
        if ($file = $this->option('revert')) {
            return ($lines = $this->backup($file)) === null ? self::FAILURE : $this->held(fn () => $this->revert($lines));
        }
        $file = (string) $this->option('data');
        $data = json_decode((string) file_get_contents(str_starts_with($file, '/') ? $file : base_path($file)), true, flags: JSON_THROW_ON_ERROR);
        $this->fix = $data['fix'];
        $this->guard = ProtectedColumns::for(Work::class);

        return $this->held(fn () => $this->link($data, $creator));
    }

    private function link(array $data, RecordCreator $creator): int
    {
        $apply = (bool) $this->option('apply');
        $path = $this->option('backup') ?: storage_path('app/private/backups/link-authors-' . now()->format('Ymd_His') . '.jsonl');
        if ($apply) {
            @mkdir(dirname($path), 0775, true);
            if (file_put_contents($path, json_encode(['command' => $this->getName(), 'fix' => $this->fix]) . "\n") === false) {
                $this->error("Cannot write the backup {$path}.");

                return self::FAILURE;
            }
        }
        $limit = (int) $this->option('limit') ?: null;
        foreach (['links', 'people'] as $list) {
            foreach (array_slice($data[$list] ?? [], 0, $limit) as $i => $row) {
                // ssh cuts a run that is silent for ten minutes
                if ($i && $i % 200 === 0) {
                    $this->line("  … {$list} {$i} / " . count($data[$list]));
                }
                $entry = $list === 'links' ? $this->linkTo($row, $apply) : $this->makeAndLink($row, $creator, $apply);
                if ($entry && $apply) {
                    file_put_contents($path, json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
                }
            }
        }
        $this->report();
        $this->guard->printTo($this, 'work');
        $this->info($apply ? "Backup: {$path}" : 'Dry run: nothing changed.');

        return self::SUCCESS;
    }

    private function linkTo(array $row, bool $apply): ?array
    {
        $person = Person::find($this->current('people', $row['person_id']));
        if (! $person || ($person->id === $row['person_id'] && $person->name !== $row['person_name'])) {
            $this->skip($person ? 'person renamed' : 'person not found', "#{$row['person_id']} «{$row['person_name']}»", count($row['works']));

            return null;
        }
        $works = $this->open($row['works'], [$person->id]);
        if (! $works) {
            return null;
        }
        $this->count('works tied to a person of the site', count($works));
        $this->count('people of the site');

        return $apply ? DB::transaction(fn () => ['person_id' => $person->id, 'works' => $this->tie($works, $person)]) : null;
    }

    private function makeAndLink(array $row, RecordCreator $creator, bool $apply): ?array
    {
        $namesakes = Person::where('name', $row['name'])->get()->filter(fn (Person $p) => $this->sameLife($p, $row));
        $mine = $namesakes->count() === 1 && $this->madeHere($namesakes->first()) ? $namesakes->first() : null;
        $works = $this->open($row['works'], $mine ? [$mine->id] : []);
        if (! $works) {
            return null;
        }
        if ($namesakes->isNotEmpty() && ! $mine) {
            $this->skip('a person of that name and life is on the site', "«{$row['name']}» {$row['life']} = #" . $namesakes->pluck('id')->implode(', #'), count($works));

            return null;
        }
        $this->count('works tied to a new person', count($works));
        $mine || $this->count('people made');
        if (! $apply) {
            return null;
        }

        return DB::transaction(function () use ($row, $creator, $works, $mine) {
            $person = $mine ?? $this->make($row, $creator);

            return ['person_id' => $person->id, 'made' => ! $mine, 'works' => $this->tie($works, $person)];
        });
    }

    private function make(array $row, RecordCreator $creator): Person
    {
        $person = $creator->createPerson(['name' => $row['name'], 'aliases' => implode("\n", $row['aliases'] ?? []),
            'birth_year_hijri' => $row['birth'] ?? null, 'death_year_hijri' => $row['death'] ?? null, 'century_hijri' => $row['century'] ?? null]);
        // the catalogue's own words for the dates, as the seeded people have them; the model reads the death range from them
        $person->update(['life_dates_raw' => $row['life']] + (empty($row['gregorian']) ? [] : ['death_year_gregorian' => $row['gregorian']]) + (empty($row['name_ar']) ? [] : ['name_ar' => $row['name_ar'], 'name_ar_source' => Person::NAME_MODEL]));
        $log = AuditLog::where('auditable_type', Person::class)->where('auditable_id', $person->id)->where('action', 'create')->latest('id')->first();
        $log?->update(['new_values' => (array) $log->new_values + ['corpus_fix' => $this->fix]]);

        return $person;
    }

    private function sameLife(Person $person, array $row): bool
    {
        if ($person->life_dates_raw === $row['life']) {
            return true;
        }

        return ! empty($row['death']) && $person->death_year_hijri && abs($person->death_year_hijri - $row['death']) <= 1;
    }

    private function madeHere(Person $person): bool
    {
        return AuditLog::where('auditable_type', Person::class)->where('auditable_id', $person->id)->where('action', 'create')
            ->get()->contains(fn (AuditLog $log) => ($log->new_values['corpus_fix'] ?? null) === $this->fix);
    }

    /**
     * The works of the row that may be tied now; the others are counted by why not.
     *
     * @param  int[]  $people  a work that has one of these already was done before
     * @return Work[]
     */
    private function open(array $rows, array $people): array
    {
        $open = [];
        foreach ($rows as $row) {
            [$id, $name] = $row;
            $work = Work::find($this->current('works', $id));
            $label = "#{$id} «{$name}»";
            if (! $work) {
                $this->skip('work not found', $label);
            } elseif ($work->author_id !== null) {
                in_array($work->author_id, $people, true) ? $this->count('done before') : $this->skip('has another author by now', "{$label}: #{$work->author_id}");
            } elseif (isset($open[$work->id])) {
                $this->count('done before');
            } elseif (TextNormalizer::normalize((string) $work->author_name) !== TextNormalizer::normalize($name)) {
                $this->skip('author name changed', "{$label}: «{$work->author_name}»");
            } elseif (count($this->guard->strip($work->id, ['author_id' => null, 'author_name' => null])) < 2) {
                $this->skip('reviewed author kept', $label);
            } else {
                $open[$work->id] = $work;
                if (! empty($row[2])) {
                    $this->hedges[$work->id] = $row[2];
                }
            }
        }

        return $open;
    }

    /** The id a merged record's address leads to now */
    private function current(string $type, int $id): int
    {
        for ($i = 0; $i < 10 && ! DB::table($type)->where('id', $id)->exists(); $i++) {
            $next = DB::table('entity_redirects')->where(['entity_type' => $type, 'source_id' => $id])->value('target_id');
            if (! $next) {
                break;
            }
            $id = (int) $next;
        }

        return $id;
    }

    /** @param Work[] $works */
    private function tie(array $works, Person $person): array
    {
        $done = [];
        foreach ($works as $work) {
            try {
                // as an approved «پدیدآور این اثر شخص دیگری است»: a row that held only the name gives way to the person
                $result = app(ContributorRelations::class)->set($work, $person);
            } catch (ReviewedRecordLocked $e) {
                $this->skip('locked', $e->getMessage());

                continue;
            }
            if ($hedge = $this->hedges[$work->id] ?? null) {
                DB::table('work_people')->where(['work_id' => $work->id, 'person_id' => $person->id, 'role' => WorkPerson::AUTHOR])
                    ->update(['certainty' => 'doubtful', 'hedge_raw' => $hedge]);
                $this->count('of them marked doubtful');
            }
            $log = AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'verify',
                'old_values' => $result['old'] + ['author_id' => null], 'new_values' => $result['new'] + ['corpus_fix' => $this->fix]]);
            $done[] = ['id' => $work->id, 'log_id' => $log->id, 'old' => $result['old'], 'row' => $result['new'][self::ROW] ?? null];
        }

        return $done;
    }

    private function revert(array $lines): int
    {
        foreach (array_reverse($lines) as $entry) {
            DB::transaction(function () use ($entry) {
                foreach ($entry['works'] as $was) {
                    $work = Work::find($was['id']);
                    if (! $work || $work->author_id !== $entry['person_id']) {
                        $this->skip('changed since, left', "#{$was['id']}");

                        continue;
                    }
                    // the saved hook takes the person's row away and counts the person's works again
                    $work->update(['author_id' => null] + $was['old']);
                    if ($row = $was['row']) {
                        DB::table($row['table'])->insertOrIgnore(array_diff_key($row, ['table' => true]));
                    }
                    $work->unsetRelation('workPeople');
                    $work->searchable();
                    AuditLog::whereKey($was['log_id'])->delete();
                    $this->count('works untied');
                }
                $person = ($entry['made'] ?? false) ? Person::find($entry['person_id']) : null;
                if (! $person) {
                    return;
                }
                if (app(RecordRemover::class)->blockers($person)) {
                    $this->skip('new person kept, named elsewhere', "#{$person->id} «{$person->name}»");

                    return;
                }
                app(RecordRemover::class)->remove($person);
                AuditLog::where('auditable_type', Person::class)->where('auditable_id', $person->id)->where('action', 'create')->delete();
                $this->count('people removed');
            });
        }
        $this->report();

        return self::SUCCESS;
    }

    private function reindex(array $lines): int
    {
        $people = array_values(array_unique(array_column($lines, 'person_id')));
        $works = array_values(array_unique(array_merge([], ...array_map(fn ($l) => array_column($l['works'], 'id'), $lines))));
        foreach ([Person::class => $people, Work::class => $works] as $class => $ids) {
            foreach (array_chunk($ids, 200) as $chunk) {
                $class::whereIn('id', $chunk)->get()->searchable();
            }
            $this->line(sprintf('  %s: %d sent', class_basename($class), count($ids)));
        }

        return self::SUCCESS;
    }

    /** The lines of a backup this command wrote, without its head; null when it is another file */
    private function backup(string $file): ?array
    {
        $lines = array_map(fn ($l) => json_decode($l, true), is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : []);
        if (($lines[0]['command'] ?? null) !== $this->getName()) {
            $this->error("{$file}: not a backup of {$this->getName()}.");

            return null;
        }
        $this->fix = $lines[0]['fix'];

        return array_slice($lines, 1);
    }

    /** Runs $work with the search index held back: each record goes there once, at the end, as the database has it */
    private function held(callable $work): int
    {
        $held = new HeldIndexEngine;
        $driver = config('scout.driver');
        app(EngineManager::class)->forgetEngines();
        app(EngineManager::class)->extend('authors-held', fn () => $held);
        config(['scout.driver' => 'authors-held']);
        try {
            return $work();
        } finally {
            config(['scout.driver' => $driver]);
            app(EngineManager::class)->forgetEngines();
            $this->line("  search index: {$held->count()} records");
            $held->release();
        }
    }

    private function report(): void
    {
        foreach ($this->counts as $kind => $n) {
            $this->line(sprintf('  %-48s %5d', $kind, $n));
        }
    }

    private function count(string $what, int $n = 1): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + $n;
    }

    private function skip(string $why, string $label, int $n = 1): void
    {
        $this->count($why, $n);
        $this->line("  {$why}: {$label}");
    }
}
