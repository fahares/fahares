<?php

namespace App\Console\Commands;

use App\Models\Source;
use App\Sources\LinkCoverage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Stage 0 of docs/plans/page-text-linking-all-sources.md (step 14.508): how much of each source's page texts is linked,
 * and the names its citations are written with that no citation form reads yet. Run it on the local production copy
 * before and after linking a source (docs/SOURCE_PROTOCOL.md, step 5). Writes storage/app/coverage/summary.tsv and a
 * {code}.tsv of names per source; changes nothing in the database.
 */
class LinkCoverageCommand extends Command
{
    protected $signature = 'sources:link-coverage
        {source?* : Codes of the sources whose page texts are measured; all sources with page texts when none}
        {--sample=100 : Pages rendered per source to count the lines of its entries the page marks (0 skips it)}
        {--max-pages= : Read at most this many pages per source, a fixed random sample}
        {--top=15 : Unread names shown per source}';

    protected $description = 'Measure how much of the sources\' page texts is linked, and list the citation names no form reads';

    public function handle(LinkCoverage $coverage): int
    {
        $codes = $this->argument('source');
        $sources = $codes
            ? Source::whereIn('code', $codes)->get()
            : Source::whereIn('id', DB::table('source_volumes as v')->join('source_pages as p', 'p.source_volume_id', '=', 'v.id')->distinct()->pluck('v.source_id'))->get();
        if ($codes && $sources->count() !== count($codes)) {
            $this->error('Unknown source: ' . implode(', ', array_diff($codes, $sources->pluck('code')->all())));

            return self::FAILURE;
        }

        $dir = storage_path('app/coverage');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $rows = [];
        foreach ($sources as $source) {
            $result = $coverage->measure($source, (int) $this->option('sample'), $this->option('max-pages') ? (int) $this->option('max-pages') : null);
            $rows[] = $s = $result['summary'];
            $this->line(sprintf('%s: %d pages; %d citations read (text %d, viewer %d, url %d, plain %d of which %d on pages with entries); %d pairs unread; sample %d pages: %d entries, marked %d work %d copy %d person; items %d/%d linked; %d stored links',
                $s['code'], $s['pages'], $s['cites'], $s['text'], $s['viewer'], $s['url'], $s['plain'], $s['plain_with_entries'], $s['unread_pairs'],
                $s['sample_pages'], $s['entries'], $s['marked_work'], $s['marked_copy'], $s['marked_person'], $s['items_linked'], $s['items'], $s['stored_links']));
            $unread = collect($result['names'])->map(fn ($n, $name) => $n + ['name' => $name, 'unread' => $n['total'] - $n['read']])
                ->filter(fn ($n) => $n['unread'] > 0)->sortByDesc('unread');
            foreach ($unread->take((int) $this->option('top')) as $n) {
                $this->line(sprintf('    %5d unread of %5d  %s   e.g. «%s»', $n['unread'], $n['total'], $n['name'], $n['example']));
            }
            $lines = ["name\ttotal\tread\tunread\texample"];
            foreach ($result['names'] as $name => $n) {
                $lines[] = implode("\t", [$name, $n['total'], $n['read'], $n['total'] - $n['read'], str_replace(["\t", "\n"], ' ', $n['example'])]);
            }
            file_put_contents("{$dir}/{$source->code}.tsv", implode("\n", $lines) . "\n");
        }
        if ($rows) {
            $out = [implode("\t", array_keys($rows[0]))];
            foreach ($rows as $r) {
                $out[] = implode("\t", array_map(fn ($v) => str_replace(["\t", "\n"], ' ', (string) $v), $r));
            }
            file_put_contents($codes ? "{$dir}/summary-" . implode('-', $codes) . '.tsv' : "{$dir}/summary.tsv", implode("\n", $out) . "\n");
        }
        $this->info("Written to {$dir}");

        return self::SUCCESS;
    }
}
