<?php

namespace App\Console\Commands;

use App\Models\Property;
use App\Statements\Readers\RecordFill;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills the statement model with what the records' own columns say today of one property (backlog item 206, step
 * 14.803): for every copy the attestations read from its columns are brought in step with the columns. A second run
 * writes nothing; a run that stopped goes on with --from. The statements are built afterwards by statements:rebuild.
 *
 * @reviewed-ok writes the statement model's tables only (attestations, their qualifiers, entities), never a record's
 * columns: it reads manuscripts, manuscript_people and people
 */
class FillStatementsCommand extends Command
{
    protected $signature = 'statements:fill
        {property : The property to fill (scribe)}
        {--from= : Start at this manuscript id}
        {--to= : Stop after this manuscript id}
        {--limit= : Read at most this many copies}
        {--chunk=1000 : Copies read at a time}
        {--catalogue= : Read the own lines of this library catalogue again (sources.code), not the columns of the records}
        {--reader= : The reader of the catalogue, when its code does not name it (golpayegani, masjid-azam)}
        {--reviewed : The decisions made before the model: changes of the scribe by reviewers, and the scribes kept from merged records}
        {--dry-run : Count what would be written and write nothing}';

    protected $description = 'Attest what the records\' columns say of a property, in step with the columns';

    public function handle(RecordFill $fill): int
    {
        if ($this->argument('property') !== 'scribe') {
            $this->error('Only «scribe» can be filled yet.');

            return self::FAILURE;
        }
        if (! Property::query()->where('key', 'scribe')->exists()) {
            $this->error('The properties table has no «scribe»: run statements:sync-properties first.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        if ($this->option('catalogue')) {
            return $this->catalogue($dry);
        }
        if ($this->option('reviewed')) {
            $fill = new \App\Statements\Readers\ReviewedFill();
            $refused = [];
            foreach (['decisions', 'alternatives', 'autographs', 'readings'] as $part) {
                $tally = $fill->{$part}($dry);
                $refused += $tally['refused'];
                $this->info(($dry ? '[dry run] ' : '') . $part . ': ' . collect($tally)->except('refused')->map(fn ($n, $k) => "{$n} {$k}")->implode(', ')
                    . ', ' . count($tally['refused']) . ' refused.');
            }
            foreach ($refused as $id => $why) {
                $this->warn("refused, {$id}: {$why}");
            }

            return $refused === [] ? self::SUCCESS : self::FAILURE;
        }
        $total = ['copies' => 0, 'kept' => 0, 'added' => 0, 'retracted' => 0, 'echoed' => 0, 'refused' => []];
        $last = max(0, (int) $this->option('from') - 1);
        $limit = $this->option('limit') === null ? PHP_INT_MAX : (int) $this->option('limit');
        $started = microtime(true);

        while ($total['copies'] < $limit) {
            $ids = DB::table('manuscripts')->where('id', '>', $last)
                ->when($this->option('to'), fn ($q, $to) => $q->where('id', '<=', (int) $to))
                ->orderBy('id')->limit(min((int) $this->option('chunk'), $limit - $total['copies']))->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $tally = $fill->scribes($ids, $dry);
            foreach (['copies', 'kept', 'added', 'retracted', 'echoed'] as $key) {
                $total[$key] += $tally[$key];
            }
            $total['refused'] += $tally['refused'];
            $last = $ids->last();
            $this->line(sprintf('%d copies, up to %d: %d kept, %d added, %d retracted, %d refused (%.0fs)', $total['copies'], $last,
                $total['kept'], $total['added'], $total['retracted'], count($total['refused']), microtime(true) - $started));
        }

        foreach (array_slice($total['refused'], 0, 20, true) as $id => $why) {
            $this->warn("refused, copy {$id}: {$why}");
        }
        $this->info(sprintf('%s%d copies: %d kept, %d added, %d retracted, %d refused.%s', $dry ? '[dry run] ' : '', $total['copies'], $total['kept'],
            $total['added'], $total['retracted'], count($total['refused']), $total['copies'] ? ' To go on from here: --from=' . ($last + 1) : ''));
        if ($total['echoed']) {
            $this->line("{$total['echoed']} copy(ies) whose columns hold what the statements give were not read back as the record's saying.");
        }

        return $total['refused'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /** The attestations of one catalogue, from its own lines: --from, --to and --limit go by entry id. */
    private function catalogue(bool $dry): int
    {
        $source = \App\Models\Source::query()->where('code', $this->option('catalogue'))->first();
        $reader = $this->option('reader') ?: (ReadCopyLinesCommand::BY_CODE[$this->option('catalogue')] ?? null);
        if (! $source || ! isset(ReadCopyLinesCommand::READERS[$reader])) {
            $this->error($source ? 'Name the reader with --reader (' . implode(', ', array_keys(ReadCopyLinesCommand::READERS)) . ')' : 'No source ' . $this->option('catalogue'));

            return self::FAILURE;
        }
        $fill = new \App\Statements\Readers\CatalogueFill();
        $total = ['entries' => 0, 'said' => 0, 'kept' => 0, 'added' => 0, 'retracted' => 0, 'refused' => []];
        $last = max(0, (int) $this->option('from') - 1);
        $limit = $this->option('limit') === null ? PHP_INT_MAX : (int) $this->option('limit');

        while ($total['entries'] < $limit) {
            $ids = DB::table('source_entries')->where('source_id', $source->id)->where('id', '>', $last)
                ->when($this->option('to'), fn ($q, $to) => $q->where('id', '<=', (int) $to))
                ->orderBy('id')->limit(min((int) $this->option('chunk'), $limit - $total['entries']))->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $tally = $fill->scribes($source, $reader, $ids, $dry);
            foreach (['said', 'kept', 'added', 'retracted'] as $key) {
                $total[$key] += $tally[$key];
            }
            $total['entries'] += $ids->count();
            $total['refused'] += $tally['refused'];
            $last = $ids->last();
        }

        foreach (array_slice($total['refused'], 0, 20, true) as $id => $why) {
            $this->warn("refused, entry {$id}: {$why}");
        }
        $this->info(sprintf('%s%d entries, %d say something of the scribe: %d kept, %d added, %d retracted, %d refused.%s', $dry ? '[dry run] ' : '',
            $total['entries'], $total['said'], $total['kept'], $total['added'], $total['retracted'], count($total['refused']),
            $total['entries'] ? ' To go on from here: --from=' . ($last + 1) : ''));

        return $total['refused'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
