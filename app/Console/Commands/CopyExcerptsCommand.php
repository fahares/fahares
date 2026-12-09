<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Work;
use App\Support\CopyExcerpts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Makes each copy's incipits and explicits rows of text_excerpts (backlog item 177, step 14.544), from the lists in
 * manuscripts.metadata («incipits», «explicits») and the columns beside them, as CopyExcerpts::merge() reads them
 * together; then the lists leave the metadata and the columns become the rows' texts, a line each. The old pointer row
 * of a copy («برابر 2», step 13.99) becomes the row of that text.
 *
 * A command of its own and not a migration: over 330,000 copies, and a deploy whose migration runs past about 50 s is
 * rolled back. Copies are read in batches of ids, each batch written in one transaction; a copy that has rows of a kind
 * already (written since the deploy, or by an earlier run) keeps them, so the command can be stopped and run again.
 * A column that changes (the list said otherwise) is logged as a corpus_update, and its copy and work reindexed.
 */
class CopyExcerptsCommand extends Command
{
    protected $signature = 'fahares:copy-excerpts
        {--apply : Write; without it the command only counts}
        {--from-id=0 : Start at this copy id (to resume a stopped run)}
        {--chunk=1000 : Copies per batch}
        {--show=10 : How many examples to list per rule}';

    protected $description = 'Make copies\' incipits and explicits rows of text_excerpts (from metadata lists and columns)';

    private array $counts = [];

    private array $examples = [];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $reindex = [];
        $last = (int) $this->option('from-id');
        $chunk = max(1, (int) $this->option('chunk'));
        $started = microtime(true);

        while (true) {
            $copies = DB::table('manuscripts')->where('id', '>', $last)->orderBy('id')->limit($chunk)
                ->get(['id', 'work_id', 'metadata', 'incipit_text', 'explicit_text']);
            if ($copies->isEmpty()) {
                break;
            }
            $last = (int) $copies->last()->id;
            $write = fn () => $this->batch($copies, $apply, $reindex);
            $apply ? DB::transaction($write) : $write();
            $this->output->write(sprintf("\r  up to #%d, %.0f s", $last, microtime(true) - $started));
        }
        $this->newLine();

        // rows of copies that are gone (a copy deleted before the model took its rows with it)
        $orphans = DB::table('text_excerpts')->where('owner_type', Manuscript::class)->whereNotExists(fn ($q) => $q->from('manuscripts')->whereColumn('manuscripts.id', 'text_excerpts.owner_id'));
        $this->count('rows:of_copies_gone', null, (clone $orphans)->count());
        $apply && $orphans->delete();

        if ($apply && $reindex) {
            foreach (array_chunk(array_keys($reindex), 500) as $ids) {
                Manuscript::whereIn('id', $ids)->get()->searchable();
            }
            $works = DB::table('manuscripts')->whereIn('id', array_keys($reindex))->whereNotNull('work_id')->distinct()->pluck('work_id')->all();
            foreach (array_chunk($works, 500) as $ids) {
                Work::whereIn('id', $ids)->get()->searchable();
            }
        }

        $this->info($apply ? 'Written.' : 'Dry run: nothing written.');
        ksort($this->counts);
        foreach ($this->counts as $kind => $n) {
            $this->line(sprintf('  %-36s %7d', $kind, $n));
        }
        foreach ($this->examples as $kind => $lines) {
            $this->line("-- {$kind}");
            foreach ($lines as $line) {
                $this->line("   {$line}");
            }
        }

        return self::SUCCESS;
    }

    private function batch(\Illuminate\Support\Collection $copies, bool $apply, array &$reindex): void
    {
        $existing = DB::table('text_excerpts')->where('owner_type', Manuscript::class)->whereIn('owner_id', $copies->pluck('id'))
            ->get(['id', 'owner_id', 'kind', 'text'])->groupBy('owner_id');
        $inserts = [];
        $pointerUpdates = [];
        $pointerDeletes = [];
        $metaIds = [];
        $now = now();

        foreach ($copies as $copy) {
            $metadata = json_decode((string) $copy->metadata, true);
            $metadata = is_array($metadata) ? $metadata : [];
            if (array_intersect_key($metadata, array_flip(CopyExcerpts::META))) {
                $metaIds[] = $copy->id;
            }
            $rows = $existing->get($copy->id, collect());
            $columns = [];
            foreach (CopyExcerpts::COLUMNS as $kind => $column) {
                if ($rows->where('kind', $kind)->whereNotNull('text')->isNotEmpty()) {
                    $this->count("{$kind}:already_rows");
                    continue;
                }
                [$items, $rule] = CopyExcerpts::merge(CopyExcerpts::metaList($metadata, $kind), $copy->{$column}, false);
                $this->count("{$kind}:{$rule}", in_array($rule, ['column_newer', 'column_lines', 'list_kept', 'list_no_column'], true)
                    ? "#{$copy->id}: " . mb_substr(str_replace("\n", ' | ', (string) $copy->{$column}), 0, 90) : null);
                $pointer = $rows->first(fn ($row) => $row->kind === $kind && $row->text === null);
                foreach ($items as $i => $item) {
                    $values = ['label' => $item['label'] === null ? null : mb_substr($item['label'], 0, 120), 'text' => $item['text'], 'position' => $i + 1];
                    if ($pointer && CopyExcerpts::isPointer($item['text'])) {
                        $pointerUpdates[$pointer->id] = $values + ['updated_at' => $now];
                        $pointer = null;
                        $this->count("{$kind}:pointer_kept");
                        continue;
                    }
                    $inserts[] = ['owner_type' => Manuscript::class, 'owner_id' => $copy->id, 'kind' => $kind, 'n' => null, 'is_part' => false,
                        'same_as_excerpt_id' => null, 'same_as_raw' => null, 'created_at' => $now, 'updated_at' => $now] + $values;
                    $this->count("{$kind}:rows");
                }
                if ($pointer) {
                    $pointerDeletes[] = $pointer->id;
                    $this->count("{$kind}:pointer_dropped", "#{$copy->id}");
                }
                // the column is the rows' texts, a line each; one that differs only in spaces or empty lines stays
                $joined = implode("\n", array_column($items, 'text'));
                if (CopyExcerpts::lines($joined) !== CopyExcerpts::lines($copy->{$column})) {
                    $columns[$column] = $joined === '' ? null : $joined;
                }
            }
            if ($columns) {
                $this->count('copies:column_changed');
                if ($apply) {
                    DB::table('manuscripts')->where('id', $copy->id)->update($columns);
                    AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'corpus_update',
                        'old_values' => array_map(fn ($c) => $copy->{$c}, array_combine(array_keys($columns), array_keys($columns))),
                        'new_values' => $columns + ['corpus_fix' => 'copy-excerpts', 'step' => '14.544']]);
                    $reindex[$copy->id] = true;
                }
            }
        }

        $this->count('copies:metadata_lists', null, count($metaIds));
        if (! $apply) {
            return;
        }
        foreach (array_chunk($inserts, 500) as $part) {
            DB::table('text_excerpts')->insert($part);
        }
        foreach ($pointerUpdates as $id => $values) {
            DB::table('text_excerpts')->where('id', $id)->update($values);
        }
        $pointerDeletes && DB::table('text_excerpts')->whereIn('id', $pointerDeletes)->delete();
        $metaIds && DB::table('manuscripts')->whereIn('id', $metaIds)
            ->update(['metadata' => DB::raw("JSON_REMOVE(metadata, '$.incipits', '$.explicits')")]);
    }

    private function count(string $kind, ?string $example = null, int $by = 1): void
    {
        $this->counts[$kind] = ($this->counts[$kind] ?? 0) + $by;
        if ($example !== null && count($this->examples[$kind] ?? []) < (int) $this->option('show')) {
            $this->examples[$kind][] = $example;
        }
    }
}
