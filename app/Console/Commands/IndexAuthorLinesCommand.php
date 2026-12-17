<?php

namespace App\Console\Commands;

use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Support\PrintedPage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Indexes the author lines the source pages link (step 14.698, docs/plans/page-text-linking-all-sources.md, the user's
 * decision of 12 Azar 1405): a page marks a work's author line in a catalogue or in Fankha, and al-Dhari'a's author
 * mark, as it is shown (PrintedPage::authorLines), so no table holds them and the person's page could not list where
 * the sources name him. This keeps them in source_page_links under the kind «author-line», which the page does not draw
 * again (PrintedPage::linked) and the person's page lists (SourceMentions). Run again, it makes the source's index
 * again, but for the lines an editor rejected.
 *
 * A copy's scribe named in its lines is kept the same way, under the kind «scribe-line» (step 14.711).
 */
class IndexAuthorLinesCommand extends Command
{
    protected $signature = 'sources:index-author-lines
        {source?* : Codes of the sources whose pages are indexed; every source with page texts when none}
        {--volume= : Only this volume}
        {--dry-run : Count without saving}';

    protected $description = 'Index the author and scribe lines the source pages link, for the person\'s page';

    public function handle(): int
    {
        $codes = $this->argument('source');
        $sources = $codes ? Source::whereIn('code', $codes)->get()
            : Source::whereIn('id', DB::table('source_volumes as v')->join('source_pages as p', 'p.source_volume_id', '=', 'v.id')->distinct()->pluck('v.source_id'))->orderBy('id')->get();
        $total = 0;
        foreach ($sources as $source) {
            $volumes = SourceVolume::where('source_id', $source->id)->when($this->option('volume'), fn ($q, $v) => $q->where('volume_number', $v))->get()->keyBy('id');
            $rows = [];
            $pageIds = [];
            $direct = 0;
            DB::table('source_pages')->whereIn('source_volume_id', $volumes->keys())->orderBy('id')->select('id', 'source_volume_id', 'page', 'text')
                ->chunk(200, function ($pages) use ($source, $volumes, &$rows, &$pageIds, &$direct) {
                    // a book of lives kept by entry with no author line in its first 300 pages has none to index (no
                    // al-Dhari'a's marks): the rest of it is not read; a catalogue's pages are all read
                    if (count($pageIds) >= 300 && ! $rows && ! $direct) {
                        return false;
                    }
                    foreach ($pages as $page) {
                        $pageIds[] = $page->id;
                        // a catalogue's or Fankha's page straight from its text; any other through the page as shown
                        if (($lines = PrintedPage::authorLinesOf($source, $volumes[$page->source_volume_id], (int) $page->page, (string) $page->text)) !== null) {
                            $direct++;
                            foreach ($lines as $line) {
                                $rows[] = ['source_page_id' => $page->id, 'ordinal' => null, 'offset' => $line['offset'], 'span' => mb_substr($line['span'], 0, 255),
                                    'kind' => $line['role'] === 'scribe' ? PrintedPage::SCRIBE_LINE : PrintedPage::AUTHOR_LINE, 'text' => mb_substr($line['span'], 0, 500), 'target_type' => Person::class,
                                    'target_id' => $line['person'], 'method' => $line['role'] === 'scribe' ? 'scribe_line' : 'author_line', 'created_at' => now(), 'updated_at' => now()];
                            }

                            continue;
                        }
                        $printed = PrintedPage::find($source, $volumes[$page->source_volume_id], (int) $page->page);
                        if (! $printed) {
                            continue;
                        }
                        // the works tied to the page's entries, as the page's controller reads them for al-Dhari'a's author mark
                        $works = $printed->items->isEmpty() ? collect() : SourceEntry::with('citable.author', 'citable.authors')
                            ->whereIn('source_item_id', $printed->items->pluck('id'))->where('citable_type', Work::class)
                            ->where('status', '!=', SourceEntry::STATUS_REJECTED)->orderByRaw('status = ? desc', [SourceEntry::STATUS_VERIFIED])
                            ->orderByDesc('confidence')->get()->filter(fn ($l) => $l->citable)
                            ->groupBy('source_item_id')->map(fn ($l) => $l->unique('citable_id')->values());
                        foreach ($printed->authorLines((string) $page->text, $works) as $line) {
                            $rows[] = ['source_page_id' => $page->id, 'ordinal' => null, 'offset' => $line['offset'], 'span' => mb_substr($line['span'], 0, 255),
                                'kind' => $line['role'] === 'scribe' ? PrintedPage::SCRIBE_LINE : PrintedPage::AUTHOR_LINE, 'text' => mb_substr($line['span'], 0, 500), 'target_type' => Person::class,
                                'target_id' => $line['person'], 'method' => $line['role'] === 'scribe' ? 'scribe_line' : 'author_line', 'created_at' => now(), 'updated_at' => now()];
                        }
                    }
                });
            $scribes = count(array_filter($rows, fn ($r) => $r['kind'] === PrintedPage::SCRIBE_LINE));
            $this->line(sprintf('%s: %d pages, %d author lines, %d scribe lines, %d persons', $source->code, count($pageIds), count($rows) - $scribes, $scribes,
                count(array_unique(array_column($rows, 'target_id')))));
            $total += count($rows);
            if ($this->option('dry-run') || ! $pageIds) {
                continue;
            }
            DB::transaction(function () use ($pageIds, $rows) {
                $scope = fn () => DB::table('source_page_links')->whereIn('kind', [PrintedPage::AUTHOR_LINE, PrintedPage::SCRIBE_LINE]);
                $rejected = [];
                foreach (array_chunk($pageIds, 5000) as $ids) {
                    foreach ($scope()->whereIn('source_page_id', $ids)->whereNotNull('rejected_at')->get(['source_page_id', 'offset']) as $r) {
                        $rejected["{$r->source_page_id}:{$r->offset}"] = true;
                    }
                    $scope()->whereIn('source_page_id', $ids)->whereNull('rejected_at')->delete();
                }
                $rows = array_values(array_filter($rows, fn ($r) => ! isset($rejected["{$r['source_page_id']}:{$r['offset']}"])));
                foreach (array_chunk($rows, 1000) as $chunk) {
                    DB::table('source_page_links')->insertOrIgnore($chunk);
                }
            });
        }
        $this->info(($this->option('dry-run') ? 'Would index ' : 'Indexed ') . "{$total} author and scribe lines");

        return self::SUCCESS;
    }
}
