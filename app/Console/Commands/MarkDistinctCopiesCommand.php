<?php

namespace App\Console\Commands;

use App\Models\Manuscript;
use App\Support\EntryColumns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Sets metadata.is_distinct_work on the copies Fankha lists under a «غیر همانند» entry (backlog item 12, step
 * 14.479): each is a text of its own that shares the entry's title, and the copy's page shows it («اثر متمایز»). The
 * loader never carried the parser's flag over, so only the few copies of the vol. 34 addenda merge (step 9.2) had it.
 *
 * The decision file is written by the corpus script fankha_v2_distinct_copies_export.py from parser v2 and the
 * production copy: {"copies": [{"id", "volume", "shelfmark", "v2"}]}. A copy is matched on the site by its id and
 * checked by its stable key, the Fankha volume of its entry and its shelfmark; one whose key differs (merged away,
 * moved or renumbered since the file was made) is left alone and listed. The flag is only ever added. Each copy
 * written gets an AuditLog corpus_update. Every copy's outcome goes to the log file (TSV). Safe to run again.
 */
class MarkDistinctCopiesCommand extends Command
{
    protected $signature = 'fahares:mark-distinct-copies
        {--file= : Decision file (database/data/fankha_distinct_copies_20261130.json)}
        {--log= : The TSV log of every copy (default storage/logs/mark-distinct-copies-<time>.tsv)}
        {--apply : Write; without it the command only counts}';

    protected $description = 'Flag the copies listed under a «غیر همانند» entry as distinct works (metadata.is_distinct_work)';

    public const FIX = 'item12_distinct_work';

    public function handle(): int
    {
        $path = $this->option('file') ?: database_path('data/fankha_distinct_copies_20261130.json');
        $plan = File::exists($path) ? json_decode(File::get($path), true) : null;
        if (! is_array($plan['copies'] ?? null)) {
            $this->error("Decision file missing or invalid: {$path}");

            return self::FAILURE;
        }
        foreach ($plan['copies'] as $i => $c) {
            if (! isset($c['id'], $c['volume']) || ! array_key_exists('shelfmark', $c)) {
                $this->error("Record {$i}: no id, volume or shelfmark.");

                return self::FAILURE;
            }
        }
        $apply = (bool) $this->option('apply');
        $logPath = $this->option('log') ?: storage_path('logs/mark-distinct-copies-' . now()->format('Ymd-His') . '.tsv');
        File::ensureDirectoryExists(dirname($logPath));
        $log = fopen($logPath, 'w');
        fwrite($log, "id\tvolume\tshelfmark\tv2\toutcome\n");

        $counts = ['set' => 0, 'already' => 0, 'skipped: no such copy' => 0, 'skipped: another volume or shelfmark' => 0];
        foreach (array_chunk($plan['copies'], 1000) as $chunk) {
            $rows = EntryColumns::query('manuscripts', ['id', 'volume_number', 'shelfmark', 'metadata'])
                ->whereIn('manuscripts.id', array_column($chunk, 'id'))->get()->keyBy('id');
            $set = [];
            foreach ($chunk as $c) {
                $row = $rows[(int) $c['id']] ?? null;
                $outcome = match (true) {
                    ! $row => 'skipped: no such copy',
                    (int) $row->volume_number !== (int) $c['volume'] || self::shelf($row->shelfmark) !== self::shelf($c['shelfmark']) => 'skipped: another volume or shelfmark',
                    (bool) (json_decode($row->metadata ?? 'null', true)['is_distinct_work'] ?? false) => 'already',
                    default => 'set',
                };
                $counts[$outcome]++;
                $outcome === 'set' && $set[] = (int) $c['id'];
                fwrite($log, implode("\t", [$c['id'], $c['volume'], self::shelf($c['shelfmark']), $c['v2'] ?? '', $outcome]) . "\n");
            }
            if ($apply && $set) {
                DB::transaction(function () use ($set) {
                    DB::table('manuscripts')->whereIn('id', $set)->update([
                        'metadata' => DB::raw("JSON_SET(COALESCE(metadata, '{}'), '$.is_distinct_work', true)"),
                        'updated_at' => now(),
                    ]);
                    $now = now();
                    DB::table('audit_logs')->insert(array_map(fn (int $id) => [
                        'user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $id, 'action' => 'corpus_update',
                        'old_values' => json_encode(['metadata.is_distinct_work' => null]),
                        'new_values' => json_encode(['metadata.is_distinct_work' => true, 'corpus_fix' => self::FIX]),
                        'created_at' => $now,
                    ], $set));
                });
            }
        }
        fclose($log);

        foreach ($counts as $kind => $count) {
            $this->line(sprintf('  %-40s %7d', $kind, $count));
        }
        $this->info(($apply ? 'Flagged ' : 'Would flag ') . $counts['set'] . ' copies. Log: ' . $logPath);

        return self::SUCCESS;
    }

    private static function shelf(?string $s): string
    {
        return trim((string) $s);
    }
}
