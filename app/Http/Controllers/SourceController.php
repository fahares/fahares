<?php

namespace App\Http\Controllers;

use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Suggestions\TextContributions;
use App\Support\SourceShelf;
use App\Models\Work;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * «منابع و مراجع» (step 13.80): every source the site is made from or ties its records to, by kind (/sources), and one
 * source with its volumes, where to start reading its text or turning its page images (/sources/fankha).
 */
class SourceController extends Controller
{
    /** The kinds in the order the index shows them; a union catalogue (Fankha) is one of the libraries' catalogues. */
    private const KINDS = [Source::KIND_BIBLIOGRAPHY, Source::KIND_BIOGRAPHICAL, Source::KIND_LIBRARY_CATALOGUE, Source::KIND_OTHER];

    public function index()
    {
        $counts = SourceShelf::counts();
        $sources = Source::with(['library', 'volumes', 'editions.volumes', 'editions.library'])->whereNull('edition_of_id')->orderBy('rank')->orderBy('title')->get()
            // a source the site has nothing of, in itself or an edition, is left out
            ->filter(fn (Source $s) => collect([$s, ...$s->editions])->contains(fn ($e) => array_sum($counts[$e->id] ?? []) > 0))
            ->groupBy(fn (Source $s) => $s->kind === Source::KIND_UNION_CATALOGUE ? Source::KIND_LIBRARY_CATALOGUE : $s->kind);
        $groups = collect(self::KINDS)->filter(fn ($k) => $sources->has($k))->mapWithKeys(fn ($k) => [$k => $sources[$k]]);

        return view('sources.index', ['groups' => $groups, 'counts' => $counts]);
    }

    /**
     * The readers' notes and corrections on the source's text (backlog item 205, step 14.758), by volume and page, each
     * as «اصلاحات و تعلیقات» lists it, with the way to its page.
     */
    public function annotations(Request $request, string $code)
    {
        $source = Source::where('code', $code)->first();
        if (! $source) {
            $merged = Source::mergedInto($code) ?? abort(404);

            return redirect()->route('sources.annotations', $merged->code, 301);
        }
        $counts = TextContributions::sourceCounts($source);
        abort_unless($counts['notes'] + $counts['corrections'] > 0, 404);

        $page = TextContributions::sourceRows($source)->orderBy('vol')->orderBy('pg')->orderBy('t')->orderBy('id')->paginate(50);
        $rows = collect($page->items());
        $items = [
            'note' => TextContributions::noteItems(\App\Models\Note::whereIn('id', $rows->where('t', 'note')->pluck('id'))->get()),
            'correction' => TextContributions::correctionItems(\App\Models\TextCorrection::whereIn('id', $rows->where('t', 'correction')->pluck('id'))->get()),
        ];
        $page->setCollection($rows->map(fn ($r) => isset($items[$r->t][$r->id]) ? $items[$r->t][$r->id] + ['vol' => (int) $r->vol, 'pg' => (int) $r->pg] : null)->filter()->values());

        return view('sources.annotations', ['source' => $source, 'items' => $page, 'counts' => $counts]);
    }

    public function show(Request $request, string $code)
    {
        $source = Source::with(['library', 'volumes.catalogers', 'editionOf', 'editions', ...(\App\Models\CatalogVolumePart::ready() ? ['volumes.parts.catalogers', 'volumes.parts.library'] : [])])->where('code', $code)->first();
        if (! $source) {
            // a source folded into another (sources:merge-split) is found at the other's address
            $merged = Source::mergedInto($code) ?? abort(404);

            return redirect()->to(route('sources.show', $merged->code) . ($request->getQueryString() ? '?' . $request->getQueryString() : ''), 301);
        }
        $counts = SourceShelf::counts()[$source->id] ?? ['works' => 0, 'manuscripts' => 0, 'items' => 0, 'pages' => 0];
        $volumeIds = $source->volumes->pluck('id');
        $pages = DB::table('source_pages')->whereIn('source_volume_id', $volumeIds)->selectRaw('source_volume_id, count(*) n, min(page) first_page')
            ->groupBy('source_volume_id')->get()->keyBy('source_volume_id');
        $items = SourceItem::whereIn('source_volume_id', $volumeIds)->selectRaw('source_volume_id, count(*) n, min(page_start) first_page')
            ->groupBy('source_volume_id')->get()->keyBy('source_volume_id');
        // each volume's first front page, before printed page 1 (step 14.759)
        $fronts = \App\Models\SourceFrontPage::ready() ? DB::table('source_front_pages')->whereIn('source_volume_id', $volumeIds)
            ->selectRaw('source_volume_id, min(position) first')->groupBy('source_volume_id')->pluck('first', 'source_volume_id') : collect();
        $images = SourceShelf::hasImages($source);
        // the manuscripts each volume describes; Fankha's take seconds to count, so kept a day
        $copies = \Illuminate\Support\Facades\Cache::remember("sources:copies:{$source->id}", now()->addDay(), fn () => DB::table('source_entries')
            ->whereIn('source_volume_id', $volumeIds)->where('citable_type', \App\Models\Manuscript::class)
            ->where('status', '!=', \App\Models\SourceEntry::STATUS_REJECTED)->selectRaw('source_volume_id, count(distinct citable_id) n')
            ->groupBy('source_volume_id')->pluck('n', 'source_volume_id')->all());

        // each volume: its text's first page (the entries' first page when the volume is kept by entry) and its images
        // ...the parts of one volume in their order, not that of their rows (step 14.440)
        $volumes = $source->volumes->sortBy(fn ($v) => [$v->volume_number, $v->partOrder(), $v->id])->values()->map(fn ($v) => [
            'volume' => $v,
            'pages' => (int) ($pages[$v->id]->n ?? 0),
            'items' => (int) ($items[$v->id]->n ?? 0),
            'manuscripts' => (int) ($copies[$v->id] ?? 0),
            'toc' => $this->toc($source, $v),
            'read' => ($first = $pages[$v->id]->first_page ?? $items[$v->id]->first_page ?? null)
                ? route('source-pages.show', [$source->code, $v->volume_number, $first]) : null,
            'front' => isset($fronts[$v->id]) ? route('source-front-pages.show', [$source->code, $v->volume_number, $fronts[$v->id]]) : null,
            'viewer' => $images && $v->facsimile_code ? ['catalog' => $v->facsimile_code, 'catalogName' => $source->shown_name,
                'volume' => $v->volume_number, 'page' => (int) ($v->page_first ?: $first ?: 1)] : null,
        ]);

        // a book in one volume has no list of volumes: its one volume's buttons and catalogers go in the header
        $single = $source->volumes_count === 1 && $volumes->count() === 1 ? $volumes->first() : null;

        $linked = $this->linked($request, $source, $counts, $volumes);

        // the readers' notes and corrections on its text, with the way to their list (step 14.758)
        $annotations = TextContributions::sourceCounts($source);

        return view('sources.show', compact('source', 'counts', 'volumes', 'images', 'single', 'linked', 'annotations'));
    }

    /**
     * The site's works or manuscripts this source is cited for, as its entries in the book's order (?list=works|
     * manuscripts), narrowed by a word of the title (?q=) and a volume (?volume=): {type, types, q, volume, rows}, or
     * null when the source is cited for none.
     */
    private function linked(Request $request, Source $source, array $counts, $volumes): ?array
    {
        $types = array_values(array_filter(['manuscripts', 'works'], fn ($t) => $counts[$t] > 0));
        if (! $types) {
            return null;
        }
        $type = in_array($request->query('list'), $types, true) ? $request->query('list') : $types[0];
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 100));
        $volume = ctype_digit((string) $request->query('volume')) ? (int) $request->query('volume') : null;
        $volume = $volume && $volumes->contains(fn ($r) => $r['volume']->volume_number === $volume) ? $volume : null;

        // a catalogue of several libraries with no volumes (Fihrist, step 14.512): its copies by library, which the
        // list is narrowed by (?library=); a book's catalogue has its volumes for that, and Fankha too many entries
        $libraries = $type === 'manuscripts' && $volumes->isEmpty() ? $this->libraries($source) : [];
        $library = ctype_digit((string) $request->query('library')) && isset($libraries[(int) $request->query('library')]) ? (int) $request->query('library') : null;

        $query = self::linkedQuery($source, $type, $volume, $library, $q);
        // Fankha's entries take a second or more to count, so the count is kept a day
        // the count is kept a day, under the source's version (linkedVersion): a command that adds entries to the source
        // moves it on (step 14.512: after Eton's 290 copies the page kept King's 322 and its eleven pages)
        $total = Cache::remember('sources:linked:' . md5(implode('|', [$source->id, $type, $volume, $q, $library, self::linkedVersion($source->id)])), now()->addDay(), fn () => (clone $query)->count());
        $rows = $query->with($type === 'works' ? ['citable.author'] : ['citable.work.author', 'citable.libraryRecord'])
            ->tap(fn ($q) => self::linkedOrder($q))
            ->paginate(30, ['*'], 'page', null, $total)->withQueryString()->fragment('linked');

        return compact('type', 'types', 'q', 'volume', 'library', 'libraries', 'rows', 'total');
    }

    /**
     * The entries of a source's linked list, unordered: its works or manuscripts, narrowed by a volume, a library and a
     * word of the title. The page and its export (App\Support\PageList, backlog item 202) read the same query, so a
     * file has the rows the page counts.
     */
    public static function linkedQuery(Source $source, string $type, ?int $volume, ?int $library, string $q): \Illuminate\Database\Eloquent\Builder
    {
        $query = SourceEntry::where('source_id', $source->id)->where('citable_type', $type === 'works' ? Work::class : Manuscript::class)
            ->where('status', '!=', SourceEntry::STATUS_REJECTED)
            ->when($volume, fn ($e) => $e->where('volume_number', $volume))
            ->when($library, fn ($e) => $e->whereIn('citable_id', Manuscript::where('library_id', $library)->select('id')));
        if ($q !== '') {
            // the titles keep the Arabic and the Persian letters as written: both sides are brought to the Persian ones;
            // the works found first, so few of them are not looked for through all of a large source's entries
            $titled = \App\Support\TextSearch::where(Work::query(), 'primary_title', $q)->pluck('id')->all();
            $query->whereIn('citable_id', $type === 'works' ? $titled : Manuscript::whereIn('work_id', $titled)->select('id'));
        }

        return $query;
    }

    /** The order of the linked list: the book's */
    public static function linkedOrder(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->orderBy('volume_number')->orderBy('page_start')->orderBy('id');
    }

    /** The version of a source's linked lists in the cache: their counts and libraries are kept under it. */
    public static function linkedVersion(int $sourceId): int
    {
        return (int) Cache::get("sources:linked-version:{$sourceId}", 0);
    }

    /** Drops a source's cached counts and libraries, after its entries changed (catalogs:import-copies). */
    public static function forgetLinked(int $sourceId): void
    {
        Cache::forever("sources:linked-version:{$sourceId}", self::linkedVersion($sourceId) + 1);
    }

    /**
     * The libraries of the copies the source is cited for, when there are two or more: [id => [name, count]], the
     * largest first. Kept a day, as the list's count.
     *
     * @return array<int, array{name: string, count: int}>
     */
    private function libraries(Source $source): array
    {
        $rows = Cache::remember("sources:linked-libraries:{$source->id}:" . self::linkedVersion($source->id), now()->addDay(), fn () => DB::table('source_entries as e')
            ->join('manuscripts as m', 'm.id', '=', 'e.citable_id')->join('libraries as l', 'l.id', '=', 'm.library_id')
            ->where('e.source_id', $source->id)->where('e.citable_type', Manuscript::class)->where('e.status', '!=', SourceEntry::STATUS_REJECTED)
            ->groupBy('l.id', 'l.name', 'l.full_name')->orderByDesc(DB::raw('count(*)'))
            ->get(['l.id', DB::raw('coalesce(l.full_name, l.name) as name'), DB::raw('count(*) as n')])
            ->mapWithKeys(fn ($r) => [(int) $r->id => ['name' => $r->name, 'count' => (int) $r->n]])->all());

        // The cache holds the Persian names; they are put in the page's language after it is read (no locale in the key)
        if (count($rows) > 1 && app()->getLocale() !== config('locales.default')) {
            $models = \App\Models\Library::whereIn('id', array_keys($rows))->get()->keyBy('id');
            foreach ($rows as $id => &$row) {
                $row['name'] = $models[$id]?->display_name ?? $row['name'];
            }
            unset($row);
        }

        return count($rows) > 1 ? $rows : [];
    }

    /**
     * The volume's table of contents (sources:import-toc), each heading with its page text when the site has that
     * page: [{title, level, url}].
     */
    private function toc(Source $source, $volume): array
    {
        $toc = $volume->metadata['toc'] ?? [];
        if (! $toc) {
            return [];
        }
        $pages = DB::table('source_pages')->where('source_volume_id', $volume->id)->pluck('page')->flip();
        $range = $pages->isEmpty() ? SourceItem::where('source_volume_id', $volume->id)->selectRaw('min(page_start) a, max(page_end) b')->first() : null;
        $has = fn (int $p) => $range ? $range->a !== null && $p >= $range->a && $p <= $range->b : $pages->has($p);

        return array_map(fn ($h) => $h + ['url' => $has($h['page']) ? route('source-pages.show', [$source->code, $volume->volume_number, $h['page']]) : null], $toc);
    }
}
