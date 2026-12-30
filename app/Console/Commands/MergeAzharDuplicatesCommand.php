<?php

namespace App\Console\Commands;

use App\Http\Controllers\Admin\AuditLogController;
use App\Models\AuditLog;
use App\Models\Person;
use App\Models\Work;
use App\Suggestions\ContributorRelations;
use App\Suggestions\MergeComparison;
use App\Suggestions\RecordMerger;
use App\Suggestions\ReviewedRecordLocked;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Works entered twice by the import of the Azhar catalogue (step 14.929). The catalogue gives copies of one text under
 * different titles, so the import (step 14.915) made a work of each title, or a second work of a text the site had.
 * The pairs were judged from title, author, incipit and subject; the sure ones are
 * database/data/azhar_duplicate_works.json, each with the ids and titles of the two works as they were judged.
 *
 * Each removed work goes into the kept one through RecordMerger, as the panel's merge: its copies, titles, subjects
 * and entries move and its address leads to the kept work. A pair is left alone and listed when a work is gone or has
 * another title than the one judged, when a reviewer corrected a column the merge would change (ReviewedLock), or when
 * two copies would become one (same library and shelfmark), which this list did not judge. The works that were on the
 * site before the Azhar import (older) are taken only with --older.
 *
 * Unlike the panel's defaults, a field the two give differently stays as the kept work has it and makes no
 * alternative reading: the two spell one author's name, or name one subject, in their own ways. Where the pair truly
 * names two authors (author_differs) the removed work's is kept as a reading. A kept work whose author has no person
 * record takes the removed work's link, with its own wording of the name, so the work stays on the author's page.
 *
 * Without --apply it only reports. Safe to run again. --revert undoes a run from its backup, newest merge first.
 */
class MergeAzharDuplicatesCommand extends Command
{
    protected $signature = 'fahares:merge-azhar-duplicates
        {--apply : Merge; without it the command only reports}
        {--older : Only the pairs whose removed work was on the site before the Azhar import}
        {--limit=0 : Only the first pairs}
        {--data= : The data file (default database/data/azhar_duplicate_works.json)}
        {--backup= : Where to write the backup (default storage/app/private/backups/)}
        {--revert= : Undo the merges of a backup this command wrote}';

    protected $description = 'Merge the works the Azhar import entered twice';

    private const FIX = 'step 14.929 merge-azhar-duplicates';

    public function handle(RecordMerger $merger): int
    {
        if ($file = $this->option('revert')) {
            return $this->revert($file);
        }
        $pairs = json_decode((string) file_get_contents($this->option('data') ?: database_path('data/azhar_duplicate_works.json')), true)['merges'];
        $pairs = array_values(array_filter($pairs, fn ($p) => ! empty($p['older']) === (bool) $this->option('older')));
        if ($limit = (int) $this->option('limit')) {
            $pairs = array_slice($pairs, 0, $limit);
        }
        $apply = (bool) $this->option('apply');
        $path = $this->option('backup') ?: storage_path('app/private/backups/merge-azhar-duplicates-' . now()->format('Ymd_His') . '.jsonl');
        if ($apply) {
            @mkdir(dirname($path), 0775, true);
            file_put_contents($path, json_encode(['command' => $this->getName(), 'fix' => self::FIX]) . "\n");
        }
        $counts = ['merged' => 0, 'copies moved' => 0, 'authors linked' => 0, 'readings' => 0, 'done before' => 0, 'not found' => 0, 'title changed' => 0, 'copies would fold' => 0, 'locked' => 0];

        foreach ($pairs as $i => $pair) {
            // ssh cuts a run that is silent for ten minutes
            if ($i && $i % 50 === 0) {
                $this->line("  … {$i} / " . count($pairs));
            }
            $label = "#{$pair['remove']} {$pair['remove_title']} → #{$pair['keep']} {$pair['keep_title']}";
            $removed = Work::find($pair['remove']);
            $kept = Work::find($pair['keep']);
            if (! $removed || ! $kept) {
                $done = $kept && DB::table('entity_redirects')->where(['entity_type' => 'works', 'source_id' => $pair['remove'], 'target_id' => $kept->id])->exists();
                $this->skip($counts, $done ? 'done before' : 'not found', $label, $done);

                continue;
            }
            if ($removed->primary_title !== $pair['remove_title'] || $kept->primary_title !== $pair['keep_title']) {
                $this->skip($counts, 'title changed', $label);

                continue;
            }
            $preview = $merger->preview($removed, $kept);
            if ($preview['folded']) {
                $this->skip($counts, 'copies would fold', "{$label} ({$preview['folded']})");

                continue;
            }
            if (! $apply) {
                $counts['merged']++;
                $counts['copies moved'] += $preview['moved'];

                continue;
            }
            try {
                $entry = DB::transaction(function () use ($merger, $removed, $kept, $pair) {
                    $sourceId = $removed->id;
                    $author = $removed->author_id && ! $kept->author_id && empty($pair['author_differs']) ? $removed->author_id : null;
                    $result = $merger->mergeWork($removed, $kept, $this->choices($removed, $kept, ! empty($pair['author_differs'])));
                    $log = AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $kept->id, 'action' => 'merge',
                        'old_values' => ['source_id' => $sourceId] + $result, 'new_values' => ['target_id' => $kept->id, 'corpus_fix' => self::FIX]]);

                    return ['source_id' => $sourceId, 'target_id' => $kept->id, 'log_id' => $log->id, 'result' => $result,
                        'author' => $author ? $this->linkAuthor($kept->fresh(), $author) : null];
                });
            } catch (ReviewedRecordLocked $e) {
                $this->skip($counts, 'locked', "{$label}: {$e->getMessage()}");

                continue;
            }
            file_put_contents($path, json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
            $counts['merged']++;
            $counts['copies moved'] += count($entry['result']['moved_manuscript_ids']);
            $counts['authors linked'] += $entry['author'] ? 1 : 0;
            $counts['readings'] += count($entry['result']['fields']['reading_ids']);
        }

        foreach ($counts as $kind => $n) {
            $this->line(sprintf('  %-18s %5d', $kind, $n));
        }
        $this->info($apply ? "Backup: {$path}" : 'Dry run: nothing changed.');

        return self::SUCCESS;
    }

    /** @return array<string, string> the choices that differ from the panel's defaults */
    private function choices(Work $removed, Work $kept, bool $authorDiffers): array
    {
        // a transliteration is of its own title
        $choices = ['transliteration' => MergeComparison::KEEP];
        foreach (MergeComparison::rows($removed, $kept) as $row) {
            if ($row['default'] === MergeComparison::READING && ! ($authorDiffers && $row['key'] === 'author_name')) {
                $choices[$row['key']] = MergeComparison::KEEP;
            }
        }

        return $choices;
    }

    /** The removed work's author, on the kept work that has only a name; null when the merge itself brought the link */
    private function linkAuthor(Work $kept, int $personId): ?array
    {
        $person = Person::find($personId);
        if (! $person || $kept->author_id) {
            return null;
        }
        $change = app(ContributorRelations::class)->set($kept, $person);
        $log = AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $kept->id, 'action' => 'corpus_update',
            'old_values' => $change['old'], 'new_values' => $change['new'] + ['corpus_fix' => self::FIX]]);

        return ['person_id' => $personId, 'log_id' => $log->id, 'old' => $change['old'], 'row' => $change['new']['removed_name_row'] ?? null];
    }

    /** Before the merge itself is undone. Left as it is when the author was changed since. */
    private function unlinkAuthor(array $merge): void
    {
        $link = $merge['author'];
        $kept = Work::find($merge['target_id']);
        if (! $kept || (int) $kept->author_id !== (int) $link['person_id']) {
            return;
        }
        // the saved hook takes the person's row away and counts the person's works again
        $kept->update(['author_id' => null] + $link['old']);
        if ($row = $link['row']) {
            DB::table($row['table'])->insertOrIgnore(array_diff_key($row, ['table' => 0]));
        }
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $kept->id, 'action' => 'corpus_update',
            'old_values' => ['author_id' => $link['person_id']], 'new_values' => $link['old'] + ['rolled_back_log_id' => $link['log_id'], 'corpus_fix' => self::FIX . ' --revert']]);
    }

    private function skip(array &$counts, string $why, string $label, bool $quiet = false): void
    {
        $counts[$why]++;
        if (! $quiet) {
            $this->warn("  {$why}: {$label}");
        }
    }

    /** Each merge undone as the panel's history undoes it, the newest first */
    private function revert(string $file): int
    {
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        if ((json_decode($lines[0] ?? '', true)['command'] ?? null) !== $this->getName()) {
            $this->error("{$file}: not a backup of {$this->getName()}.");

            return self::FAILURE;
        }
        $done = $left = 0;
        foreach (array_reverse(array_slice($lines, 1)) as $i => $line) {
            if ($i && $i % 50 === 0) {
                $this->line("  … {$i} / " . (count($lines) - 1));
            }
            $merge = json_decode($line, true);
            $log = AuditLog::find($merge['log_id']);
            if (! $log || $log->isRolledBack() || Work::whereKey($merge['source_id'])->exists()) {
                $left++;
                $this->warn("  #{$merge['source_id']} → #{$merge['target_id']}: already split.");

                continue;
            }
            try {
                DB::transaction(function () use ($merge, $log) {
                    $merge['author'] && $this->unlinkAuthor($merge);
                    app(AuditLogController::class)->undo($log, request());
                });
                $done++;
            } catch (\Exception $e) {
                $left++;
                $this->warn("  #{$merge['source_id']} → #{$merge['target_id']}: {$e->getMessage()}");
            }
        }
        $this->info("{$done} merges undone, {$left} left.");

        return self::SUCCESS;
    }
}
