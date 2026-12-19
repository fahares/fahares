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
 *
 * Stage 5 (step 14.743): a run compares each source with the summary it replaces, and lists a counter of what is linked
 * that fell by more than DROP_SHARE (a citation form changed, a link command dropped its rows); the summary replaced is
 * kept as summary-{date}.tsv. With --fail-on-drop such a fall makes the run fail, for scripts/dev/coverage-watch.
 */
class LinkCoverageCommand extends Command
{
    /** The counters of what is linked that a later run is held to, and how much of one may fall unnoticed. */
    public const WATCHED = ['cites', 'text', 'viewer', 'url', 'marked_work', 'marked_copy', 'marked_person', 'items_linked', 'stored_links'];

    public const DROP_SHARE = 0.02;

    protected $signature = 'sources:link-coverage
        {source?* : Codes of the sources whose page texts are measured; all sources with page texts when none}
        {--sample=100 : Pages rendered per source to count the lines of its entries the page marks (0 skips it)}
        {--max-pages= : Read at most this many pages per source, a fixed random sample}
        {--top=15 : Unread names shown per source}
        {--fail-on-drop : Exit with failure when a source\'s coverage fell since the last run (the monthly watch, stage 5)}';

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
            $file = $codes ? "{$dir}/summary-" . implode('-', $codes) . '.tsv' : "{$dir}/summary.tsv";
            $drops = is_file($file) ? self::drops(self::read($file), $rows) : [];
            if (is_file($file)) {
                copy($file, preg_replace('/\.tsv$/', '', $file) . '-' . date('Y-m-d', filemtime($file)) . '.tsv');
            }
            file_put_contents($file, implode("\n", $out) . "\n");
            foreach ($drops as [$code, $counter, $was, $now]) {
                $this->warn(sprintf('DROP %s %s: %d → %d', $code, $counter, $was, $now));
            }
            if ($drops && $this->option('fail-on-drop')) {
                $this->error(count($drops) . ' counters fell since the last run');

                return self::FAILURE;
            }
        }
        $this->info("Written to {$dir}");

        return self::SUCCESS;
    }

    /** A summary file's rows by source code. */
    private static function read(string $file): array
    {
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($file))));
        $head = explode("\t", array_shift($lines) ?? '');
        $rows = [];
        foreach ($lines as $line) {
            $row = array_combine($head, array_pad(explode("\t", $line), count($head), ''));
            $rows[$row['code'] ?? ''] = $row;
        }

        return $rows;
    }

    /**
     * The watched counters of the new rows that fell below the old by more than DROP_SHARE (and by 5 at least): a source
     * measured on a sample of pages (--max-pages) moves a little between runs.
     *
     * @return list<array{0: string, 1: string, 2: int, 3: int}>
     */
    public static function drops(array $old, array $rows): array
    {
        $drops = [];
        foreach ($rows as $row) {
            foreach (self::WATCHED as $counter) {
                $was = (int) ($old[$row['code']][$counter] ?? 0);
                $now = (int) ($row[$counter] ?? 0);
                if ($was - $now >= 5 && $now < $was * (1 - self::DROP_SHARE)) {
                    $drops[] = [$row['code'], $counter, $was, $now];
                }
            }
        }

        return $drops;
    }
}
