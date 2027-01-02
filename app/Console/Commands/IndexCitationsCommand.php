<?php

namespace App\Console\Commands;

use App\Models\Source;
use App\Models\SourcePage;
use App\Support\BibliographyLinks;
use App\Support\PrintedPage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Indexes the citations of another source's page that a source's page text reads (step 14.741, stage 5 of
 * docs/plans/page-text-linking-all-sources.md): «مجلس 1136/1» in Monzavi, «[الذريعة 69/13]» in a catalogue. The page reads
 * them as it is shown (BibliographyLinks::inProse), so no table held them and the page cited could not list where the
 * sources cite it. This keeps those that reach a page with its text on the site in source_page_links under the kind
 * «cite», which the citing page does not draw again (PrintedPage::linked) and the cited page lists (SourceMentions). Run
 * again, it makes the source's index again, but for the citations an editor rejected.
 */
class IndexCitationsCommand extends Command
{
    protected $signature = 'sources:index-citations
        {source?* : Codes of the sources whose pages are indexed; every source with page texts when none}
        {--volume= : Only this volume}
        {--dry-run : Count without saving}';

    protected $description = 'Index the citations of other sources\' pages that the source pages read, for the cited page';

    /** @var array<string, array<string, int>> source code => volume and page => the source page's id */
    private array $pages = [];

    /** @var ?array<string, int> the codes of the library catalogues */
    private ?array $libraries = null;

    public function handle(): int
    {
        $codes = $this->argument('source');
        $sources = $codes ? Source::whereIn('code', $codes)->orderBy('id')->get()
            : Source::whereIn('id', DB::table('source_volumes as v')->join('source_pages as p', 'p.source_volume_id', '=', 'v.id')->distinct()->pluck('v.source_id'))->orderBy('id')->get();
        $total = 0;
        foreach ($sources as $source) {
            $volumes = DB::table('source_volumes')->where('source_id', $source->id)->when($this->option('volume'), fn ($q, $v) => $q->where('volume_number', $v))->pluck('id');
            $rows = [];
            $pageIds = [];
            // by their ids, read once: a chunk sorted anew takes the texts of the whole source each time
            DB::table('source_pages')->whereIn('source_volume_id', $volumes)->whereNotNull('text')->orderBy('id')->pluck('id')
                ->chunk(500)->each(function ($ids) use ($source, &$rows, &$pageIds) {
                    $pages = DB::table('source_pages')->whereIn('id', $ids)->orderBy('id')->get(['id', 'text']);
                    // the words the page links itself (a mark's record, a reference read by sources:link-page-refs) are not read again
                    $taken = DB::table('source_page_links')->whereIn('source_page_id', $pages->pluck('id'))->whereNotNull('offset')
                        ->where('kind', '!=', PrintedPage::CITATION)->get(['source_page_id', 'offset'])
                        ->mapWithKeys(fn ($l) => ["{$l->source_page_id}:{$l->offset}" => true]);
                    foreach ($pages as $page) {
                        $pageIds[] = $page->id;
                        array_push($rows, ...$this->cites($source, $page, $taken->all()));
                    }
                });
            $this->line(sprintf('%s: %d pages, %d citations, %d pages cited', $source->code, count($pageIds), count($rows), count(array_unique(array_column($rows, 'target_id')))));
            $total += count($rows);
            if ($this->option('dry-run') || ! $pageIds) {
                continue;
            }
            DB::transaction(function () use ($pageIds, $rows) {
                $scope = fn () => DB::table('source_page_links')->where('kind', PrintedPage::CITATION);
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
        $this->info(($this->option('dry-run') ? 'Would index ' : 'Indexed ') . "{$total} citations");

        return self::SUCCESS;
    }

    /** The page's citations that reach another page with its text, where they stand in the page's text (marks and all). */
    private function cites(Source $source, object $page, array $taken): array
    {
        $text = (string) $page->text;
        if (! preg_match('/[0-9۰-۹٠-٩]/u', $text)) {
            return [];
        }
        // read without the marks, as the page is (PrintedPage::withoutMarks gives where each letter stands in the text)
        [$plain, $at] = str_contains($text, "\u{E020}") ? PrintedPage::withoutMarks($text) : [$text, null];
        $rows = [];
        $from = 0;
        foreach (BibliographyLinks::inProse($plain, $source->code) as $seg) {
            $length = mb_strlen($seg['text']);
            // a page shown as text by its address; one whose image the citation opens by the page it names (step 14.994)
            $target = match (true) {
                isset($seg['internal'], $seg['url']) => $this->page($seg['url']),
                isset($seg['cite']) && ! $this->ownCatalogue($source, $seg['cite']['source']) => $this->pageOf($seg['cite']['source'], $seg['cite']['volume'], $seg['cite']['page']),
                default => null,
            };
            if ($target && $target !== (int) $page->id) {
                $offset = $at === null ? $from : ($at[$from] ?? null);
                if ($offset !== null && ! isset($taken["{$page->id}:{$offset}"]) && mb_substr($text, $offset, $length) === $seg['text']) {
                    $rows[] = ['source_page_id' => $page->id, 'ordinal' => null, 'offset' => $offset, 'span' => mb_substr($seg['text'], 0, 255),
                        'kind' => PrintedPage::CITATION, 'text' => mb_substr($seg['text'], 0, 500), 'target_type' => SourcePage::class,
                        'target_id' => $target, 'method' => 'cite', 'created_at' => now(), 'updated_at' => now()];
                }
            }
            $from += $length;
        }

        return $rows;
    }

    /**
     * Whether the citation is the «[ف: ۱ - ۱۱۶]» that ends a copy's line in Dena and Fankha: the catalogue the copy itself is
     * in, whose page lists its copies already, hundreds of thousands of them, and not a place where a source speaks of it.
     */
    private function ownCatalogue(Source $citing, string $cited): bool
    {
        $this->libraries ??= Source::where('kind', Source::KIND_LIBRARY_CATALOGUE)->pluck('id', 'code')->all();

        return ! empty(config("page_links.{$citing->code}.contextual.line_libraries")) && isset($this->libraries[$cited]);
    }

    /** The source page a page's address names («…/sources/mushar-fa/1/page/1136»), when the site has it. */
    private function page(string $url): ?int
    {
        if (! preg_match('#/sources/([^/]+)/(\d+)/page/(\d+)(?:[?\#]|$)#', parse_url($url, PHP_URL_PATH) ?? '', $m)) {
            return null;
        }

        return $this->pageOf($m[1], (int) $m[2], (int) $m[3]);
    }

    /** The source page of a source's volume, when the site has its text. */
    private function pageOf(string $code, int $volume, int $page): ?int
    {
        $this->pages[$code] ??= DB::table('source_pages as p')->join('source_volumes as v', 'v.id', '=', 'p.source_volume_id')
            ->join('sources as s', 's.id', '=', 'v.source_id')->where('s.code', $code)->whereNotNull('p.text')
            ->get(['v.volume_number', 'p.page', 'p.id'])->mapWithKeys(fn ($r) => ["{$r->volume_number}|{$r->page}" => (int) $r->id])->all();

        return $this->pages[$code]["{$volume}|{$page}"] ?? null;
    }
}
