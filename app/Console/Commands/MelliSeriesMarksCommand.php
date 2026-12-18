<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Library;
use App\Models\Manuscript;
use App\Suggestions\ProtectedColumns;
use App\Support\DerivedData;
use App\Support\MelliSeries;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The series mark of the National Library in Tehran in its copies' shelfmarks (step 14.720): «2897/1» of the Persian
 * series becomes «2897/1-ف», «2897» of the Arabic one «2897-ع», as the library's catalogue prints them. Fankha prints
 * the number bare; step 14.416 kept the shelfmark so and put the mark in the volume key only, and the user chose, on
 * 27 Azar 1405, to have it in the shelfmark itself, so a shelfmark names one book without a rule beside it.
 *
 * A copy takes the mark only where MelliSeries::series() is sure of it: its Fankha text cites a volume of the
 * library's catalogue, its shelfmark is a number or a number with a part, and the number is one that volume describes.
 * A copy whose number lies outside its volume's range is listed (--list) and left. A shelfmark a reviewer corrected
 * (ProtectedColumns) is left. The shelfmark, its sort key and its volume key are written with the query builder, each
 * with an AuditLog «update»; the copies are then indexed again. fahares:fill-collection-keys and
 * fahares:link-plain-volumes bring the volume records in line afterwards.
 *
 * Without --apply it only reports. Safe to run again: a shelfmark with its mark is passed over. --revert undoes a run.
 */
class MelliSeriesMarksCommand extends Command
{
    protected $signature = 'fahares:melli-series-marks
        {--apply : Write the marks; without it the command only reports}
        {--backup= : Where to write the backup (default storage/app/private/backups/)}
        {--list= : Write the copies left out (outside their volume\'s range, protected) to this TSV file}
        {--revert= : Undo the changes of a backup this command wrote}';

    protected $description = 'Put the National Library\'s series mark («ف», «ع») in its copies\' shelfmarks (step 14.720)';

    private const FIX = 'step 14.720 melli-series-marks';

    public function handle(): int
    {
        if ($file = $this->option('revert')) {
            return $this->revert($file);
        }
        $library = Library::where('slug', MelliSeries::LIBRARY_SLUG)->value('id');
        if (! $library) {
            $this->error('The National Library in Tehran is not on the site.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $guard = ProtectedColumns::for(Manuscript::class);
        $counts = array_fill_keys(['marked ف', 'marked ع', 'has a mark', 'no volume', 'outside range', 'not a number', 'protected'], 0);
        $writes = [];
        $left = [];

        $rows = DB::table('manuscripts')
            ->leftJoin('source_entries', fn ($j) => $j->on('source_entries.legacy_id', '=', 'manuscripts.id')->where('source_entries.legacy_type', 'manuscript'))
            ->where('manuscripts.library_id', $library)
            ->orderBy('manuscripts.id')
            ->get(['manuscripts.id', 'manuscripts.shelfmark', 'manuscripts.collection_key', 'source_entries.copy_text']);
        foreach ($rows as $row) {
            $shelfmark = trim((string) $row->shelfmark);
            if (MelliSeries::mark($shelfmark) !== null) {
                $counts['has a mark']++;

                continue;
            }
            $volume = MelliSeries::catalogueVolume($row->copy_text);
            if ($volume === null || ! isset(MelliSeries::RANGES[$volume])) {
                $counts['no volume']++;

                continue;
            }
            if (! preg_match('~^[\d۰-۹]+(?:\s*/\s*[\d۰-۹]+)?$~u', $shelfmark)) {
                $counts['not a number']++;

                continue;
            }
            $series = MelliSeries::series($row->copy_text, $shelfmark);
            if ($series === null) {
                $counts['outside range']++;
                $left[] = [$row->id, $shelfmark, $volume, 'outside range ' . implode('-', MelliSeries::RANGES[$volume])];

                continue;
            }
            if ($guard->strip($row->id, ['shelfmark' => true]) === []) {
                $counts['protected']++;
                $left[] = [$row->id, $shelfmark, $volume, 'protected'];

                continue;
            }
            $new = $shelfmark . '-' . $series;
            $writes[] = ['id' => $row->id, 'old' => ['shelfmark' => $row->shelfmark, 'shelfmark_key' => mb_substr((string) $row->shelfmark, 0, 100), 'collection_key' => $row->collection_key],
                'new' => ['shelfmark' => $new, 'shelfmark_key' => mb_substr($new, 0, 100), 'collection_key' => Manuscript::resolvedCollectionKey($new, $row->copy_text, $row->collection_key)]];
            $counts['marked ' . $series]++;
        }

        foreach ($counts as $kind => $n) {
            $this->line(sprintf('  %-14s %6d', $kind, $n));
        }
        if ($list = $this->option('list')) {
            file_put_contents($list, implode("\n", array_map(fn ($r) => implode("\t", $r), array_merge([['id', 'shelfmark', 'volume', 'why']], $left))) . "\n");
            $this->line("Left out: {$list}");
        }
        if (! $apply) {
            $this->info('Dry run: nothing changed.');

            return self::SUCCESS;
        }
        if (! $writes) {
            $this->info('Nothing to change.');

            return self::SUCCESS;
        }

        $path = $this->option('backup') ?: storage_path('app/private/backups/melli-series-marks-' . now()->format('Ymd_His') . '.json');
        @mkdir(dirname($path), 0775, true);
        $backup = ['command' => $this->getName(), 'copies' => []];
        foreach (array_chunk($writes, 500) as $chunk) {
            DB::transaction(function () use ($chunk, &$backup) {
                foreach ($chunk as $w) {
                    DB::table('manuscripts')->where('id', $w['id'])->update($w['new'] + ['updated_at' => now()]);
                    $log = AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $w['id'], 'action' => 'update',
                        'old_values' => ['shelfmark' => $w['old']['shelfmark']], 'new_values' => ['shelfmark' => $w['new']['shelfmark'], 'corpus_fix' => self::FIX]]);
                    $backup['copies'][] = ['id' => $w['id'], 'old' => $w['old'], 'new' => $w['new'], 'log_id' => $log->id];
                }
            });
            file_put_contents($path, json_encode($backup, JSON_UNESCAPED_UNICODE));
        }
        $this->info(sprintf('Marked %d shelfmarks. Backup: %s', count($writes), $path));
        DerivedData::syncCopies(array_column($writes, 'id'), $this);
        $this->line('Next: fahares:fill-collection-keys --apply, then fahares:link-plain-volumes --apply.');

        return self::SUCCESS;
    }

    private function revert(string $file): int
    {
        $backup = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (($backup['command'] ?? null) !== $this->getName()) {
            $this->error("{$file}: not a backup of {$this->getName()}.");

            return self::FAILURE;
        }
        $done = 0;
        foreach (array_chunk($backup['copies'], 500) as $chunk) {
            DB::transaction(function () use ($chunk, &$done) {
                foreach ($chunk as $c) {
                    // only a shelfmark still as this command wrote it
                    $n = DB::table('manuscripts')->where('id', $c['id'])->where('shelfmark', $c['new']['shelfmark'])->update($c['old'] + ['updated_at' => now()]);
                    if ($n) {
                        AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $c['id'], 'action' => 'update',
                            'old_values' => ['shelfmark' => $c['new']['shelfmark']], 'new_values' => ['shelfmark' => $c['old']['shelfmark'], 'corpus_fix' => self::FIX . ' (revert)']]);
                        $done++;
                    }
                }
            });
        }
        DerivedData::syncCopies(array_column($backup['copies'], 'id'), $this);
        $this->info("Reverted {$done} of " . count($backup['copies']) . ' shelfmarks.');

        return self::SUCCESS;
    }
}
