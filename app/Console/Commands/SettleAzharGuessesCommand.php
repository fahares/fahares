<?php

namespace App\Console\Commands;

use App\Http\Controllers\Admin\AuditLogController;
use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\RecordCreator;
use App\Suggestions\RecordMerger;
use App\Suggestions\ReviewedRecordLocked;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The guessed links of the Azhar import (step 14.915), read a second time with the openings and closings of the site's
 * other copies (step 14.940). database/data/azhar_guessed_links.json names the copies by their entry number:
 *
 *   confirm  the copies are of the work they stand under: their match is verified, so ⓘ goes
 *   moves    they are of another work of the site and go there; «sure» also verifies the match, else ⓘ stays
 *   works    they are of a text the site had no work for: it is made and they go under it
 *
 * The matches are verified as one batch in the name of the reviewer who decides it (--user), as the panel's own bulk
 * verification. A copy is taken only while it is under the work it was judged under (or where a merge took that work);
 * a work of another title than the one judged, a match reviewed since and a copy whose work a reviewer set (ReviewedLock)
 * are left alone and listed.
 *
 * Without --apply it only reports. Safe to run again. --revert undoes a run from its backup, newest change first.
 */
class SettleAzharGuessesCommand extends Command
{
    protected $signature = 'fahares:settle-azhar-guesses
        {--apply : Write; without it the command only reports}
        {--user= : The reviewer\'s id, whose decision the verified matches are (needed with --apply)}
        {--data= : The data file (default database/data/azhar_guessed_links.json)}
        {--backup= : Where to write the backup (default storage/app/private/backups/)}
        {--revert= : Undo the changes of a backup this command wrote}';

    protected $description = 'Confirm, move or part the copies the Azhar import filed under a guessed work';

    private string $fix;

    /** @var Collection<int, Collection<int, object>> the source's entries of copies, by entry number */
    private Collection $entries;

    /** @var array<string, int> */
    private array $counts = ['matches verified' => 0, 'copies moved' => 0, 'works made' => 0, 'done before' => 0, 'not found' => 0,
        'elsewhere now' => 0, 'title changed' => 0, 'reviewed since' => 0, 'locked' => 0];

    /** @var list<int> the entries whose match is to be verified */
    private array $verify = [];

    private string $path;

    public function handle(RecordMerger $merger, RecordCreator $creator): int
    {
        if ($file = $this->option('revert')) {
            return $this->revert($file);
        }
        $apply = (bool) $this->option('apply');
        $user = $this->option('user') ? User::find($this->option('user')) : null;
        if ($apply && ! $user?->can('catalog_refs.review')) {
            $this->error('--apply needs --user, a reviewer of the matches.');

            return self::FAILURE;
        }
        $data = json_decode((string) file_get_contents($this->option('data') ?: database_path('data/azhar_guessed_links.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->fix = $data['fix'];
        $this->verify = [];
        $this->counts = array_fill_keys(array_keys($this->counts), 0);
        $numbers = collect([$data['confirm'], $data['moves'], $data['works']])->flatten(1)->pluck('entries')->flatten()->all();
        $this->entries = collect(array_chunk($numbers, 500))->flatMap(fn ($chunk) => DB::table('source_entries as e')->join('manuscripts as m', 'm.id', '=', 'e.citable_id')
            ->where('e.source_id', Source::where('code', 'azhar')->value('id'))->where('e.citable_type', Manuscript::class)->whereIn('e.entry_number', $chunk)
            ->get(['e.id', 'e.entry_number', 'e.origin', 'e.status', 'm.id as copy', 'm.work_id']))->groupBy('entry_number');
        $this->path = $this->option('backup') ?: storage_path('app/private/backups/settle-azhar-guesses-' . now()->format('Ymd_His') . '.jsonl');
        if ($apply) {
            @mkdir(dirname($this->path), 0775, true);
            file_put_contents($this->path, json_encode(['command' => $this->getName(), 'fix' => $this->fix]) . "\n");
        }

        foreach ($data['confirm'] as $row) {
            $label = "#{$row['work']} {$row['title']}";
            if (! $work = $this->judged($row['work'], $row['title'], $label)) {
                continue;
            }
            foreach ($this->copies($row['entries'], $work->id, null, $label) as $entry) {
                $this->sure($entry, $label);
            }
        }
        foreach ($data['moves'] as $row) {
            $label = "#{$row['from']} {$row['from_title']} → #{$row['to']} {$row['to_title']}";
            $from = $this->judged($row['from'], $row['from_title'], $label);
            $to = $from ? $this->judged($row['to'], $row['to_title'], $label) : null;
            if ($to) {
                $this->move($this->copies($row['entries'], $from->id, $to->id, $label, $row['sure']), $to, $row['sure'], $merger, $apply, $label);
            }
        }
        foreach ($data['works'] as $row) {
            $label = "#{$row['from']} {$row['from_title']} → new: {$row['title']}";
            if (! $from = $this->judged($row['from'], $row['from_title'], $label)) {
                continue;
            }
            // made by an earlier run, whose log names the step and the first of its entries
            $made = AuditLog::where('auditable_type', Work::class)->where('action', 'create')->where('new_values->corpus_fix', $this->fix)
                ->where('new_values->azhar_entry', $row['entries'][0])->latest('id')->value('auditable_id');
            $made = $made ? Work::find($made) : null;
            $copies = $this->copies($row['entries'], $from->id, $made?->id, $label, true);
            if (! $copies) {
                continue;
            }
            if (! $made) {
                $this->counts['works made']++;
                $made = $apply ? $this->make($row, $creator) : null;
            }
            $this->move($copies, $made, true, $merger, $apply, $label);
        }

        $this->counts['matches verified'] = count($this->verify);
        if ($apply && $this->verify) {
            $batch = SourceEntry::bulkVerify(SourceEntry::whereIn('id', $this->verify), $user, ['rule' => 'azhar-second-reading', 'step' => $this->fix]);
            $this->keep(['batch' => $batch->id]);
            $this->line("Verified as batch #{$batch->id}.");
        }
        foreach ($this->counts as $kind => $n) {
            $this->line(sprintf('  %-18s %5d', $kind, $n));
        }
        $this->info($apply ? "Backup: {$this->path}" : 'Dry run: nothing changed.');

        return self::SUCCESS;
    }

    /** The work judged, or the one a merge took it into; null (and listed) when it is gone or has another title now */
    private function judged(int $id, string $title, string $label): ?Work
    {
        $seen = [];
        while (! ($work = Work::find($id)) && ! isset($seen[$id])) {
            $seen[$id] = true;
            $id = (int) (DB::table('entity_redirects')->where(['entity_type' => 'works', 'source_id' => $id])->value('target_id') ?? $id);
        }
        if ($work && ($seen || $work->primary_title === $title)) {
            return $work;
        }
        $this->skip($work ? 'title changed' : 'not found', $label);

        return null;
    }

    /**
     * The entries whose copies are still under the work they were judged under
     *
     * @return list<object>
     */
    private function copies(array $numbers, int $under, ?int $goal, string $label, bool $sure = false): array
    {
        $found = [];
        foreach ($numbers as $number) {
            $rows = $this->entries[$number] ?? collect();
            if ($rows->count() !== 1) {
                $this->skip('not found', "entry {$number}: {$label}");
            } elseif ($goal && (int) $rows[0]->work_id === $goal) {
                // moved by a run that broke off before its batch: the match is still to be verified
                $sure && $rows[0]->status === SourceEntry::STATUS_UNVERIFIED ? $this->sure($rows[0], $label) : $this->skip('done before', '', true);
            } elseif ((int) $rows[0]->work_id !== $under) {
                $this->skip('elsewhere now', "entry {$number}, copy #{$rows[0]->copy}: {$label}");
            } else {
                $found[] = $rows[0];
            }
        }

        return $found;
    }

    /** Its match is to be verified, if it still waits for a reviewer */
    private function sure(object $entry, string $label): void
    {
        if ($entry->origin !== SourceEntry::ORIGIN_MATCH) {
            return;
        }
        if ($entry->status === SourceEntry::STATUS_UNVERIFIED) {
            $this->verify[] = (int) $entry->id;
        } else {
            $this->skip($entry->status === SourceEntry::STATUS_VERIFIED ? 'done before' : 'reviewed since', "entry {$entry->entry_number}: {$label}", $entry->status === SourceEntry::STATUS_VERIFIED);
        }
    }

    /** @param  list<object>  $entries */
    private function move(array $entries, ?Work $to, bool $sure, RecordMerger $merger, bool $apply, string $label): void
    {
        $touched = [];
        foreach ($entries as $entry) {
            if ($entry->status === SourceEntry::STATUS_REJECTED || ($entry->origin === SourceEntry::ORIGIN_MATCH && $entry->status !== SourceEntry::STATUS_UNVERIFIED)) {
                $this->skip('reviewed since', "entry {$entry->entry_number}: {$label}");

                continue;
            }
            if ($apply) {
                $copy = Manuscript::findOrFail($entry->copy);
                try {
                    $log = DB::transaction(function () use ($merger, $copy, $to) {
                        $result = $merger->moveManuscript($copy, $to);

                        return AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'verify',
                            'old_values' => $result['old'], 'new_values' => $result['new'] + ['corpus_fix' => $this->fix]]);
                    });
                } catch (ReviewedRecordLocked $e) {
                    $this->skip('locked', "entry {$entry->entry_number}: {$label}: {$e->getMessage()}");

                    continue;
                }
                $this->keep(['log' => $log->id]);
                $copy->searchable();
                $touched += [(int) $entry->work_id => true, $to->id => true];
            }
            $this->counts['copies moved']++;
            $sure && $this->sure($entry, $label);
        }
        $touched && Work::whereKey(array_keys($touched))->searchable();
    }

    private function make(array $row, RecordCreator $creator): Work
    {
        [$work, $log] = DB::transaction(function () use ($row, $creator) {
            $work = $creator->createWork(['title' => $row['title'], 'author_id' => isset($row['author_slug']) ? Person::where('slug', $row['author_slug'])->value('id') : null,
                'author_name' => $row['author'] ?? null, 'subject_summary' => $row['subject'] ?? null, 'language_summary' => $row['language'] ?? null]);
            $log = AuditLog::where(['auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'create'])->latest('id')->firstOrFail();
            $log->update(['new_values' => $log->new_values + ['corpus_fix' => $this->fix, 'azhar_entry' => $row['entries'][0]]]);

            return [$work, $log];
        });
        $this->keep(['log' => $log->id]);

        return $work;
    }

    private function keep(array $line): void
    {
        file_put_contents($this->path, json_encode($line) . "\n", FILE_APPEND);
    }

    private function skip(string $why, string $label, bool $quiet = false): void
    {
        $this->counts[$why]++;
        $quiet || $this->warn("  {$why}: {$label}");
    }

    /** Each change undone as the panel's history undoes it, the newest first */
    private function revert(string $file): int
    {
        $lines = is_file($file) ? array_map(fn ($l) => json_decode($l, true), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
        if (($lines[0]['command'] ?? null) !== $this->getName()) {
            $this->error("{$file}: not a backup of {$this->getName()}.");

            return self::FAILURE;
        }
        $done = $left = 0;
        foreach (array_reverse(array_slice($lines, 1)) as $line) {
            try {
                if (isset($line['batch'])) {
                    [$reverted, $kept] = SourceEntry::revertBulkVerify(AuditLog::findOrFail($line['batch']));
                    $this->line("matches put back: {$reverted}, reviewed since: {$kept}");
                } else {
                    $log = AuditLog::findOrFail($line['log']);
                    if ($log->isRolledBack() || ($log->action === 'verify' && Manuscript::find($log->auditable_id)?->work_id !== $log->new_values['work_id'])) {
                        throw new \RuntimeException('changed since');
                    }
                    DB::transaction(fn () => app(AuditLogController::class)->undo($log, request()));
                }
                $done++;
            } catch (\Exception $e) {
                $left++;
                $this->warn('  ' . json_encode($line) . ": {$e->getMessage()}");
            }
        }
        $this->info("{$done} changes undone, {$left} left.");

        return self::SUCCESS;
    }
}
