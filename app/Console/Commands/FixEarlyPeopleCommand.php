<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Person;
use App\Models\Work;
use App\Services\PersonMerger;
use App\Suggestions\ContributorRelations;
use App\Suggestions\ReviewedLock;
use App\Suggestions\ReviewedRecordLocked;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Corrections of early authors' records judged one by one from the bibliographies Fankha cites (step 14.834, backlog
 * item 212); the evidence is beside each in the data file.
 *
 * - life_dates: a person's life dates, only while they are still the file's «from»; the year, century and range follow.
 * - authors: a work moved from one person record to its author's own. With clear_life the first record is another man's
 *   (a later scribe of the same name), so the author's dates are taken off it, only while they are the file's.
 * - merges: two records of one person; the removed one's name stays as another name, and its address leads to the kept one.
 *
 * What a reviewer decided is left alone (ReviewedLock) and listed. Safe to run again.
 */
class FixEarlyPeopleCommand extends Command
{
    protected $signature = 'people:fix-early
        {file=database/data/early_people_fixes.json : The corrections}
        {--dry-run : Report what would be written, without saving}';

    protected $description = 'Correct early authors: a death year, a work under the wrong record, a person kept twice';

    private const LIFE = ['life_dates_raw', 'birth_year_hijri', 'death_year_hijri', 'century_hijri', 'century_from', 'death_year_gregorian', 'death_from', 'death_to'];

    private array $counts = ['written' => 0, 'done before' => 0, 'left' => 0];

    private string $fix;

    public function handle(ContributorRelations $relations, PersonMerger $merger): int
    {
        $path = $this->argument('file');
        $path = is_file($path) ? $path : base_path($path);
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($data)) {
            $this->error("Data file not found or not JSON: {$path}");

            return self::FAILURE;
        }
        $this->counts = array_fill_keys(array_keys($this->counts), 0);
        $this->fix = 'step ' . $data['step'] . ' fix-early-people';

        foreach ($data['life_dates'] ?? [] as $row) {
            $person = $this->person($row['person']);
            $this->apply("life dates of {$row['person']}: {$row['from']} → {$row['to']}", match (true) {
                ! $person => 'not found',
                $person->life_dates_raw === $row['to'] => null,
                $person->life_dates_raw !== $row['from'] => "are now «{$person->life_dates_raw}»",
                default => true,
            }, fn () => $this->life($person, $row['to'], $row['gregorian'] ?? null, $row['why']));
        }

        foreach ($data['authors'] ?? [] as $row) {
            [$from, $to, $work] = [$this->person($row['from']), $this->person($row['to']), Work::find($row['work'])];
            $this->apply("author of #{$row['work']} {$row['title']}: {$row['from']} → {$row['to']}", match (true) {
                ! $from || ! $to || $work?->primary_title !== $row['title'] => 'not found',
                (int) $work->author_id === $to->id => null,
                (int) $work->author_id !== $from->id => "has author #{$work->author_id}",
                isset($row['clear_life']) && $from->life_dates_raw !== $row['clear_life'] => "the first record's dates are now «{$from->life_dates_raw}»",
                default => true,
            }, function () use ($relations, $from, $to, $work, $row) {
                $result = $relations->set($work, $to);
                AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'update',
                    'old_values' => $result['old'], 'new_values' => $result['new'] + ['corpus_fix' => $this->fix, 'why' => $row['why']]]);
                if (isset($row['clear_life'])) {
                    // the relation recounted it in another instance
                    $this->life($from->refresh(), null, null, $row['why']);
                }
            });
        }

        foreach ($data['merges'] ?? [] as $row) {
            [$removed, $kept] = [$this->person($row['removed']), $this->person($row['kept'])];
            $this->apply("merge {$row['removed']} → {$row['kept']}", match (true) {
                ! $kept => 'not found',
                ! $removed => null,
                default => true,
            }, fn () => $merger->merge($removed, $kept, null, null, ['corpus_fix' => $this->fix, 'why' => $row['why']], true));
        }

        $this->info(sprintf('%d written, %d done before, %d left%s.', $this->counts['written'], $this->counts['done before'], $this->counts['left'],
            $this->option('dry-run') ? ' (dry run)' : ''));

        return self::SUCCESS;
    }

    private function person(string $slug): ?Person
    {
        return Person::where('slug', $slug)->first();
    }

    /** One correction: $state is true to write it, null when it is done, else why it is left. */
    private function apply(string $what, true|string|null $state, callable $write): void
    {
        if ($state === true && ! $this->option('dry-run')) {
            try {
                DB::transaction($write);
            } catch (ReviewedRecordLocked $e) {
                $state = $e->getMessage();
            }
        }
        $key = match ($state) {
            true => 'written',
            null => 'done before',
            default => 'left',
        };
        $this->counts[$key]++;
        $this->line("  {$key}: {$what}" . (is_string($state) ? ": {$state}" : ''));
    }

    /** The person's life dates written anew, or taken away with every year read from them. */
    private function life(Person $person, ?string $dates, ?int $gregorian, string $why): void
    {
        $old = $person->only(self::LIFE);
        $person->fill(['life_dates_raw' => $dates, 'death_year_hijri' => null, 'century_hijri' => null, 'century_from' => null, 'death_year_gregorian' => $gregorian]);
        ReviewedLock::check($person, array_keys($person->getDirty()), 'correcting its life dates');
        // the saving hook reads the year, the century and the range from the dates
        $person->save();
        AuditLog::create(['user_id' => null, 'auditable_type' => Person::class, 'auditable_id' => $person->id, 'action' => 'update',
            'old_values' => $old, 'new_values' => $person->fresh()->only(self::LIFE) + ['corpus_fix' => $this->fix, 'why' => $why]]);
        // the works are searched and dated by their author's death
        Work::where('author_id', $person->id)->with('author')->get()->each->searchable();
    }
}
