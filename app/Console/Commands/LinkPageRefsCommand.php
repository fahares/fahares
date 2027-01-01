<?php

namespace App\Console\Commands;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceItem;
use App\Models\SourcePage;
use App\Models\Work;
use App\Support\PageLinks\ClauseHoldings;
use App\Support\PageLinks\CopyResolver;
use App\Support\PageLinks\EarlierPrinting;
use App\Support\PageLinks\EntryResolver;
use App\Support\PageLinks\HoldingResolver;
use App\Support\PageLinks\Holdings;
use App\Support\PageLinks\PageText;
use App\Support\PageLinks\References;
use App\Support\PageLinks\Shelfmarks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Links in a source's page texts that go further than its marks (step 13.155, plan docs/plans/page-text-links.md), for
 * any source config('page_links') gives forms for:
 * - copies: the shelfmark after a mark linked to a library («(سپهسالار: 404)») links the copy (CopyResolver), the mark
 *   and the number both. The library's link stays: the page shows the copy's, and the library's when an editor
 *   rejects that.
 * - references: a reference to a volume and page of the source itself («مر في (161:7) بعنوان خسرو و گل») links the
 *   entry it names there, or the page (References, EntryResolver); or of another source, by its entry number too
 *   (Tabaqat's «ذ 4 رقم 483» of al-Dhari'a, step 14.103).
 * - holdings: a line of a source without marks naming a library's copy by its catalogue page or number («دانشگاه
 *   2705/12 ش (1) 3701», Monzavi, step 14.34) links the copy (Holdings, HoldingResolver).
 *
 * The links go to source_page_links (a copy's with its mark's ordinal and kind, a reference's with kind «ref» and a
 * holding's with kind «holding», both with no ordinal), made again on every run but for those an editor rejected; only
 * the ENABLED methods are saved.
 */
class LinkPageRefsCommand extends Command
{
    public const KIND_REFERENCE = 'ref';

    public const KIND_HOLDING = 'holding';

    public const KIND_EARLIER = 'earlier';

    public const KIND_HEADING = 'heading';

    /** The methods whose links are saved: those a hand check found right in 49 of 50 or more (steps 13.155, 14.34). */
    public const ENABLED = [
        'copies' => ['exact', 'part'],
        'references' => ['title', 'context', 'page', 'page-titled', 'number', 'see', 'see:start', 'see:within'],
        // step 14.34: all that link one copy; of about 160 read by hand all but two looked right, «page-not-number» mostly a
        // misprinted number (Monzavi's 10177 for 10172) or an old one on the same catalogue page
        // step 14.548: Dena's copy lines (UnionLineResolver), the four methods 50 of 50 right in a hand check
        // step 14.962: Monzavi's lines, with «page+title» for a Razavi copy known by its section and «exact+squashed»
        'holdings' => ['line:page+title', 'line:exact+squashed', 'line:exact+page', 'shelf:exact+title', 'shelf:exact+squashed', 'line:exact+title', 'line:base+page+title', 'line:base+title', 'related+both', 'work+both', 'work+page', 'work+shelfmark', 'work+page-not-number', 'title+both', 'title+page', 'title+shelfmark', 'title+page-not-number'],
        // step 14.969: the works of Dena's headings, by the copies linked under them (HeadingResolver), so after «holdings»
        'headings' => ['heading:copies+title', 'heading:title+author'],
        // step 14.523: the life of the citing entry's subject in the part of the earlier printing
        'earlier' => ['name'],
    ];

    protected $signature = 'sources:link-page-refs
        {source : The source\'s code, one config(\'page_links\') has}
        {--only= : copies, references, holdings, headings or earlier (default all the source has)}
        {--volume= : Only this volume}
        {--sample= : Write a random sample of the links of each method, with their context, to this file}
        {--per-kind=50 : Links of each method in the sample}
        {--all : Save the links of every method, not only the ENABLED ones (for measuring)}
        {--dry-run : Match and count without saving}';

    protected $description = 'Link the shelfmarks and the references to the source itself in a source\'s page texts to their copies and entries';

    public function handle(): int
    {
        $source = Source::where('code', $this->argument('source'))->firstOrFail();
        $config = config('page_links.' . $source->code);
        if (! $config) {
            $this->error("config/page_links.php has no forms for {$source->code}");

            return self::FAILURE;
        }
        $parts = $this->option('only') ? [$this->option('only')] : array_keys(array_intersect_key(self::ENABLED, $config));
        if (array_diff($parts, array_keys(self::ENABLED))) {
            $this->error('--only is copies, references, holdings, headings or earlier');

            return self::FAILURE;
        }

        foreach ($parts as $part) {
            $this->info("== {$part}");
            [$links, $count] = match ($part) {
                'copies' => $this->copies($source, $config['copies']),
                'holdings' => $this->holdings($source, $config['holdings']),
                'headings' => $config['headings'] !== true ? $this->entryHeadings($source, $config['headings']) : $this->headings($source),
                'earlier' => $this->earlier($source, $config['earlier']),
                default => $this->references($source, $config['references']),
            };
            arsort($count);
            $this->table(['method', 'count'], array_map(fn ($k, $n) => [$k, $n], array_keys($count), $count));
            if ($this->option('sample')) {
                $this->sample($links, $part);
            }
            if (! $this->option('all')) {
                $links = array_values(array_filter($links, fn ($l) => in_array($l['method'], self::ENABLED[$part], true)));
            }
            $this->info(count($links) . ' links');
            if (! $this->option('dry-run')) {
                $this->save($source, $part, $links, $config['copies']['marks'] ?? []);
            }
        }

        return self::SUCCESS;
    }

    /** The source's pages, each with its entries, a chunk at a time; only $ids when given. */
    private function pages(Source $source, callable $each, ?\Illuminate\Support\Collection $ids = null): void
    {
        DB::table('source_pages')->join('source_volumes', 'source_volumes.id', '=', 'source_pages.source_volume_id')
            ->where('source_volumes.source_id', $source->id)
            ->when($this->option('volume'), fn ($q, $v) => $q->where('source_volumes.volume_number', $v))
            ->when($ids !== null, fn ($q) => $q->whereIn('source_pages.id', $ids))
            ->orderBy('source_pages.id')
            ->select('source_pages.id', 'source_pages.page', 'source_pages.text', 'source_pages.source_volume_id', 'source_volumes.volume_number')
            ->chunk(500, function ($chunk) use ($each) {
                $items = SourceItem::whereIn('source_volume_id', $chunk->pluck('source_volume_id')->unique())
                    ->whereIn('kind', [SourceItem::KIND_ENTRY, SourceItem::KIND_SUB_ENTRY])
                    ->where('page_start', '<=', $chunk->max('page'))->where('page_end', '>=', $chunk->min('page'))
                    ->orderBy('position')->get(['id', 'source_volume_id', 'volume_number', 'page_start', 'page_end', 'title', 'text', 'kind', 'parent_id']);
                // the entries of each page, in their order
                $byPage = [];
                [$first, $last] = [(int) $chunk->min('page'), (int) $chunk->max('page')];
                foreach ($items as $item) {
                    for ($p = max($first, $item->page_start), $to = min($last, $item->page_end); $p <= $to; $p++) {
                        $byPage[$item->source_volume_id][$p][] = $item;
                    }
                }
                foreach ($chunk as $page) {
                    $each(new PageText($page, $items->make($byPage[$page->source_volume_id][$page->page] ?? [])));
                }
            });
    }

    private function copies(Source $source, array $config): array
    {
        $libraries = DB::table('source_page_links')->whereIn('kind', $config['marks'])->where('target_type', Library::class)
            ->whereNull('rejected_at')->get(['source_page_id', 'ordinal', 'target_id'])->groupBy('source_page_id');
        $links = [];
        $count = [];
        $this->pages($source, function (PageText $text) use ($libraries, $config, &$links, &$count) {
            $byOrdinal = $libraries[$text->page->id]->keyBy('ordinal');
            foreach ($text->marks() as $mark) {
                $library = $byOrdinal[$mark['ordinal']] ?? null;
                if (! $library || ! ($shelfmark = Shelfmarks::after($text->page->text, $mark, $config['skip_words'] ?? []))) {
                    continue;
                }
                $holder = $text->holder($mark['at']);
                [$copy, $method] = CopyResolver::resolve($library->target_id, $shelfmark, $holder);
                $count[$method] = ($count[$method] ?? 0) + 1;
                $links[] = ['page' => $text->page, 'ordinal' => $mark['ordinal'], 'kind' => $mark['kind'], 'text' => $mark['text'],
                    'offset' => $shelfmark['offset'], 'span' => $shelfmark['span'], 'target' => $copy, 'method' => $method,
                    'shelfmark' => $shelfmark, 'holder' => $holder];
            }
        }, $libraries->keys());

        return [array_values(array_filter($links, fn ($l) => $l['target'])), $count, $links];
    }

    private function references(Source $source, array $config): array
    {
        if (isset($config['see'])) {
            return $this->see($source, $config['see']);
        }
        // another source the page refers to (step 14.103: Tabaqat's «ذ» is al-Dhari'a), or the source itself
        $target = isset($config['source']) ? Source::where('code', $config['source'])->firstOrFail()->id : $source->id;
        $resolver = new EntryResolver($target);
        // a source with no entry in config('bibliography.sources') (the Masjid-e A'zam catalogue, step 14.513): the
        // pages of its own volumes bound a reference
        if (! isset($config['bibliography'])) {
            $config['own_pages'] = DB::table('source_volumes')->where('source_id', $target)->whereNotNull('volume_number')
                ->get(['volume_number', 'page_first', 'page_last', 'pages_count'])->groupBy('volume_number')
                ->map(fn ($rows) => [$rows->min(fn ($r) => $r->page_first ?: 1),
                    $rows->max(fn ($r) => $r->page_last ?: (($r->page_first ?: 1) + (int) $r->pages_count - 1))])->all();
        }
        $links = [];
        $count = [];
        $this->pages($source, function (PageText $text) use ($resolver, $config, $source, &$links, &$count) {
            foreach (References::in($text, $config) as $ref) {
                $holder = $text->holder($ref['offset']);
                [$type, $id, $method] = $resolver->resolve($ref, $text->page, $holder, $source->id);
                $count[$method] = ($count[$method] ?? 0) + 1;
                if ($type) {
                    $links[] = ['page' => $text->page, 'ordinal' => null, 'kind' => self::KIND_REFERENCE, 'text' => $ref['span'],
                        'offset' => $ref['offset'], 'span' => $ref['span'], 'target' => [$type, $id], 'method' => $method,
                        'ref' => $ref, 'holder' => $holder];
                }
            }
        });

        return [$links, $count];
    }

    private function holdings(Source $source, array $config): array
    {
        if (($config['reader'] ?? null) === 'union_lines') {
            return $this->unionLines($source);
        }
        if (($config['reader'] ?? null) === 'library_lines') {
            return $this->libraryLines($source, $config['libraries'] ?? []);
        }
        if (($config['reader'] ?? null) === 'numbered_lines') {
            $lines = \App\Support\PageLinks\NumberedLines::class;

            return $this->libraryLines($source, $lines::keyed($config['libraries'] ?? []), $lines);
        }
        if (($config['reader'] ?? null) === 'cited_shelfmarks') {
            return $this->citedShelfmarks($source, $config);
        }
        $resolver = new HoldingResolver($config['libraries']);
        $forms = $resolver->forms();
        $links = [];
        $count = [];
        $this->pages($source, function (PageText $text) use ($resolver, $forms, $config, &$links, &$count) {
            // a bibliography that names copies in running prose, a clause each (Ahl al-Bayt, step 14.528)
            $holdings = ($config['reader'] ?? null) === 'clauses' ? ClauseHoldings::in($text->page->text, $config) : Holdings::in($text->page->text, $forms);
            foreach ($holdings as $holding) {
                $holder = $text->holder($holding['offset']);
                [$copy, $method] = $resolver->resolve($holding, $holder);
                $count[$method] = ($count[$method] ?? 0) + 1;
                if ($copy) {
                    $links[] = ['page' => $text->page, 'ordinal' => null, 'kind' => self::KIND_HOLDING, 'text' => $holding['span'],
                        'offset' => $holding['offset'], 'span' => $holding['span'], 'target' => $copy, 'method' => $method, 'holder' => $holder];
                }
            }
        });

        return [$links, $count];
    }

    /**
     * A union catalogue's copy lines in Fankha's style (Dena, step 14.548, UnionLines): each «(city - library ش: number)»
     * links its copy (UnionLineResolver), under the last entry heading before it, on this page or an earlier one of the
     * volume (the pages are read in order).
     */
    private function unionLines(Source $source): array
    {
        $resolver = new \App\Support\PageLinks\UnionLineResolver;
        $links = [];
        $count = [];
        [$volume, $heading] = [null, null];
        $this->pages($source, function (PageText $text) use ($resolver, &$links, &$count, &$volume, &$heading) {
            if ($volume !== $text->page->volume_number) {
                [$volume, $heading] = [$text->page->volume_number, null];
            }
            foreach (\App\Support\PageLinks\UnionLines::in((string) $text->page->text) as $line) {
                if ($line['type'] === 'heading') {
                    $heading = $line['title'];

                    continue;
                }
                [$id, $method] = $resolver->resolve($line, $heading);
                $method = "line:{$method}";
                $count[$method] = ($count[$method] ?? 0) + 1;
                if ($id) {
                    // the copy by class and id: a quarter of a million models would not fit
                    $links[] = ['page' => $text->page, 'ordinal' => null, 'kind' => self::KIND_HOLDING, 'text' => $line['span'],
                        'offset' => $line['offset'], 'span' => $line['span'], 'target' => [Manuscript::class, $id], 'method' => $method,
                        'holder' => (object) ['title' => $heading]];
                }
            }
        });

        return [$links, $count];
    }

    /**
     * The headings of a union catalogue (Dena, step 14.969): each links its work, told by the saved links of the copies under
     * it to the next heading, on this page or the ones after it in the volume.
     */
    private function headings(Source $source): array
    {
        $resolver = new \App\Support\PageLinks\HeadingResolver;
        $links = [];
        $count = [];
        $volume = $open = null;
        $works = [];
        $close = function () use ($resolver, &$open, &$links, &$count) {
            if ($open) {
                [$page, $line, $votes] = $open;
                [$work, $method] = $resolver->resolve($line['title'], $line['author'], $votes);
                $method = "heading:{$method}";
                $count[$method] = ($count[$method] ?? 0) + 1;
                if ($work) {
                    $links[] = ['page' => $page, 'ordinal' => null, 'kind' => self::KIND_HEADING, 'text' => $line['title'], 'offset' => $line['at'],
                        'span' => $line['span'], 'target' => [Work::class, $work], 'method' => $method, 'holder' => (object) ['title' => $line['author']]];
                }
            }
            $open = null;
        };
        $this->pages($source, function (PageText $text) use ($source, $close, &$volume, &$open, &$works) {
            if ($volume !== $text->page->volume_number) {
                $close();
                $volume = $text->page->volume_number;
                $works = [];
                foreach (DB::table('source_page_links as l')->join('source_pages as p', 'p.id', '=', 'l.source_page_id')->join('manuscripts as m', 'm.id', '=', 'l.target_id')
                    ->where('p.source_volume_id', $text->page->source_volume_id)->where('l.kind', self::KIND_HOLDING)->where('l.target_type', Manuscript::class)
                    ->whereNull('l.rejected_at')->whereNotNull('m.work_id')->get(['l.source_page_id', 'l.offset', 'm.work_id']) as $l) {
                    $works[$l->source_page_id][$l->offset] = (int) $l->work_id;
                }
            }
            foreach (\App\Support\PageLinks\UnionLines::in((string) $text->page->text) as $line) {
                if ($line['type'] === 'heading') {
                    $close();
                    $open = [$text->page, $line, []];
                } elseif ($open && ($work = $works[$text->page->id][$line['offset']] ?? null)) {
                    $open[2][$work] = ($open[2][$work] ?? 0) + 1;
                }
            }
        });
        $close();

        return [$links, $count];
    }

    /**
     * The headings of a catalogue whose entries are kept (Monzavi, the Hadith manuscripts, step 14.972): each entry no work
     * is tied to links one by the saved links of the copies in it, as Dena's headings do, or by its title and the author
     * named right after it.
     */
    private function entryHeadings(Source $source, string|array $config): array
    {
        // step 14.982: a bibliography without copies, its works told by the author it prints (AuthorLine)
        $style = $config['author'] ?? null;
        $over = $style === 'under' ? DB::table('source_items')->where('source_id', $source->id)->where('kind', SourceItem::KIND_ENTRY)->pluck('title', 'id') : [];
        $resolver = new \App\Support\PageLinks\HeadingResolver;
        $tied = DB::table('source_entries')->where('source_id', $source->id)->where('citable_type', Work::class)->whereNotNull('source_item_id')
            ->pluck('source_item_id')->flip();
        $works = [];
        foreach (DB::table('source_page_links as l')->join('source_pages as p', 'p.id', '=', 'l.source_page_id')->join('source_volumes as v', 'v.id', '=', 'p.source_volume_id')
            ->join('manuscripts as m', 'm.id', '=', 'l.target_id')->where('v.source_id', $source->id)
            ->where('l.kind', self::KIND_HOLDING)->where('l.target_type', Manuscript::class)->whereNull('l.rejected_at')->whereNotNull('m.work_id')
            ->get(['l.source_page_id', 'l.offset', 'm.work_id']) as $l) {
            $works[$l->source_page_id][] = [$l->offset, (int) $l->work_id];
        }
        $votes = $places = [];
        $this->pages($source, function (PageText $text) use ($works, $tied, $style, $over, &$votes, &$places) {
            foreach ($works[$text->page->id] ?? [] as [$offset, $work]) {
                if ($holder = $text->holder($offset)) {
                    $votes[$holder->id][$work] = ($votes[$holder->id][$work] ?? 0) + 1;
                }
            }
            foreach ($text->starts() as [$start, $item]) {
                if ($style === 'under' && $item->kind !== SourceItem::KIND_SUB_ENTRY) {
                    continue;
                }
                if (! $tied->has($item->id) && ($heading = \App\Support\PageLinks\EntryHeading::at($text->page->text, $start, $item, $style, $over[$item->parent_id] ?? null))) {
                    $places[$item->id] = [(object) ['id' => $text->page->id, 'page' => $text->page->page, 'volume_number' => $text->page->volume_number], $heading];
                }
            }
        });
        $links = [];
        $count = [];
        foreach ($places as $id => [$page, $heading]) {
            [$work, $method] = $resolver->resolve($heading['title'], null, $votes[$id] ?? [], $heading['line'] ?? ($style ? '' : null), $heading['death'] ?? null);
            $method = "heading:{$method}";
            $count[$method] = ($count[$method] ?? 0) + 1;
            if ($work) {
                $links[] = ['page' => $page, 'ordinal' => null, 'kind' => self::KIND_HEADING, 'text' => mb_substr($heading['title'], 0, 250), 'offset' => $heading['at'],
                    'span' => $heading['span'], 'target' => [Work::class, $work], 'method' => $method, 'holder' => (object) ['title' => $heading['line']]];
            }
        }

        return [$links, $count];
    }

    /**
     * A bibliography's copy lines by city and library (the Hadith manuscripts' catalogue, step 14.721, LibraryLines): each
     * links its copy as Dena's lines do (UnionLineResolver), under the title of the entry the page holds it in. Monzavi's
     * lines (step 14.962, NumberedLines) stand under a heading that may give the work more names, «توبه = رسالۀ …».
     */
    private function libraryLines(Source $source, array $libraries, string $reader = \App\Support\PageLinks\LibraryLines::class): array
    {
        $resolver = new \App\Support\PageLinks\UnionLineResolver;
        $links = [];
        $count = [];
        $this->pages($source, function (PageText $text) use ($resolver, $libraries, $reader, &$links, &$count) {
            foreach ($reader::in((string) $text->page->text, $libraries) as $line) {
                if ($line['library'] === null) {
                    $count['line:unknown-library'] = ($count['line:unknown-library'] ?? 0) + 1;

                    continue;
                }
                $holder = $text->holder($line['offset']);
                $heading = $holder?->title;
                if ($heading !== null && $reader === \App\Support\PageLinks\NumberedLines::class) {
                    $first = strtok((string) $holder->text, "\n");
                    $heading = str_contains($first, '=') && mb_strlen($first) <= 150 ? preg_replace('/\s*=\s*/u', ' = ', $first) : $heading;
                }
                [$id, $method] = $resolver->resolve($line, $heading);
                // the print's words run together («قواعدالقرآن»), or the site's title goes on («دیوان نشاط اصفهانی»)
                if ($method === 'exact-alone' && $reader === \App\Support\PageLinks\NumberedLines::class && $holder && self::squashedAgree($id, $holder->title)) {
                    $method = 'exact+squashed';
                }
                $method = "line:{$method}";
                $count[$method] = ($count[$method] ?? 0) + 1;
                if ($id) {
                    $links[] = ['page' => $text->page, 'ordinal' => null, 'kind' => self::KIND_HOLDING, 'text' => $line['span'],
                        'offset' => $line['offset'], 'span' => $line['span'], 'target' => [Manuscript::class, $id], 'method' => $method,
                        'holder' => $holder ?? (object) ['title' => null]];
                }
            }
        });

        // two lines at one copy by its page alone: the site has one of several the catalogue page tells of
        $paged = array_count_values(array_map(fn ($l) => $l['target'][1], array_filter($links, fn ($l) => $l['method'] === 'line:page+title')));
        $links = array_values(array_filter($links, fn ($l) => $l['method'] !== 'line:page+title' || $paged[$l['target'][1]] === 1));

        return [$links, $count];
    }

    /**
     * A copy of another library named by its number in a catalogue's prose (the Malek catalogue's «(دانشگاه ۱/ ۴۵۷۶)», step
     * 14.728), or of the catalogue's own library («يراجع النسخة رقم 554/1», Mo'ayyed, step 14.729): $config pattern has the
     * groups a and b, the two numbers in either order (the site writes «4576/1»), b optional; the copy is linked only when
     * the work's title is the item's, read from its line («4 ـ المفید فی‌علم التجوید (عربی) : …»), or from the line above
     * (heading = previous_line).
     */
    private function citedShelfmarks(Source $source, array $config): array
    {
        $resolver = new \App\Support\PageLinks\UnionLineResolver;
        $links = [];
        $count = [];
        $this->pages($source, function (PageText $text) use ($resolver, $config, &$links, &$count) {
            $page = (string) $text->page->text;
            preg_match_all($config['pattern'], $page, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $x) {
                $offset = mb_strlen(substr($page, 0, $x[0][1]));
                $before = substr($page, 0, $x[0][1]);
                $line = substr($before, (int) strrpos("\n" . $before, "\n"));
                // Mo'ayyed's «يراجع النسخة رقم 554/1» has a line of its own under the item's: the last line before it with letters
                if (($config['heading'] ?? null) === 'previous_line') {
                    $lines = array_values(array_filter(explode("\n", substr($before, 0, max(0, strlen($before) - strlen($line)))), fn ($l) => preg_match('/\p{L}{2}/u', $l)));
                    $line = (string) end($lines);
                }
                // the item's title: after its number, up to the language, the colon or slash of its author, a parenthesis or
                // its subject in brackets
                $heading = trim(preg_split('/\s:\s|\s*[(:،,\/\[]|\s(?:از|به‌فارسی|بفارسی|به‌عربی)(?!\p{L})/u', preg_replace('/^\s*[0-9۰-۹]+\s*[ـ\-.]\s*/u', '', $line))[0]);
                $heading = mb_strlen($heading) >= 3 ? $heading : $text->holder($offset)?->title;
                $digits = fn ($n) => strtr($n, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
                [$a, $b] = [$digits($x['a'][0]), isset($x['b']) && $x['b'][1] >= 0 ? $digits($x['b'][0]) : null];
                $found = [null, 'none'];
                foreach ($b === null ? [$a] : array_unique(["{$a}/{$b}", "{$b}/{$a}"]) as $shelf) {
                    [$id, $method] = $resolver->resolve(['city' => $config['city'], 'library' => $config['library'], 'shelfmark' => $shelf,
                        'site_order' => true, 'series' => null, 'volume' => null, 'page' => null], $heading);
                    if ($id && $method === 'exact+title') {
                        $found = [$id, 'shelf:exact+title'];
                        break;
                    }
                    // the catalogue glues words the site parts («الدرةالبهیة», «صلاة‌الجمعة»): the titles with no space
                    if ($id && $method === 'exact-alone' && $heading !== null && self::squashedAgree($id, $heading)) {
                        $found = [$id, 'shelf:exact+squashed'];
                        break;
                    }
                    $found = $found[0] === null && $id ? [null, "shelf:{$method}"] : $found;
                }
                [$id, $method] = $found;
                $method = $id ? $method : ($method === 'none' ? 'shelf:none' : $method);
                $count[$method] = ($count[$method] ?? 0) + 1;
                if ($id) {
                    $span = trim($x['span'][0]);
                    $links[] = ['page' => $text->page, 'ordinal' => null, 'kind' => self::KIND_HOLDING, 'text' => $span,
                        'offset' => mb_strlen(substr($page, 0, $x['span'][1])), 'span' => $span, 'target' => [Manuscript::class, $id],
                        'method' => $method, 'holder' => $text->holder($offset) ?? (object) ['title' => null]];
                }
            }
        });

        return [$links, $count];
    }

    /**
     * Whether the name before a reference («الحسين بن علي الخزاعي الرازي. ياتي بعنوان …», from the last stop or line before
     * it) agrees with the title of the entry found by the start of its title: either it has no word that is not in the
     * name referred to (nor «بن», «أبو», «الشيخ», …), or one of those words is in the title.
     */
    private function subjectAgrees(string $page, int $at, string $named, string $title, \Closure $norm): bool
    {
        $before = mb_substr(substr($page, 0, $at), -150);
        // the last piece with letters: the name may stand on a line of its own above «ياتي بعنوان»
        $pieces = array_values(array_filter(preg_split('/[.\n>؛]/u', $before) ?: [], fn ($p) => preg_match('/\p{L}{2}/u', $p)));
        $subject = $norm((string) end($pieces));
        // a sentence of prose («… كما مر في ترجمة الحسن بن رباط») names no one the reference stands under
        if (substr_count($subject, ' ') >= 8) {
            return true;
        }
        $words = array_diff(explode(' ', $subject), explode(' ', $named),
            ['', 'بن', 'ابن', 'ابو', 'ابی', 'بنت', 'ام', 'شیخ', 'سید', 'و', 'او', 'یقال', 'ه', 'ع', 'ص', 'اقا', 'میرزا', 'ملا', 'حاج', 'مولی', 'مولاهم',
                // Rayhana's «… - در باب سوم کنی ذیلا بعنوان», «که شرح حالش هم بعنوان»
                'در', 'باب', 'کنی', 'اول', 'دوم', 'دویم', 'سوم', 'سیم', 'سیوم', 'قسمت', 'ذیلا', 'زیر', 'تحت', 'که', 'است', 'شرح', 'حال', 'حالش',
                'ترجمه', 'مولف', 'هم', 'نیز', 'اوست', 'وی', 'خاتمه', 'همین', 'کتاب', 'اینجا', 'انشاء', 'الله', 'تعالی']);
        $words = array_filter($words, fn ($w) => mb_strlen($w) >= 2);
        if (! $words) {
            return true;
        }
        $in = explode(' ', $norm($title));
        foreach ($words as $w) {
            if (in_array($w, $in, true)) {
                return true;
            }
        }

        return false;
    }

    /** The first index of a sorted list whose value is not below $key. */
    private function firstFrom(array $sorted, string $key): int
    {
        [$lo, $hi] = [0, count($sorted)];
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            strcmp($sorted[$mid], $key) < 0 ? $lo = $mid + 1 : $hi = $mid;
        }

        return $lo;
    }

    /**
     * Whether a title of the copy's work is the heading, both written with no space, or starts with it (6 letters or more):
     * the catalogue's short title of the site's long one; never a short title of the site's that starts a longer heading,
     * «طلاق الحائض» of «طلاق الحائض والغائب عن زوجته».
     */
    private static function squashedAgree(int $copy, string $heading): bool
    {
        // ItemMatcher::norm drops an article only where a space parts it, so every «ال» goes, on both sides
        $squash = fn (?string $t) => str_replace('ال', '', preg_replace('/[^\p{L}]/u', '', \App\Sources\Bibliography\ItemMatcher::norm((string) $t)));
        $h = $squash($heading);
        $w = DB::table('manuscripts')->join('works', 'works.id', '=', 'manuscripts.work_id')->where('manuscripts.id', $copy)
            ->first(['works.primary_title', 'works.clean_title', 'works.alternative_titles']);
        if (! $w || mb_strlen($h) < 6) {
            return false;
        }
        $titles = [$w->primary_title, $w->clean_title];
        foreach ((array) json_decode((string) $w->alternative_titles, true) as $alt) {
            $titles[] = is_array($alt) ? ($alt['title'] ?? null) : $alt;
        }
        foreach (array_filter($titles, 'is_string') as $title) {
            $t = $squash($title);
            if (mb_strlen($t) >= 6 && ($t === $h || str_starts_with($t, $h))) {
                return true;
            }
        }

        return false;
    }

    /**
     * «(رجوع شود به) شمع و جمع» (Mushar's printed books, step 14.726): the entry of the source itself whose title is the
     * one named, when one entry has it and it is not the entry the reference stands in; $pattern has the group title.
     */
    /**
     * Rawdat's «سيجيء في ترجمة الشيخ ابي اسحاق الاسفرايني المشهور» (step 14.737): without the honours and kin words it opens
     * with, and with «ابی» read «ابو» as a title has it, the longest start of the name (two words at least, «بن» not counted) that
     * stands as whole words inside one title; the words after it are the sentence's own («المشهور», «انه», «رحمه الله»).
     */
    private function seeWithin(string $key, array $within, array $byTitle, \Closure $norm, ?int $holder): array
    {
        $lead = array_map($norm, $within['honours'] ?? []);
        $words = explode(' ', $key);
        while ($words && in_array($words[0], $lead, true)) {
            array_shift($words);
        }
        if ($words && in_array($words[0], ['ابی', 'ابي'], true)) {
            $words[0] = 'ابو';
        }
        // al-A'yan's titles open with the man's own name, after his honours, kunya and titles only («الشيخ أبو منصور احمد بن علي»),
        // where Rawdat's put his kunya and titles after his line («… بن أبان، ابو على الفارسى»): held strictly there (step 14.768)
        $strict = (bool) ($within['strict'] ?? false);
        // «ابن عمنا السيد علي» names a kinsman, not a man
        if ($strict && $words && in_array($words[0], ['بن', 'ابن', 'بنت'], true)) {
            return [[], 'see:none'];
        }
        $least = (int) ($within['min_words'] ?? 2);
        for ($n = count($words); $n > 0; $n--) {
            $name = array_slice($words, 0, $n);
            // a start cut from a longer name needs three words of its own: «الحسن بن جعفر» of «الحسن بن جعفر بن محمد الدوریستی» is
            // anybody's
            // and, held strictly, «عبد الله» is one name: «بكار بن عبد الله» of «بكار بن عبد الله بن مصعب» is two
            $own = count(array_diff($name, ['بن', 'ابن', 'ابو', 'بنت'])) - ($strict ? count(array_keys($name, 'عبد', true)) : 0);
            if ($own < ($n < count($words) ? max($least, 3) : $least)) {
                break;
            }
            if (in_array(end($name), ['بن', 'ابن', 'ابو', 'بنت'], true)) {
                continue;
            }
            $needle = ' ' . implode(' ', $name) . ' ';
            $found = [];
            foreach ($byTitle as $t => $tids) {
                // the man himself, not a father in his line: «… بن احمد بن الحسن» is not «احمد بن الحسن»
                for ($at = strpos(' ' . $t . ' ', $needle); $at !== false; $at = strpos(' ' . $t . ' ', $needle, $at + 1)) {
                    $before = explode(' ', trim(substr(' ' . $t, 0, $at)));
                    if ($strict) {
                        $after = strtok(substr(' ' . $t . ' ', $at + strlen($needle)), ' ');
                        $agrees = $this->ownName($before, $lead, $norm) && ($n === count($words)
                            || (! in_array($words[$n], ['بن', 'ابن', 'بنت'], true) && ! in_array($after, ['بن', 'ابن', 'بنت'], true)));
                    } else {
                        while ($before && in_array(end($before), $lead, true)) {
                            array_pop($before);
                        }
                        $agrees = ! in_array(end($before), ['بن', 'ابن', 'بنت'], true);
                    }
                    if ($agrees) {
                        array_push($found, ...$tids);

                        break;
                    }
                }
            }
            $ids = array_values(array_diff(array_unique($found), [$holder]));
            if ($ids) {
                return count($ids) === 1 ? [$ids, 'see:within'] : [[], 'see:within:several'];
            }
        }

        return [[], 'see:none'];
    }

    /**
     * Whether the words of a title before a name are only the man's honours, kunyas and titles («الشيخ», «أبو منصور», «ركن الدين»,
     * «نظام الملك», «أو»), so that the name is his own and not a father's in his line («… علي بن شهاب الدين أحمد») or another
     * man's («الشريف أحمد الشاعر الشجاع الجواد بن الحسن»): al-A'yan's titles, held strictly (step 14.768).
     */
    private function ownName(array $before, array $lead, \Closure $norm): bool
    {
        $before = array_values(array_filter($before, fn ($w) => $w !== ''));
        $titles = array_map($norm, ['الدين', 'الدولة', 'الملك', 'الملوك', 'الإسلام', 'الشريعة']);
        for ($i = 0; $i < count($before); $i++) {
            $w = $before[$i];
            if (in_array($w, $lead, true) || in_array($w, ['او', 'الخواجه', 'خواجه'], true)) {
                continue;
            }
            if (in_array($w, ['ابو', 'ابی', 'ام'], true) || in_array($before[$i + 1] ?? null, $titles, true)) {
                $i++;

                continue;
            }

            return false;
        }

        return true;
    }

    private function see(Source $source, string|array $config): array
    {
        // al-A'yan's «ياتي بعنوان الحسن بن أبي سعيد هاشم» (step 14.730): a name of three words or more may be the start of
        // one entry's title («… هاشم المكاري»); one of two words only the whole of it
        [$pattern, $prefix] = is_array($config) ? [$config['pattern'], (int) ($config['prefix_words'] ?? 0)] : [$config, 0];
        // Rayhana's entries are by the one name a man is known by («دربندی»): a name of one word is read there
        $least = is_array($config) ? (int) ($config['min_words'] ?? 2) : 2;
        // and its references stand under another name of the same man («ملا ظهوری ← ظهوری»): no check of the name above
        $checked = is_array($config) ? (bool) ($config['subject_check'] ?? true) : false;
        // Rawdat's titles open with a man's honours and run on with his line («الشیخ المتبحر الامام عبد الله بن احمد … بن الخشاب»): a name
        // with no title of its own or of its start is looked for as whole words inside one title (step 14.737)
        $within = is_array($config) ? (array) ($config['within'] ?? []) : [];
        $sorted = [];
        // «آل» is a family, not an article: «آل الشهید ثانی» is not «شهید ثانی» (Rayhana, step 14.733)
        $norm = fn (string $t) => trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\s]/u', ' ',
            \App\Sources\Bibliography\ItemMatcher::norm(preg_replace('/(?<![\p{L}\p{M}])آل(?=\s)/u', 'خاندان', $t)))));
        $byTitle = [];
        foreach (DB::table('source_items')->where('source_id', $source->id)->whereIn('kind', [SourceItem::KIND_ENTRY, SourceItem::KIND_SUB_ENTRY])
            ->get(['id', 'title']) as $item) {
            $byTitle[$norm((string) $item->title)][] = (int) $item->id;
        }
        if ($prefix) {
            $sorted = array_keys($byTitle);
            sort($sorted, SORT_STRING);
        }
        $links = [];
        $count = [];
        $this->pages($source, function (PageText $text) use ($pattern, $prefix, $least, $checked, $within, $norm, $byTitle, $sorted, &$links, &$count) {
            $page = (string) $text->page->text;
            preg_match_all($pattern, $page, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $x) {
                // without the marks around it: «: «اقامة الشهود فی رد الیهود»», «پند تاریخ:»
                preg_match('/^([\s:«»"،,]*)(.*?)[\s:«»"،,.]*$/su', $x['title'][0], $t);
                [$lead, $title] = [$t[1], $t[2]];
                if (mb_strlen($title) < 2) {
                    continue;
                }
                $offset = mb_strlen(substr($page, 0, $x['title'][1])) + mb_strlen($lead);
                $holder = $text->holder($offset);
                $key = $norm($title);
                $words = substr_count($key, ' ') + 1;
                if ($prefix && $words < $least) {
                    $count['see:short'] = ($count['see:short'] ?? 0) + 1;

                    continue;
                }
                $ids = array_values(array_diff($byTitle[$key] ?? [], [$holder?->id]));
                $method = match (count($ids)) { 0 => 'see:none', 1 => 'see', default => 'see:several' };
                // a short whole name («إسماعيل بن علي», «حسين بن قاسم») is held to the name it stands under too
                if ($checked && count($ids) === 1 && $words <= 3
                    && ! $this->subjectAgrees($page, $x[0][1], $key, (string) DB::table('source_items')->where('id', $ids[0])->value('title'), $norm)) {
                    [$ids, $method] = [[], 'see:other-subject'];
                }
                // no entry of that whole title: the one whose title starts with it, of the titles in order
                if (! $ids && $method === 'see:none' && $prefix && $words >= $prefix) {
                    $found = [];
                    for ($i = $this->firstFrom($sorted, $key . ' '); $i < count($sorted) && str_starts_with($sorted[$i], $key . ' '); $i++) {
                        array_push($found, ...$byTitle[$sorted[$i]]);
                    }
                    $ids = array_values(array_diff($found, [$holder?->id]));
                    $method = match (count($ids)) { 0 => 'see:none', 1 => 'see:start', default => 'see:start:several' };
                    // «الحسين البشنوي ياتي بعنوان الحسين بن داود» names a man of many: the name the reference stands under,
                    // when it has a word of its own (a nisba, a title), must share one with the entry's title
                    if ($checked && count($ids) === 1 && ! $this->subjectAgrees($page, $x[0][1], $key, (string) DB::table('source_items')->where('id', $ids[0])->value('title'), $norm)) {
                        [$ids, $method] = [[], 'see:start:other-subject'];
                    }
                }
                if (! $ids && $method === 'see:none' && $within) {
                    [$ids, $method] = $this->seeWithin($key, $within, $byTitle, $norm, $holder?->id);
                }
                $count[$method] = ($count[$method] ?? 0) + 1;
                if (count($ids) === 1) {
                    $links[] = ['page' => $text->page, 'ordinal' => null, 'kind' => self::KIND_REFERENCE, 'text' => $title,
                        'offset' => $offset, 'span' => $title, 'target' => [SourceItem::class, $ids[0]], 'method' => $method,
                        'ref' => ['volume' => null, 'page' => null, 'title' => $title], 'holder' => $holder];
                }
            }
        });

        return [$links, $count];
    }

    /** A citation of another source in a printing the site does not have (step 14.523, EarlierPrinting). */
    private function earlier(Source $source, array $config): array
    {
        // one printing, or a list of them (Kahhala cites al-A'yan's parts and Rawdat's lithograph, step 14.724)
        $configs = array_filter(array_is_list($config) ? $config : [$config], fn ($c) => Source::where('code', $c['source'])->exists());
        $resolvers = array_map(fn ($c) => new EarlierPrinting($c), array_values($configs));
        $links = [];
        $count = [];
        $this->pages($source, function (PageText $text) use ($resolvers, &$links, &$count) {
            foreach ($resolvers as $resolver) {
                foreach ($resolver->in($text) as $cite) {
                    $holder = $text->holder($cite['offset']);
                    [$id, $method] = $resolver->resolve($cite, $holder);
                    $count[$method] = ($count[$method] ?? 0) + 1;
                    if ($id) {
                        $links[] = ['page' => $text->page, 'ordinal' => null, 'kind' => self::KIND_EARLIER, 'text' => $cite['span'],
                            'offset' => $cite['offset'], 'span' => $cite['span'], 'target' => [SourceItem::class, $id], 'method' => $method,
                            'ref' => ['volume' => null, 'page' => null, 'title' => null], 'holder' => $holder];
                    }
                }
            }
        });

        return [$links, $count];
    }

    /** The links of the part made again, but for those an editor rejected. */
    private function save(Source $source, string $part, array $links, array $marks): void
    {
        $now = now();
        $types = match ($part) { 'references' => [SourceItem::class, SourcePage::class], 'earlier' => [SourceItem::class], 'headings' => [Work::class], default => [Manuscript::class] };
        DB::transaction(function () use ($source, $part, $links, $marks, $now, $types) {
            $scope = DB::table('source_page_links')->whereIn('target_type', $types)
                ->where(fn ($q) => $part === 'copies' ? $q->whereIn('kind', $marks)
                    : $q->where('kind', match ($part) { 'holdings' => self::KIND_HOLDING, 'headings' => self::KIND_HEADING, 'earlier' => self::KIND_EARLIER, default => self::KIND_REFERENCE }))
                ->whereIn('source_page_id', DB::table('source_pages')->join('source_volumes', 'source_volumes.id', '=', 'source_pages.source_volume_id')
                    ->where('source_volumes.source_id', $source->id)
                    ->when($this->option('volume'), fn ($q, $v) => $q->where('source_volumes.volume_number', $v))
                    ->select('source_pages.id'));
            $key = fn ($pageId, $ordinal, $offset) => $pageId . ':' . ($part === 'copies' ? $ordinal : $offset);
            $rejected = (clone $scope)->whereNotNull('rejected_at')->get(['source_page_id', 'ordinal', 'offset'])
                ->keyBy(fn ($r) => $key($r->source_page_id, $r->ordinal, $r->offset));
            $deleted = (clone $scope)->whereNull('rejected_at')->delete();
            $rows = [];
            foreach ($links as $l) {
                if (isset($rejected[$key($l['page']->id, $l['ordinal'], $l['offset'])])) {
                    continue;
                }
                [$type, $id] = is_array($l['target']) ? $l['target'] : [$l['target']::class, $l['target']->id];
                $rows[] = [
                    'source_page_id' => $l['page']->id, 'ordinal' => $l['ordinal'], 'offset' => $l['offset'], 'span' => $l['span'],
                    'kind' => $l['kind'], 'text' => mb_substr($l['text'], 0, 500), 'target_type' => $type, 'target_id' => $id,
                    'method' => $l['method'], 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table('source_page_links')->insertOrIgnore($chunk);
            }
            $this->info('Saved ' . count($rows) . " links (removed {$deleted} of the last run, kept " . $rejected->count() . ' rejected)');
        });
    }

    private function sample(array $links, string $part): void
    {
        $out = [];
        $one = fn (string $s) => trim(preg_replace('/\s+/u', ' ', \App\Support\PageMarks::strip($s)));
        foreach (collect($links)->groupBy('method') as $method => $group) {
            $per = (int) $this->option('per-kind');
            $out[] = "===== {$part} {$method} ({$group->count()} links) =====";
            foreach (($group->count() <= $per ? $group : $group->shuffle(13155)->take($per))->values() as $n => $l) {
                $p = $l['page'];
                $p->text ??= DB::table('source_pages')->where('id', $p->id)->value('text');
                $at = $l['offset'] ?? 0;
                $context = $one(mb_substr($p->text, max(0, $at - 90), min(90, $at))) . ' [[' . $l['span'] . ']] ' . $one(mb_substr($p->text, $at + mb_strlen((string) $l['span']), 60));
                if ($part === 'headings') {
                    $w = Work::with('author')->find($l['target'][1]);
                    $target = "#{$w->id} «{$w->primary_title}» {$w->author?->name}";
                } elseif ($part !== 'references' && $part !== 'earlier') {
                    $m = is_array($l['target']) ? Manuscript::with(['work', 'libraryRecord'])->find($l['target'][1]) : $l['target'];
                    $target = "#{$m->id} {$m->libraryRecord?->name} {$m->shelfmark} «" . ($m->work?->title ?? '') . '»';
                    $context = $part === 'holdings' ? $context : '«' . $l['text'] . '» ' . ($l['offset'] === null ? '' : $context);
                } else {
                    [$type, $id] = $l['target'];
                    $target = $type === SourceItem::class
                        ? (fn ($i) => "مدخل ج {$i->volume_number} ص {$i->page_start} «{$i->title}»")(SourceItem::find($id))
                        : "صفحه ج {$l['ref']['volume']} ص {$l['ref']['page']}" . ($l['ref']['title'] ? " (عنوان «{$l['ref']['title']}»)" : '');
                }
                $out[] = sprintf("%s-%d ج %d ص %d، مدخل «%s»: …%s…\n    → %s", $method, $n + 1, $p->volume_number, $p->page,
                    $l['holder']?->title ?? '', $context, $target);
            }
        }
        file_put_contents($this->option('sample') . ".{$part}.txt", implode("\n", $out) . "\n");
        $this->info('Sample written to ' . $this->option('sample') . ".{$part}.txt");
    }
}
