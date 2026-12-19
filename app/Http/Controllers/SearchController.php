<?php

namespace App\Http\Controllers;

use App\Models\Language;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Script;
use App\Models\SearchLog;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Helpers\TextNormalizer;
use App\Models\Subject;
use App\Models\Work;
use App\Support\CopyPlaces;
use App\Support\AuthorInQuery;
use App\Support\DirectAnswer;
use App\Support\MemoryLimit;
use App\Support\ExportQuota;
use App\Support\SearchExport;
use App\Support\SearchFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Meilisearch\Client as MeiliClient;
use Meilisearch\Contracts\MultiSearchFederation;
use Meilisearch\Contracts\SearchQuery;

class SearchController extends Controller
{
    public function index(Request $request)
    {
        // The one tab of people is two (step 14.154); an old link opens the tab it meant
        if ($request->input('type') === 'people') {
            $scribes = $request->input('role') === 'scribe';

            return redirect()->route('search', ['type' => $scribes ? 'scribes' : 'authors'] + $request->except(['type', ...($scribes ? ['role', 'century'] : [])]), 301);
        }
        $data = $this->search($request);

        return is_array($data) ? view('search', $data) : $data;
    }

    /** The tab a request names; none or an unknown one is the works', and the old tab of all people is the authors' */
    public static function tabOf(mixed $type): string
    {
        return $type === 'people' ? 'authors' : (in_array($type, self::TYPES, true) ? $type : 'works');
    }

    public static function isPeople(string $type): bool
    {
        return in_array($type, self::PEOPLE_TABS, true);
    }

    /**
     * The results of the search page and everything the page shows beside them, or a redirect to the one
     * manuscript a search names. An export (backlog item 83, phase 4) asks for one large page of the same results.
     */
    protected function search(Request $request, ?int $exportLimit = null, bool $idsOnly = false, ?array $relaxed = null): array|\Illuminate\Http\RedirectResponse
    {
        $rawQuery = trim((string) $request->input('q', ''));
        $searchQuery = self::phraseQuotes(TextNormalizer::normalize($rawQuery));
        // The words as typed; a search that found nothing with them is run again with fewer (step 14.534)
        $fullQuery = $searchQuery;
        if ($relaxed) {
            $searchQuery = $relaxed['query'];
        }
        $strategy = $relaxed['strategy'] ?? 'all';
        // «کافی | شافی»: any of the parts (phase 8); one part left is a plain search
        $alternatives = self::alternatives($searchQuery);
        if (count($alternatives) === 1) {
            [$searchQuery] = $alternatives;
            $alternatives = [];
        }
        $query = $rawQuery;
        $type = self::tabOf($request->input('type'));
        $scope = self::scopeAvailable($type, (string) $request->input('scope')) ? $request->input('scope') : 'titles_names';
        // Every filter of the tab, defined once for the engine and the database (backlog item 83, phase 5)
        $filters = SearchFilters::fromRequest($request, $type);

        $perPage = $exportLimit ?? (in_array((int) $request->input('per_page'), self::PER_PAGE, true) ? (int) $request->input('per_page') : 20);
        // The chosen order of the tab; none means by relevance, or the tab's own order when browsing (backlog item 83, phase 3)
        $sort = self::SORTS[$type][$request->input('sort')] ?? null;
        $sortKey = $sort ? $request->input('sort') : '';
        // With «estimates», a work of no date is ordered by the middle of its estimated composition (step 14.197)
        // In the database a part is ordered by the year it reads from its whole, as in the index (step 14.315)
        if ($sort && $type === 'works' && $sort[1] === 'composition_year_hijri') {
            $year = \App\Support\WorkParts::compositionYearSql();
            $sort = $filters->get('estimates')
                ? [$sort[0], 'composition_sort_year', $sort[2], str_replace('COALESCE(works.composition_year_hijri,', "COALESCE({$year},", \App\Support\DateEstimates\EstimateText::COMPOSITION_SORT_SQL)]
                : [$sort[0], $sort[1], $sort[2], $year];
        }
        // ...and an author of no death year by the year he was last seen alive (step 14.198)
        if ($sort && $type === 'authors' && $sort[1] === 'era_year' && $filters->get('estimates')) {
            $sort = [$sort[0], 'death_sort_year', $sort[2], 'COALESCE(people.death_year_hijri, ' . \App\Support\DateEstimates\EstimateText::ALIVE_YEAR_SQL . ', people.century_hijri * 100 - 50)'];
        }
        // Only the ids come from the engine; the records come from the database
        $engineSort = fn (array $options) => ($sort ? $options + ['sort' => ["{$sort[1]}:{$sort[2]}"]] : $options) + ['attributesToRetrieve' => ['id']];
        $dbSort = function ($builder) use ($sort) {
            // A field the table lacks (the author's death of a work) is given as an expression
            $expr = $sort[3] ?? $builder->getModel()->getTable() . '.' . $sort[1];

            return $builder->orderByRaw("{$expr} IS NULL")->orderByRaw("{$expr} {$sort[2]}");
        };

        // A search that names a shelfmark or a catalogue page is answered directly (backlog item 83, phase 2);
        // one manuscript is opened at once
        $direct = null;
        if (! $exportLimit && ! $relaxed && $rawQuery !== '' && ! $alternatives && (int) $request->input('page', 1) === 1 && $filters->isEmpty()) {
            $direct = DirectAnswer::for($rawQuery);
            if ($single = $direct?->single()) {
                $this->logSearch($request, $searchQuery, $type, $scope, $filters, 1, 1, clickedPosition: 1);

                return redirect()->route('manuscripts.show', $single);
            }
        }

        $searchAttrs = self::scopeAttributes($type, $scope);
        // The counts beside each filter's choices, among the matches of the words (or all records) within the list
        // the tab is narrowed to; when the engine fails, the stored totals
        $facets = $exportLimit || $idsOnly ? null : $this->facets($type, $searchQuery, $searchAttrs, $filters->contextEngine(), $alternatives, $strategy);
        $options = $exportLimit || $idsOnly ? [] : $this->filterOptions($type, $filters, $facets ?? [], $facets !== null);

        $model = self::MODELS[$type];
        $with = self::WITH[$type];
        // The people show their stored counts, which follow their works and copies (step 14.153)
        $prepare = fn ($q) => match ($type) {
            // A preface is not an entry, and the index leaves it out too
            'sources' => $q->with($with)->where('source_items.kind', '!=', 'preface'),
            default => $q->with($with),
        };

        $matchedFields = [];
        $snippets = [];
        $engineDown = false;
        // Found nothing with every word, no filter and no direct answer: the same search with fewer words (step 14.534)
        $canRelax = ! $relaxed && ! $alternatives && $searchQuery !== '' && $type !== 'sources' && $filters->isEmpty() && ! ($direct && ! $direct->isEmpty());
        $relax = fn () => $canRelax ? $this->relaxation($type, $searchQuery, $searchAttrs, $filters->engine()) : null;
        // Sent here from a tab that had nothing with every word (step 14.714)
        $fromTab = in_array($request->input('from'), self::TYPES, true) && $request->input('from') !== $type ? $request->input('from') : null;
        // «قانون ابن سینا»: the title words once more among the named author's works, ranked up (step 14.128)
        $byAuthor = $type === 'works' && ! $relaxed && ! $alternatives && ! $sort && $searchQuery !== '' && in_array($scope, ['titles_names', 'all'], true)
            ? AuthorInQuery::split($searchQuery) : null;
        if ($alternatives || $byAuthor) {
            $index = self::INDEXES[$type];
            $engineFilter = $filters->engine();
            $queries = $alternatives
                ? fn (callable $tune) => self::partQueries($index, $alternatives, $searchAttrs, $engineFilter, $tune)
                : fn (callable $tune) => AuthorInQuery::queries($index, $searchQuery, $byAuthor, $searchAttrs, $engineFilter, $tune);
            try {
                $results = $this->anyOf($request, $type, $queries, $searchAttrs, $sort, $dbSort, $prepare, $perPage, $exportLimit, $idsOnly, $snippets, $matchedFields);
            } catch (\Meilisearch\Exceptions\ApiException|\Meilisearch\Exceptions\CommunicationException|\Meilisearch\Exceptions\TimeOutException $e) {
                report($e);
                $engineDown = true;
                $results = $idsOnly ? [] : new \Illuminate\Pagination\LengthAwarePaginator([], 0, $perPage, 1, ['path' => $request->url(), 'query' => $request->query()]);
            }
            if ($idsOnly) {
                if (! $results && ! $engineDown && ($again = $relax())) {
                    return $this->search($request, $exportLimit, $idsOnly, $again);
                }

                return ['type' => $type, 'query' => $query, 'ids' => $results];
            }
        } elseif ($searchQuery !== '') {
            $engineFilter = $filters->engine();
            $builder = $model::search($searchQuery, function ($meili, $searchQuery, $options) use ($type, $searchAttrs, $engineFilter, $engineSort, $exportLimit, $strategy, &$matchedFields, &$snippets) {
                $options = $engineSort($options);
                $options['matchingStrategy'] = $strategy;
                if ($type === 'sources' && ! $exportLimit) {
                    // The words in their place in the printed text, marked; \x01 and \x02 survive the escaping of the page
                    $options = ['attributesToRetrieve' => ['id', 'title', 'text'], 'attributesToCrop' => ['text:36'], 'cropMarker' => '…',
                        'attributesToHighlight' => ['title', 'text'], 'highlightPreTag' => "\x01", 'highlightPostTag' => "\x02"] + $options;
                }
                if ($searchAttrs) {
                    $options['attributesToSearchOn'] = $searchAttrs;
                } elseif ($type === 'works') {
                    // Only the "all" scope reaches text fields; record which fields matched to explain the hit
                    $options['showMatchesPosition'] = true;
                }
                if ($engineFilter) {
                    $options['filter'] = $engineFilter;
                }
                $result = $meili->search($searchQuery, $options);
                foreach ($result->getHits() as $hit) {
                    $matchedFields[$hit['id']] = array_keys($hit['_matchesPosition'] ?? []);
                    if (isset($hit['_formatted'])) {
                        $snippets[$hit['id']] = ['title' => $hit['_formatted']['title'] ?? null, 'text' => $hit['_formatted']['text'] ?? null];
                    }
                }

                return $result;
            });
            if ($idsOnly) {
                // A queued export: only the ids, in the order of the results, up to its limit
                $ids = $builder->take($exportLimit)->keys()->map(fn ($id) => (int) $id)->all();
                if (! $ids && ($again = $relax())) {
                    return $this->search($request, $exportLimit, $idsOnly, $again);
                }

                return ['type' => $type, 'query' => $query, 'ids' => $ids];
            }
            // No query() callback: with one, Scout counts the total by fetching every match from the engine and
            // counting it in the database (40 s for «کافی» in production). The relations are loaded for the page alone.
            try {
                $results = $builder->paginate($perPage)->withQueryString();
            } catch (\Meilisearch\Exceptions\ApiException|\Meilisearch\Exceptions\CommunicationException|\Meilisearch\Exceptions\TimeOutException $e) {
                // The engine is down or an index is still being built: an empty page that says so, not an error page;
                // the admins still hear of it (bootstrap/app.php)
                report($e);
                $engineDown = true;
                $results = new \Illuminate\Pagination\LengthAwarePaginator([], 0, $perPage, 1, ['path' => $request->url(), 'query' => $request->query()]);
            }
            if (! $engineDown) {
                $results->getCollection()->load($with);
            }
        } else {
            $builder = $filters->apply($prepare($model::query()));
            $ordered = $sort ? $dbSort($builder) : match ($type) {
                'works' => $builder->orderByDesc('works.manuscripts_count'),
                // The stored count: ordering by the counted one counts every person's works first
                'authors' => $builder->orderByDesc('people.works_count')->orderBy('people.id'),
                'scribes' => $builder->orderByDesc('people.manuscripts_count')->orderBy('people.id'),
                'sources' => $builder->orderBy('source_items.volume_number')->orderBy('source_items.position'),
                default => $builder->orderBy('manuscripts.id'),
            };
            if ($idsOnly) {
                $table = $ordered->getModel()->getTable();

                return ['type' => $type, 'query' => $query, 'ids' => $ordered->setEagerLoads([])->limit($exportLimit)->pluck("{$table}.id")->map(fn ($id) => (int) $id)->all()];
            }
            $results = $ordered->paginate($perPage)->withQueryString();
        }

        if (! $engineDown && $results->total() === 0 && $canRelax) {
            // A title searched among the authors («حیاه القلوب»): the tab that has every word, rather than fewer words here (step 14.714)
            if (! $exportLimit && ! $idsOnly && ! $fromTab && (int) $request->input('page', 1) === 1 && ($tab = $this->tabWithEveryWord($type, $fullQuery, $scope))) {
                return redirect()->route('search', ['q' => $rawQuery, 'type' => $tab, 'scope' => $scope, 'from' => $type]);
            }
            if ($again = $relax()) {
                return $this->search($request, $exportLimit, $idsOnly, $again);
            }
        }

        if ($type === 'sources') {
            foreach ($results as $item) {
                $item->snippet = $snippets[$item->id] ?? null;
            }
            if (! $exportLimit) {
                $this->addSourceLinks($results);
            }
        }

        // The words of each field are looked up by the engine first; when it failed, nothing was found (step 14.100)
        if ($filters->fieldMatches()['failed'] ?? false) {
            $engineDown = true;
        }

        if ($type === 'works' && ! $exportLimit) {
            foreach ($results as $work) {
                $work->match_reason = self::workMatchReason($matchedFields[$work->id] ?? []);
            }
            $this->addCopyCenturies($results);
        }

        // The other tabs count every word as typed, so a relaxed page still tells where all of them are found
        $tabCounts = $searchQuery !== '' && ! $exportLimit ? $this->tabCounts($fullQuery, $scope, $type, $results->total(), $alternatives) : [];
        $suggestion = ! $exportLimit && ($results->total() === 0 || $relaxed) && $fullQuery !== '' ? $this->getDidYouMeanSuggestion($fullQuery, $type) : null;
        // Beside results of fewer words only a near spelling of the same words: «ایها الوالد» → «ایها الولد», not
        // «تحفه الزهرا» → «تحفه الزایر» (step 14.714)
        if ($suggestion && $relaxed && self::closeness($fullQuery, $suggestion) < self::RELAXED_SUGGESTION_CLOSENESS) {
            $suggestion = null;
        }
        // What the direct answer shows (the entries of a catalogue page, the libraries of a number) is found too:
        // «ذریعه ج ۳ ص ۴۰۲» is not a search that found nothing (step 14.533)
        $found = $results->total() + ($direct ? $direct->count() : 0);
        $searchLogId = $exportLimit || $engineDown ? null : $this->logSearch($request, $fullQuery, $type, $scope, $filters, $found, $results->currentPage(), relaxed: $relaxed['kind'] ?? ($fromTab ? 'tab' : null));

        return compact('results', 'query', 'type', 'scope', 'filters', 'options', 'sortKey', 'perPage', 'direct', 'searchLogId', 'engineDown',
            'tabCounts', 'suggestion', 'relaxed', 'fromTab');
    }

    /**
     * The engine's counts of the values of each filter among the matches of the words, or among all records when
     * there are none, within the context filter and before the others; null when the engine fails
     */
    protected function facets(string $type, string $searchQuery, ?array $searchAttrs, ?string $context = null, array $alternatives = [], string $strategy = 'all'): ?array
    {
        $names = [
            'works' => ['subjects', 'languages', 'era_year', 'work_form', 'bibliographies', 'has_autograph'],
            'manuscripts' => ['library_id', 'city', 'scripts', 'copy_century', 'subjects', 'languages', 'is_facsimile', 'note_types', ...array_keys(SearchFilters::FLAGS)],
            'authors' => ['life_centuries', 'is_author', 'is_scribe', 'is_translator', 'is_donor', 'life_cities', 'life_kinds'],
            'scribes' => ['copy_centuries', 'copy_cities', 'is_author', 'is_translator', 'life_cities', 'life_kinds'],
            'sources' => ['source_id', 'volume_number'],
        ][$type];
        $index = self::INDEXES[$type];
        try {
            if ($alternatives) {
                // Any of the parts: the engine merges the counts of their matches
                return app(MeiliClient::class)->multiSearch(self::partQueries($index, $alternatives, $searchAttrs, $context),
                    (new MultiSearchFederation)->setLimit(0)->setFacetsByIndex([$index => $names])->setMergeFacets(['maxValuesPerFacet' => 500]))['facetDistribution'] ?? [];
            }
            $options = ['matchingStrategy' => $strategy, 'facets' => $names, 'limit' => 0];
            if ($searchAttrs && $searchQuery !== '') {
                $options['attributesToSearchOn'] = $searchAttrs;
            }
            if ($context) {
                $options['filter'] = $context;
            }

            return app(MeiliClient::class)->index($index)->search($searchQuery, $options)->getFacetDistribution() ?? [];
        } catch (\Throwable $e) {
            Log::warning("Meilisearch {$type} facets failed: " . $e->getMessage());

            return null;
        }
    }

    /**
     * The choices of each filter in the sidebar, with how many matches each has: counted by the engine ($counted:
     * counts are known), or the stored totals when it failed. A chosen value stays in its list even with no match.
     */
    protected function filterOptions(string $type, SearchFilters $filters, array $facets, bool $counted): array
    {
        $options = [];
        $count = fn (string $facet, $value) => $counted ? (int) ($facets[$facet][$value] ?? 0) : null;
        $centuries = function (string $facet) use ($facets, $counted) {
            if (! $counted) {
                return array_fill_keys(range(3, 14), null);
            }
            $byCentury = [];
            foreach ($facets[$facet] ?? [] as $year => $n) {
                if ($year >= 1 && $year <= 1500) {
                    $c = (int) ceil($year / 100);
                    $byCentury[$c] = ($byCentury[$c] ?? 0) + $n;
                }
            }
            ksort($byCentury);

            return $byCentury;
        };

        if ($type === 'sources') {
            // The sources whose entries are searchable, and the volumes of the one chosen
            $options['sources'] = \App\Models\Source::whereIn('id', SourceItem::query()->select('source_id')->distinct())->orderBy('rank')->orderBy('id')->get()
                ->each(fn ($src) => $src->matching_count = $count('source_id', $src->id));
            $options['volumes'] = $filters->source
                ? collect($facets['volume_number'] ?? [])->mapWithKeys(fn ($n, $v) => [(int) $v => $n])->sortKeys()->all()
                : [];

            return $options;
        }

        if (self::isPeople($type)) {
            // The centuries of an author's life (step 14.247); the copies of a scribe, who almost never has a date of death (step 14.155)
            $options['centuries'] = $counted ? collect($facets[$type === 'scribes' ? 'copy_centuries' : 'life_centuries'] ?? [])
                ->mapWithKeys(fn ($n, $c) => [(int) $c => $n])->filter(fn ($n, $c) => $c >= 1 && $c <= 15)->sortKeys()->all()
                : array_fill_keys(range($type === 'scribes' ? 3 : 1, 15), null);
            // A role nobody of the matches has is left out, unless it is the one chosen
            $options['roles'] = collect(SearchFilters::TAB_ROLES[$type])->mapWithKeys(fn ($role) => [$role => [__(SearchFilters::ROLES[$role]), $count("is_{$role}", 'true')]])
                ->filter(fn ($option, $role) => ! $counted || $option[1] > 0 || $filters->get('role') === $role)->all();
            if ($type === 'scribes') {
                $cities = $counted ? collect($facets['copy_cities'] ?? [])->sortDesc()->all() : array_fill_keys(array_keys(CopyPlaces::cities()), null);
                $options['copyCities'] = $cities + ($filters->get('copy_city') ? [$filters->get('copy_city') => $cities[$filters->get('copy_city')] ?? 0] : []);
            }
            // The cities and kinds of the approved periods of a life (step 14.369); uncounted, those that have a period at all
            $options['lifeCities'] = $counted ? collect($facets['life_cities'] ?? [])->sortDesc()->all()
                : array_fill_keys(\App\Models\PersonPeriod::where('status', \App\Models\PersonPeriod::APPROVED)->whereNotNull('city')
                    ->selectRaw('city, COUNT(DISTINCT person_id) AS n')->groupBy('city')->orderByDesc('n')->pluck('city')->all(), null);
            $options['lifeKinds'] = collect(\App\Models\PersonPeriod::KINDS)->map(fn ($label, $kind) => [__($label), $count('life_kinds', $kind)])->all();

            return $options;
        }

        // Subjects: a parent counts its children's matches too
        $subjects = Subject::with(['parent', 'children'])->where('works_count', '>', 0)->get();
        foreach ($subjects as $s) {
            $s->matching_count = $counted
                ? collect([$s, ...$s->children])->sum(fn ($x) => $facets['subjects'][$x->name] ?? 0)
                : ($type === 'works' ? $s->works_count : null);
        }
        $options['subjects'] = $subjects->filter(fn ($s) => ! $counted || $s->matching_count > 0 || $s->id === $filters->subject?->id)
            ->sortByDesc('matching_count')->values();
        $options['languages'] = Language::where('works_count', '>', 0)->orderByDesc('works_count')->get()
            ->each(fn ($l) => $l->matching_count = $counted ? (int) ($facets['languages'][$l->name] ?? 0) : ($type === 'works' ? $l->works_count : null))
            ->filter(fn ($l) => ! $counted || $l->matching_count > 0 || $l->id === $filters->language?->id)
            ->sortByDesc('matching_count')->values();

        if ($type === 'works') {
            $options['centuries'] = $centuries('era_year');
            $options['workForms'] = collect(SearchFilters::WORK_FORMS)->map(fn ($label, $form) => [__($label), $count('work_form', $form)])->all();
            $options['sources'] = \App\Models\Source::whereIn('kind', SearchFilters::SOURCE_KINDS)->orderBy('rank')->orderBy('id')->get()
                ->each(fn ($s) => $s->matching_count = $count('bibliographies', $s->id));
            $options['autographs'] = $count('has_autograph', 'true');

            return $options;
        }

        // Manuscripts: every library, so one with few matches can still be chosen
        $libCounts = $facets['library_id'] ?? [];
        $options['libraries'] = Library::where('manuscripts_count', '>', 0)->orderByDesc('manuscripts_count')->get(['id', 'name', 'full_name', 'city', 'manuscripts_count'])
            ->each(fn ($l) => $l->matching_count = $counted ? (int) ($libCounts[$l->id] ?? 0) : $l->manuscripts_count)
            ->filter(fn ($l) => ! $counted || $l->matching_count > 0 || $filters->libraries->contains('id', $l->id))
            ->sortByDesc('matching_count')->values();
        $options['cities'] = $counted
            ? collect($facets['city'] ?? [])->sortDesc()->all()
            : Library::where('manuscripts_count', '>', 0)->whereNotNull('city')->where('city', '!=', '')
                ->selectRaw('city, SUM(manuscripts_count) AS n')->groupBy('city')->orderByDesc('n')->pluck('n', 'city')->map(fn ($n) => (int) $n)->all();
        $options['scripts'] = Script::where('manuscripts_count', '>', 0)->orderByDesc('manuscripts_count')->get()
            ->each(fn ($s) => $s->matching_count = $counted ? (int) ($facets['scripts'][$s->name] ?? 0) : $s->manuscripts_count)
            ->filter(fn ($s) => ! $counted || $s->matching_count > 0 || $s->id === $filters->script?->id)
            ->sortByDesc('matching_count')->values();
        // The copies whose whole date lies in each century, as the century filter takes them (step 14.114)
        $options['centuries'] = $counted ? collect($facets['copy_century'] ?? [])->mapWithKeys(fn ($n, $c) => [(int) $c => $n])
            ->filter(fn ($n, $c) => $c >= 1 && $c <= 15)->sortKeys()->all() : array_fill_keys(range(3, 14), null);
        $options['flags'] = collect(SearchFilters::FLAGS)->map(fn ($label, $flag) => [__($label), $count($flag, 'true')])->all();
        // The types of the copies' notes, section by section as the copy's page shows them (step 14.269)
        $options['noteTypes'] = collect(\App\Models\ManuscriptNote::GROUPS)->flatMap(fn ($group) => collect($group['types'])->reject(fn ($t) => $t === 'other')
            ->mapWithKeys(fn ($t) => [$t => [__(\App\Models\ManuscriptNote::TYPES[$t]), $count('note_types', $t)]]))->all();
        $options['facsimile'] = ['0' => $count('is_facsimile', 'false'), '1' => $count('is_facsimile', 'true')];
        $options['copyCities'] = array_keys(CopyPlaces::cities());

        return $options;
    }

    /** The most results a search with «|» and a chosen order is sorted among: the engine cannot sort a union */
    public const ANY_OF_SORT_LIMIT = 10000;

    /**
     * Every kind of quotation mark is the engine's exact phrase "شرح لمعه" (step 14.472): the double ones «» “” „ ‟
     * ″ ＂ 〝〞 at once, and the single ones ‹› ‘’ ‚ ‛ ' and 「」 only when they come in a pair around words, since a
     * lone one is an apostrophe («Ma'mun»)
     */
    public static function phraseQuotes(string $searchQuery): string
    {
        $searchQuery = str_replace(['«', '»', '“', '”', '„', '‟', '″', '＂', '〝', '〞', '〟'], '"', $searchQuery);

        return preg_replace(
            ["/(?<!\\pL)['‘’‚‛](?=\\S)([^'‘’‚‛\"]+?)(?<=\\S)['‘’‚‛](?!\\pL)/u", '/‹([^‹›"]+)›/u', '/[「『]([^「」『』"]+)[」』]/u'],
            '"$1"',
            $searchQuery,
        );
    }

    /** The parts of «الف | ب | ج», at most five; an empty part is dropped */
    public static function alternatives(string $searchQuery): array
    {
        if (! str_contains($searchQuery, '|')) {
            return [];
        }

        return array_slice(array_values(array_filter(array_map('trim', explode('|', $searchQuery)), fn ($p) => $p !== '')), 0, 5);
    }

    /** One engine query per part, in the same scope and filter */
    public static function partQueries(string $index, array $alternatives, ?array $searchAttrs, ?string $filter = null, ?callable $tune = null): array
    {
        return array_map(function ($part) use ($index, $searchAttrs, $filter, $tune) {
            $query = (new SearchQuery)->setIndexUid($index)->setQuery($part)->setMatchingStrategy('all');
            $searchAttrs && $query->setAttributesToSearchOn($searchAttrs);
            $filter && $query->setFilter([$filter]);

            return $tune ? $tune($query) : $query;
        }, $alternatives);
    }

    /**
     * A search for any of several parts (phase 8), as one federated search of the engine: the matches of all parts,
     * each once, ranked together. A title with its author's name is searched the same way (step 14.128). The engine ranks a union by relevance only, so a chosen order is applied by the
     * database to the first ANY_OF_SORT_LIMIT matches.
     */
    protected function anyOf(Request $request, string $type, callable $queries, ?array $searchAttrs, ?array $sort, callable $dbSort,
        callable $prepare, int $perPage, ?int $exportLimit, bool $idsOnly, array &$snippets, array &$matchedFields): array|\Illuminate\Pagination\LengthAwarePaginator
    {
        $index = self::INDEXES[$type];
        $model = self::MODELS[$type];
        $table = (new $model)->getTable();
        $page = max(1, (int) $request->input('page', 1));
        $tune = function (SearchQuery $q) use ($type, $searchAttrs, $exportLimit, $sort) {
            if ($type === 'sources' && ! $exportLimit && ! $sort) {
                return $q->setAttributesToRetrieve(['id', 'title', 'text'])->setAttributesToCrop(['text:36'])->setCropMarker('…')
                    ->setAttributesToHighlight(['title', 'text'])->setHighlightPreTag("\x01")->setHighlightPostTag("\x02");
            }
            if ($type === 'works' && ! $searchAttrs) {
                $q->setShowMatchesPosition(true);
            }

            return $q->setAttributesToRetrieve(['id']);
        };
        $federated = fn (int $limit, int $offset) => app(MeiliClient::class)->multiSearch($queries($tune),
            (new MultiSearchFederation)->setLimit($limit)->setOffset($offset));

        if ($sort) {
            $ids = array_column($federated(self::ANY_OF_SORT_LIMIT, 0)['hits'] ?? [], 'id');
            $ordered = $dbSort($prepare($model::query())->whereIn("{$table}.id", $ids ?: [0]));

            return $idsOnly
                ? $ordered->setEagerLoads([])->limit($exportLimit)->pluck("{$table}.id")->map(fn ($id) => (int) $id)->all()
                : $ordered->paginate($perPage)->withQueryString();
        }

        $result = $idsOnly ? $federated($exportLimit, 0) : $federated($perPage, ($page - 1) * $perPage);
        $ids = [];
        foreach ($result['hits'] ?? [] as $hit) {
            $ids[] = (int) $hit['id'];
            $matchedFields[$hit['id']] = array_keys($hit['_matchesPosition'] ?? []);
            if (isset($hit['_formatted'])) {
                $snippets[$hit['id']] = ['title' => $hit['_formatted']['title'] ?? null, 'text' => $hit['_formatted']['text'] ?? null];
            }
        }
        if ($idsOnly) {
            return $ids;
        }
        $records = $prepare($model::query())->whereIn("{$table}.id", $ids ?: [0])->get()->keyBy('id');

        return new \Illuminate\Pagination\LengthAwarePaginator(collect($ids)->map(fn ($id) => $records->get($id))->filter()->values(),
            (int) ($result['estimatedTotalHits'] ?? count($ids)), $perPage, $page, ['path' => $request->url(), 'query' => $request->query()]);
    }

    /** The works of the site each printed entry of the page is tied to, a reviewed tie first */
    protected function addSourceLinks($results): void
    {
        $links = SourceEntry::with('citable:id,primary_title,slug')
            ->whereIn('source_item_id', $results->pluck('id'))->where('citable_type', Work::class)
            ->where('status', '!=', SourceEntry::STATUS_REJECTED)
            ->orderByRaw('status = ? desc', [SourceEntry::STATUS_VERIFIED])->get()
            ->filter(fn ($l) => $l->citable)->groupBy('source_item_id');
        foreach ($results as $item) {
            $item->linked_works = ($links->get($item->id) ?? collect())->pluck('citable')->unique('id')->values();
        }
    }

    /** Beside each work of the page: the centuries its manuscripts were copied in, and whether one is the author's own */
    protected function addCopyCenturies($results): void
    {
        $workIds = $results->pluck('id')->filter()->all();
        if (empty($workIds)) {
            return;
        }
        $allYearsByWork = Manuscript::whereIn('work_id', $workIds)
            ->whereNotNull('copy_date_hijri_year')
            ->where('copy_date_hijri_year', '>=', 300)
            ->where('copy_date_hijri_year', '<=', 1500)
            ->select('work_id', 'copy_date_hijri_year')
            ->distinct()
            ->get()
            ->groupBy('work_id');
        $autographWorkIds = Manuscript::whereIn('work_id', $workIds)->where('is_autograph', true)->pluck('work_id')->flip()->all();

        foreach ($results as $work) {
            $work->has_autograph = isset($autographWorkIds[$work->id]);

            $minAllowedYear = 300;
            if ($work->effective_composition_year) {
                $minAllowedYear = max($minAllowedYear, $work->effective_composition_year - 40);
            } elseif ($work->author?->death_year_hijri) {
                $minAllowedYear = max($minAllowedYear, $work->author->death_year_hijri - 90);
            } elseif ($work->author?->century_hijri) {
                $minAllowedYear = max($minAllowedYear, ($work->author->century_hijri - 2) * 100);
            }

            $years = ($allYearsByWork->get($work->id) ?? collect())
                ->pluck('copy_date_hijri_year')
                ->filter(fn ($y) => $y >= $minAllowedYear);

            if ($years->isNotEmpty()) {
                $minCentury = (int) ceil($years->min() / 100);
                $maxCentury = (int) ceil($years->max() / 100);
                $work->copy_century_text = ($minCentury === $maxCentury)
                    ? __('قرن :min هـ.ق', ['min' => $minCentury])
                    : __('از قرن :min تا :max هـ.ق', ['min' => $minCentury, 'max' => $maxCentury]);
            } else {
                $work->copy_century_text = null;
            }
        }
    }

    /**
     * Each tab's orders: key => [label, field, direction, the database expression when the table lacks the field];
     * the fields are sortable in the index
     * The labels are Persian keys, translated where they are shown (search.blade.php)
     * @i18n
     */
    public const SORTS = [
        'works' => [
            'manuscripts' => ['بیشترین نسخه', 'manuscripts_count', 'desc'],
            'oldest' => ['کهن‌ترین تألیف', 'composition_year_hijri', 'asc'],
            'newest' => ['تازه‌ترین تألیف', 'composition_year_hijri', 'desc'],
            'author_oldest' => ['کهن‌ترین مؤلف', 'author_death_year', 'asc', '(SELECT ' . \App\Models\Person::ERA_YEAR_SQL . ' FROM people WHERE people.id = works.author_id)'],
            'author_newest' => ['تازه‌ترین مؤلف', 'author_death_year', 'desc', '(SELECT ' . \App\Models\Person::ERA_YEAR_SQL . ' FROM people WHERE people.id = works.author_id)'],
        ],
        'manuscripts' => [
            'oldest' => ['کهن‌ترین کتابت', 'copy_date_hijri_year', 'asc'],
            'newest' => ['تازه‌ترین کتابت', 'copy_date_hijri_year', 'desc'],
            'folios' => ['بیشترین برگ', 'folios', 'desc'],
        ],
        'authors' => [
            // by the death year, or the middle of the century of a person known by the century alone (step 14.213)
            'oldest' => ['کهن‌ترین وفات', 'era_year', 'asc', \App\Models\Person::ERA_YEAR_SQL],
            'newest' => ['تازه‌ترین وفات', 'era_year', 'desc', \App\Models\Person::ERA_YEAR_SQL],
            'works' => ['بیشترین اثر', 'works_count', 'desc'],
        ],
        // A scribe by the copies: how many, and the years they lie between (people.scribed_from, scribed_to)
        'scribes' => [
            'manuscripts' => ['بیشترین نسخه', 'manuscripts_count', 'desc'],
            'oldest' => ['کهن‌ترین کتابت', 'scribed_from', 'asc'],
            'newest' => ['تازه‌ترین کتابت', 'scribed_to', 'desc'],
        ],
        'sources' => [],
    ];

    /** The relations each tab's results show */
    public const WITH = [
        'works' => ['author', 'subjects', 'languages'],
        'manuscripts' => ['citedEntry', 'work.author', 'scribe', 'libraryRecord', 'scripts', 'notes'],
        'authors' => [],
        'scribes' => [],
        'sources' => ['source'],
    ];

    /**
     * The search tabs: works, manuscripts, the people in two tabs (step 14.154), and the printed entries of the
     * sources (phase 7). The authors and the scribes are the same records in the same index, divided by
     * SearchFilters::tabEngine; someone who is both is in both.
     */
    public const TYPES = ['works', 'manuscripts', 'authors', 'scribes', 'sources'];

    public const PEOPLE_TABS = ['authors', 'scribes'];

    public const INDEXES = ['works' => 'works_index', 'manuscripts' => 'manuscripts_index', 'authors' => 'people_index', 'scribes' => 'people_index', 'sources' => 'source_items_index'];

    public const MODELS = ['works' => Work::class, 'manuscripts' => Manuscript::class, 'authors' => Person::class, 'scribes' => Person::class, 'sources' => SourceItem::class];

    /**
     * The name of each tab, and of one of its records; translated where shown (search.blade.php)
     * @i18n
     */
    public const LABELS = [
        'works' => ['آثار', 'اثر'],
        'manuscripts' => ['نسخه‌ها', 'نسخه'],
        'authors' => ['پدیدآوران', 'پدیدآور'],
        'scribes' => ['کاتبان', 'کاتب'],
        'sources' => ['منابع', 'مدخل'],
    ];

    public const PER_PAGE = [20, 50, 100];

    /**
     * Records the search for the admin's search stats (backlog item 83) and returns its id, which the page
     * sends back with the rank of the result opened. Only a search's first page, by a person, with a query
     * or a filter, is counted; browsing on to page 2 is not a new search.
     */
    protected function logSearch(Request $request, string $searchQuery, string $type, string $scope, SearchFilters $searchFilters, int $total, int $page, ?int $clickedPosition = null, string $kind = SearchLog::KIND_SEARCH, ?string $format = null, ?string $relaxed = null): ?int
    {
        $filters = $searchFilters->values;
        // An export of everything counts too; a bare page without words or filters is not a search; nor is a
        // scanner's probe of the page (step 14.534)
        if (($searchQuery === '' && ! $filters && $kind === SearchLog::KIND_SEARCH) || $page > 1 || ! SearchLog::isCountable($request) || SearchLog::isProbe($searchQuery)) {
            return null;
        }
        // One of the examples under the home search box, opened as it is, is counted apart (step 14.534)
        if ($kind === SearchLog::KIND_SEARCH && ! $filters && $request->boolean('ex')) {
            $kind = SearchLog::KIND_EXAMPLE;
        }

        try {
            return SearchLog::create([
                'query' => mb_substr($searchQuery, 0, 200),
                'type' => $type,
                'scope' => $scope,
                'filters' => $filters ?: null,
                'results_count' => $total,
                'relaxed' => $relaxed,
                'clicked_position' => $clickedPosition,
                'is_member' => $request->user() !== null,
                // Kept with the account unless the user turned it off in «حساب من»
                'user_id' => $request->user()?->search_history ? $request->user()->id : null,
                'kind' => $kind,
                'format' => $format,
            ])->id;
        } catch (\Throwable $e) {
            // The stats must never break the search
            Log::warning('Search log failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * The results of a search as an Excel or CSV file, with its filters and order (backlog item 83, phase 4):
     * the first GUEST_LIMIT rows for a guest, MEMBER_LIMIT for a signed-in user.
     */
    public function export(Request $request)
    {
        // each file is cut to the rows the day's quota leaves (backlog item 202)
        $remaining = ExportQuota::remaining($request->user(), $request->ip());
        if ($remaining === 0) {
            return ExportQuota::refuse($request->user());
        }
        $limit = min($request->user() ? SearchExport::MEMBER_LIMIT : SearchExport::GUEST_LIMIT, $remaining);
        // Room for the largest file above php-fpm's 128 MB; the route is throttled
        MemoryLimit::raiseTo('192M');
        $data = $this->search($request->merge(['page' => 1]), $limit);
        $type = $data['type'];
        // Exports count in the search stats too (backlog item 85)
        $this->logSearch($request, TextNormalizer::normalize($data['query']), $type, $data['scope'], $data['filters'],
            $data['results']->total(), 1, kind: SearchLog::KIND_EXPORT, format: $request->input('format') === 'csv' ? 'csv' : 'xlsx');
        $name = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', 'فهارس-' . self::LABELS[$type][0] . '-' . $data['query']), '-');
        ExportQuota::take($request->user(), $request->ip(), $data['results']->count());

        return SearchExport::download($data['results'] ?? [], $type, $request->input('format') === 'csv' ? 'csv' : 'xlsx', $name);
    }

    /** The ids of a search's results, in order, for a queued export (App\Jobs\ExportSearchResults) */
    public function exportIds(Request $request, int $limit): array
    {
        return $this->search($request->merge(['page' => 1]), $limit, idsOnly: true);
    }

    /**
     * A file larger than MEMBER_LIMIT rows, built in the queue; the user is told when it is ready (backlog item 83,
     * phase 4). For signed-in users only.
     */
    public function queueExport(Request $request)
    {
        $format = $request->input('format') === 'csv' ? 'csv' : 'xlsx';
        $params = $request->except(['_token', 'format', 'page', 'per_page', 'total']);
        // the rows are counted against the day's quota when the file is asked for (backlog item 202)
        $rows = min(max(1, (int) $request->input('total', SearchExport::QUEUED_LIMIT)), SearchExport::QUEUED_LIMIT, ExportQuota::remaining($request->user(), $request->ip()));
        if ($rows === 0) {
            return ExportQuota::refuse($request->user());
        }
        ExportQuota::take($request->user(), $request->ip(), $rows);
        \App\Jobs\ExportSearchResults::dispatch($request->user()->id, $params, $format, $rows);
        $data = ['query' => TextNormalizer::normalize((string) ($params['q'] ?? '')), 'type' => self::tabOf($params['type'] ?? null)];
        $this->logSearch($request, $data['query'], $data['type'], (string) ($params['scope'] ?? 'titles_names'), SearchFilters::fromRequest($request, $data['type']),
            (int) $request->input('total', 0), 1, kind: SearchLog::KIND_EXPORT, format: "{$format}-queued");

        return back()->with('success', __('ساخت فایل کامل آغاز شد. وقتی آماده شد، پیوند دانلودش را در اعلان‌ها و ایمیل‌تان می‌فرستیم.'));
    }

    /** A queued export's file, by its signed and expiring link */
    public function downloadExport(string $file)
    {
        abort_unless(preg_match('/^[a-f0-9]{32}\.(xlsx|csv)$/', $file, $m), 404);
        $path = Storage::disk('public')->path(SearchExport::DIRECTORY . '/' . $file);
        abort_unless(is_file($path), 404, 'این فایل دیگر نگه داشته نمی‌شود. خروجی را دوباره بگیرید.');

        return response()->download($path, 'فهارس-خروجی.' . $m[1], ['Content-Type' => SearchExport::contentType($m[1])]);
    }

    /** The rank of the result opened from a logged search; only the first one opened counts */
    public function click(Request $request)
    {
        $data = $request->validate([
            'log' => ['required', 'integer'],
            'position' => ['required', 'integer', 'min:1', 'max:10000'],
        ]);

        SearchLog::whereKey($data['log'])
            ->whereNull('clicked_position')
            ->where('created_at', '>=', now()->subHours(6))
            ->update(['clicked_position' => $data['position']]);

        return response()->noContent();
    }

    /**
     * Searching one field only, beside the three general scopes (backlog item 83, phase 5): «only the scribe»,
     * «only the incipit and explicit»… key => [label, attributes]
     * The labels are translated where shown (search.blade.php, SearchFilters)
     * @i18n
     */
    public const FIELD_SCOPES = [
        'works' => [
            'author' => ['پدیدآور', ['author_name', 'author_aliases']],
            'people' => ['مترجم، تقدیم‌شده به و…', ['related_people']],
            'texts' => ['آغاز و انجام', ['incipit_text', 'explicit_text', 'manuscript_texts']],
            'description' => ['معرفی اثر', ['description']],
        ],
        'manuscripts' => [
            'author' => ['پدیدآور', ['author_name']],
            'scribe' => ['کاتب', ['scribe_name']],
            'commissioned' => ['سفارش‌دهنده', ['commissioned_by']],
            'texts' => ['آغاز و انجام', ['incipit_text', 'explicit_text']],
            'shelfmark' => ['شمارۀ نسخه', ['shelfmark', 'shelfmark_key']],
            'place' => ['محل کتابت', ['copy_place']],
        ],
        'authors' => [],
        'scribes' => [],
        'sources' => [],
    ];

    public static function scopeAvailable(string $type, string $scope): bool
    {
        return in_array($scope, ['titles', 'titles_names', 'all'], true) || isset(self::FIELD_SCOPES[$type][$scope]);
    }

    /**
     * Attributes each search tab searches on for a scope; null means every searchable attribute ("all").
     */
    public static function scopeAttributes(string $type, string $scope): ?array
    {
        if (isset(self::FIELD_SCOPES[$type][$scope])) {
            return self::FIELD_SCOPES[$type][$scope][1];
        }

        $people = [
            'titles' => ['name'],
            'titles_names' => ['name', 'normalized_name', 'name_ar', 'transliteration'],
        ];

        return [
            'works' => [
                'titles' => ['primary_title', 'clean_title', 'alternative_titles'],
                // The titles of the work a commentary is made on too, ranked after the work's own (backlog item 95),
                // and the translators, dedicatees… last (backlog item 35)
                'titles_names' => ['titles_names', 'base_titles', 'primary_title', 'clean_title', 'alternative_titles', 'author_name', 'related_people'],
            ],
            'manuscripts' => [
                'titles' => ['work_title'],
                // The shelfmark and library too, so «مجلس ۱۱۸۹» finds the manuscript, and the library's city, so «قم»
                // narrows a work's manuscripts to Qom's (backlog item 83)
                'titles_names' => ['work_title', 'author_name', 'shelfmark', 'scribe_name', 'library', 'library_full_name', 'city'],
            ],
            'authors' => $people,
            'scribes' => $people,
            // An entry is searched in its text by default: that is what this tab is for
            'sources' => [
                'titles' => ['title'],
                'titles_names' => ['title', 'text'],
            ],
        ][$type][$scope] ?? null;
    }

    /**
     * Why a work matched when nothing in its titles, author or subject did: its own incipit/explicit,
     * its manuscripts' incipits/explicits, or its description. Null when the match needs no explaining.
     */
    protected static function workMatchReason(array $matchedFields): ?string
    {
        $fields = array_unique(array_map(fn ($f) => preg_split('/[.\[]/', $f)[0], $matchedFields));
        $textFields = ['incipit_text', 'explicit_text', 'manuscript_texts', 'description'];
        if (! $fields || array_diff($fields, $textFields)) {
            return null;
        }
        if (array_intersect($fields, ['incipit_text', 'explicit_text'])) {
            return __('یافته در آغاز یا انجام اثر');
        }
        if (in_array('manuscript_texts', $fields, true)) {
            return __('یافته در آغاز یا انجام نسخه‌ها');
        }

        return __('یافته در معرفی اثر');
    }

    /** Words that name no title: «کتاب مرجان جادو اثر شیخ بهایی», «نسخه کافی شماره ۴» (step 14.534) */
    public const FILLER_WORDS = ['کتاب', 'اثر', 'نسخه', 'نسخۀ', 'نسخ', 'خطی', 'شماره', 'شمارۀ', 'مخطوط', 'مخطوطه', 'دستنویس'];

    /**
     * The same search with fewer demands, the first that finds something (step 14.534): without the quotes of an
     * exact phrase; with «و» taken off an Arabic word it was written onto («والحصبه», which the title writes «و
     * الحصبه») and a number parted from the word it touches («حکمت239»); without the filler words; and at last with
     * only some of the words («کلیله و دمنه بایسنقری»), which partialStrategy chooses. Since step 14.714 a glued word is
     * also parted where the index holds its parts (compoundSplit), and a search that finds nothing in its tab but has
     * every word in another is sent to that tab before any of this (tabWithEveryWord). Each is counted by the
     * engine before it is chosen; null when none finds anything.
     *
     * @return array{query: string, strategy: string, kind: string}|null
     */
    protected function relaxation(string $type, string $searchQuery, ?array $searchAttrs, ?string $engineFilter): ?array
    {
        $steps = [];
        $q = $searchQuery;
        $add = function (string $next, string $strategy, string $kind) use (&$q, &$steps) {
            $next = trim(preg_replace('/\s+/u', ' ', $next));
            if ($next !== '' && ($next !== $q || $strategy !== 'all')) {
                $q = $next;
                $steps[] = ['query' => $next, 'strategy' => $strategy, 'kind' => $kind];
            }
        };
        if (str_contains($q, '"')) {
            $add(str_replace('"', ' ', $q), 'all', 'quotes');
        }
        $add(self::unglued($q), 'all', 'split');
        try {
            $add($this->compoundSplit($q, $type, $searchAttrs, $engineFilter), 'all', 'split');
        } catch (\Throwable $e) {
            Log::warning('Search compound split failed: ' . $e->getMessage());
        }
        $add(implode(' ', array_filter(explode(' ', $q), fn ($w) => ! in_array($w, self::FILLER_WORDS, true))), 'all', 'filler');
        if (count(array_filter(explode(' ', $q), fn ($w) => ! str_starts_with($w, '-'))) > 1) {
            $add($q, 'frequency', 'partial');
        }

        try {
            $index = app(MeiliClient::class)->index(self::INDEXES[$type]);
            $base = ($searchAttrs ? ['attributesToSearchOn' => $searchAttrs] : []) + ($engineFilter ? ['filter' => $engineFilter] : []);
            foreach ($steps as $step) {
                if ($step['kind'] === 'partial') {
                    return ($strategy = $this->partialStrategy($index, $step['query'], $base)) ? ['strategy' => $strategy] + $step : null;
                }
                if ($index->search($step['query'], ['matchingStrategy' => $step['strategy'], 'limit' => 0] + $base)->getEstimatedTotalHits() > 0) {
                    return $step;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Search relaxation failed: ' . $e->getMessage());
        }

        return null;
    }

    /** How much better the top match of dropping words from the end must be to be chosen over dropping the commonest */
    public const LAST_WORDS_MARGIN = 0.05;

    /**
     * Which words a search with only some of them keeps (step 14.714). The engine drops either the commonest first
     * («frequency»), which keeps the rare word that names the thing («امین الدین بلیانی» → «بلیانی», 17 people, not
     * 915 of «امین الدین»), or the last first («last»), which keeps a title typed with one word too many («کلیله و
     * دمنه بایسنقری»). The commonest go first, unless the top match of the other is clearly the better match by the
     * engine's own ranking score. Null when neither finds anything.
     */
    protected function partialStrategy(\Meilisearch\Endpoints\Indexes $index, string $q, array $base): ?string
    {
        $top = fn (string $strategy) => $index->search($q, ['matchingStrategy' => $strategy, 'limit' => 1, 'showRankingScore' => true,
            'attributesToRetrieve' => ['id']] + $base)->getHits()[0]['_rankingScore'] ?? null;
        $frequency = $top('frequency');
        $last = $top('last');
        if ($frequency === null && $last === null) {
            return null;
        }

        return $frequency === null || ($last !== null && $last > $frequency + self::LAST_WORDS_MARGIN) ? 'last' : 'frequency';
    }

    /** The longest word that is split, and the most split at once */
    private const COMPOUND_MAX_LETTERS = 24;

    private const COMPOUND_MAX_WORDS = 3;

    /**
     * Words typed without the space their title has (step 14.714): a title typed with a half-space is indexed as two
     * words, since the normalizer reads a half-space as a space, and «زادالمعاد» finds nothing where «زاد المعاد»
     * finds 23. The index is the dictionary, so no list of words is kept:
     *
     * - a word of at least five letters, each part at least three letters, or the second beginning with the article
     *   and the first of two («درالسالکین»); counts are of every field of the tab's index;
     * - a split found as an exact phrase («"بحر المغفره"») more often than the word as typed is taken, the most found
     *   first: «زاد المعاد» is far more often in the index than a note's «زادالمعاد»;
     * - else, for a word the index never holds as it is, one whose two parts are each words of the index («عطرسازی»
     *   → «عطر سازی»), the rarer part most found, which the search with some of the words then finds; a rare word
     *   held somewhere («بایسنقری») stays whole.
     *
     * Three requests to the engine at most, each a multi-search; the query unchanged when nothing splits.
     */
    protected function compoundSplit(string $q, string $type, ?array $searchAttrs, ?string $engineFilter): string
    {
        $words = explode(' ', $q);
        $candidates = array_values(array_unique(array_filter($words, fn ($w) => preg_match('/^\p{L}{5,' . self::COMPOUND_MAX_LETTERS . '}$/u', $w))));
        if (! $candidates) {
            return $q;
        }
        $index = self::INDEXES[$type];
        // every field of the tab's index: a word held anywhere in it («بایسنقری» in a note) is a word, not two
        $count = function (array $phrases) use ($index, $engineFilter): array {
            $queries = array_map(fn ($p) => self::partQueries($index, ['"' . $p . '"'], null, $engineFilter, fn ($query) => $query->setLimit(0))[0], $phrases);
            $results = app(MeiliClient::class)->multiSearch(array_values($queries))['results'] ?? [];

            return array_combine($phrases, array_map(fn ($i) => (int) ($results[$i]['estimatedTotalHits'] ?? 0), array_keys($phrases)));
        };

        // how often the index holds each word as it is: a split must be found more often than that
        $held = $count($candidates);
        $splits = [];
        foreach (array_slice($candidates, 0, self::COMPOUND_MAX_WORDS) as $word) {
            $letters = mb_str_split($word);
            for ($i = 2; $i <= count($letters) - 2; $i++) {
                $left = implode('', array_slice($letters, 0, $i));
                $right = implode('', array_slice($letters, $i));
                if ((mb_strlen($left) >= 3 && mb_strlen($right) >= 3) || (str_starts_with($right, 'ال') && mb_strlen($right) >= 4)) {
                    $splits[$word][] = [$left, $right];
                }
            }
        }
        if (! $splits) {
            return $q;
        }

        $phrases = $count(array_values(array_unique(array_merge(...array_map(fn ($pairs) => array_map(fn ($p) => "{$p[0]} {$p[1]}", $pairs), array_values($splits))))));
        $parts = null;
        $chosen = [];
        foreach ($splits as $word => $pairs) {
            $best = null;
            foreach ($pairs as [$left, $right]) {
                $n = $phrases["{$left} {$right}"];
                if ($n > $held[$word] && (! $best || $n > $best[1])) {
                    $best = ["{$left} {$right}", $n];
                }
            }
            // two words of the index, only for a word it never holds as it is
            if (! $best && $held[$word] === 0) {
                $parts ??= $count(array_values(array_unique(array_merge(...array_map(fn ($ps) => array_merge(...$ps), array_values($splits))))));
                foreach ($pairs as [$left, $right]) {
                    $n = min($parts[$left], $parts[$right]);
                    if ($n >= 2 && (! $best || $n > $best[1])) {
                        $best = ["{$left} {$right}", $n];
                    }
                }
            }
            if ($best) {
                $chosen[$word] = $best[0];
            }
        }

        return implode(' ', array_map(fn ($w) => $chosen[$w] ?? $w, $words));
    }

    /** The tabs a search that found nothing with every word is sent to, first the first that has them (step 14.714) */
    public const TAB_FALLBACK = [
        'works' => ['manuscripts', 'authors'],
        'manuscripts' => ['works'],
        'authors' => ['works', 'manuscripts', 'scribes'],
        'scribes' => ['manuscripts', 'authors', 'works'],
    ];

    /** The first other tab that has every word of the search, in the same scope; null when none */
    protected function tabWithEveryWord(string $type, string $searchQuery, string $scope): ?string
    {
        $counts = $this->tabCounts($searchQuery, $scope, $type, 0);
        foreach (self::TAB_FALLBACK[$type] ?? [] as $tab) {
            if (($counts[$tab] ?? 0) > 0) {
                return $tab;
            }
        }

        return null;
    }

    /** «والحصبه» → «الحصبه», and «حکمت239» → «حکمت 239» */
    public static function unglued(string $q): string
    {
        $q = preg_replace('/(?<![\p{L}\d])و(?=ال\p{L}{3,})/u', '', $q);

        return preg_replace('/(?<=\p{L})(?=\d)|(?<=\d)(?=\p{L})/u', ' ', $q);
    }

    /**
     * Hit counts for the other tabs, so a search on the wrong tab points to where the matches are.
     * The current tab keeps its filtered total; the others count the bare query in the same scope.
     */
    protected function tabCounts(string $searchQuery, string $scope, string $type, int $currentTotal, array $alternatives = []): array
    {
        $indexes = self::INDEXES;
        $counts = [$type => $currentTotal];
        try {
            $meili = app(MeiliClient::class);
            foreach ($indexes as $tab => $index) {
                // A field of this tab alone («only the scribe») is not searched in the others
                if ($tab === $type || ! self::scopeAvailable($tab, $scope)) {
                    continue;
                }
                $attrs = self::scopeAttributes($tab, $scope);
                // The authors and the scribes are two parts of one index
                $part = SearchFilters::tabEngine($tab);
                if ($alternatives) {
                    $counts[$tab] = (int) ($meili->multiSearch(self::partQueries($index, $alternatives, $attrs, $part), (new MultiSearchFederation)->setLimit(0))['estimatedTotalHits'] ?? 0);

                    continue;
                }
                $options = ['matchingStrategy' => 'all', 'limit' => 0] + ($part ? ['filter' => $part] : []);
                if ($attrs) {
                    $options['attributesToSearchOn'] = $attrs;
                }
                $counts[$tab] = (int) $meili->index($index)->search($searchQuery, $options)->getEstimatedTotalHits();
            }
        } catch (\Throwable $e) {
            Log::warning('Search tab counts failed: ' . $e->getMessage());

            return [];
        }

        return $counts;
    }

    /**
     * Fast JSON API for Live Instant Search Autocomplete
     */
    public function api(Request $request)
    {
        $rawQuery = trim($request->input('q', ''));
        $searchQuery = TextNormalizer::normalize($rawQuery);
        $type = $request->input('type', 'all');

        if ($searchQuery === '' || mb_strlen($searchQuery) < 2) {
            return response()->json([
                'works' => [],
                'people' => [],
                'manuscripts' => [],
            ]);
        }

        $response = [
            'works' => [],
            'people' => [],
            'manuscripts' => [],
        ];

        try {
            if ($type === 'all' || $type === 'works') {
                $response['works'] = Work::search($searchQuery)
                    ->query(fn($q) => $q->with('author')->withCount('manuscripts'))
                    ->take(5)
                    ->get()
                    ->map(fn($w) => [
                        'id' => $w->id,
                        'title' => $w->title,
                        'author' => $w->author?->tr('name') ?? __('ناشناخته'),
                        'manuscripts_count' => $w->manuscripts_count,
                        'url' => route('works.show', $w, false),
                    ]);
            }

            if ($type === 'all' || $type === 'people') {
                $response['people'] = Person::search($searchQuery)
                    ->query(fn($q) => $q->withCount('works'))
                    ->take(5)
                    ->get()
                    ->map(fn($p) => [
                        'id' => $p->id,
                        'name' => $p->tr('name'),
                        'death_hijri' => $p->life_span,
                        'works_count' => $p->works_count,
                        'url' => route('people.show', $p, false),
                    ]);
            }

            if ($type === 'all' || $type === 'manuscripts') {
                // The manuscripts a shelfmark or a catalogue page names come first (backlog item 83)
                $named = (DirectAnswer::for($rawQuery)?->manuscripts ?? collect())->take(5);
                $response['manuscripts'] = $named->concat(Manuscript::search($searchQuery)
                    ->query(fn($q) => $q->with(['work.author', 'libraryRecord']))
                    ->take(5)
                    ->get())
                    ->unique('id')
                    ->take(5)
                    ->values()
                    ->map(fn($m) => [
                        'id' => $m->id,
                        'work_title' => $m->work?->title ?? __('نسخه بدون عنوان'),
                        'author_name' => $m->work?->author?->tr('name') ?? $m->work?->author_name,
                        'library' => $m->libraryRecord?->short_name ?? \App\Support\Vocab::term($m->library) ?? __('کتابخانه نامشخص'),
                        'library_full_name' => $m->libraryRecord?->display_name,
                        'shelfmark' => \App\Support\ShownShelfmark::text($m->shelfmark, $m->library, $m->city),
                        'accession_number' => $m->shelfmark,
                        'url' => route('manuscripts.show', $m, false),
                    ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Live search API query error: ' . $e->getMessage());
        }

        return response()->json($response);
    }

    /**
     * Retrieve a spelling/fuzzy suggestion when results are 0.
     */
    protected function getDidYouMeanSuggestion(string $query, string $type): ?string
    {
        if (mb_strlen($query) < 2) {
            return null;
        }

        try {
            $meili = app(MeiliClient::class);
            $candidate = null;

            if (self::isPeople($type)) {
                $candidate = $this->findCandidateInIndex($meili, 'people_index', $query, ['name', 'normalized_name']);
                if (!$candidate) {
                    $candidate = $this->findCandidateInIndex($meili, 'works_index', $query, ['clean_title', 'primary_title']);
                }
            } else {
                $candidate = $this->findCandidateInIndex($meili, 'works_index', $query, ['clean_title', 'primary_title']);
                if (!$candidate) {
                    $candidate = $this->findCandidateInIndex($meili, 'people_index', $query, ['name', 'normalized_name']);
                }
            }

            if ($candidate && mb_strtolower($candidate) !== mb_strtolower($query)) {
                return $candidate;
            }
        } catch (\Throwable $e) {
            Log::warning('Meilisearch DidYouMean error: ' . $e->getMessage());
        }

        return $this->getDatabaseSuggestion($query, $type);
    }

    /**
     * Find candidate string in a Meilisearch index.
     */
    protected function findCandidateInIndex(MeiliClient $meili, string $indexName, string $query, array $fields): ?string
    {
        $res = $meili->index($indexName)->search($query, [
            'limit' => 5,
            'matchingStrategy' => 'last',
        ]);

        $hits = $res->getHits();
        if (empty($hits)) {
            return null;
        }

        $bestCandidate = null;
        $highestScore = 0;

        foreach ($hits as $hit) {
            foreach ($fields as $field) {
                // A title is indexed with its variant forms after it (backlog item 93): the first is as written,
                // and is what is suggested when any of them is close
                $forms = array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) ($hit[$field] ?? []))));
                foreach ($forms as $form) {
                    $percent = self::closeness($query, $form);
                    if ($percent > $highestScore && $percent >= self::SUGGESTION_CLOSENESS && TextNormalizer::normalize($forms[0]) !== TextNormalizer::normalize($query)) {
                        $highestScore = $percent;
                        $bestCandidate = $forms[0];
                    }
                }
            }
        }

        return $bestCandidate;
    }

    /**
     * How close a suggestion must be to the words, in percent: «ایها الوالد» → «ایها الولد», not «صلاه الجمعه»,
     * which the old 30 let through (step 14.534)
     */
    public const SUGGESTION_CLOSENESS = 70;

    /** The same beside results of fewer words: a near spelling only (step 14.714) */
    public const RELAXED_SUGGESTION_CLOSENESS = 90;

    /** The likeness of two texts, by letters (not bytes), normalized */
    public static function closeness(string $a, string $b): float
    {
        $letters = fn (string $t) => preg_split('//u', TextNormalizer::normalize($t), -1, PREG_SPLIT_NO_EMPTY);
        [$x, $y] = [$letters($a), $letters($b)];
        if (! $x || ! $y) {
            return 0;
        }
        // one byte per distinct letter, so similar_text counts letters
        $map = array_flip(array_values(array_unique([...$x, ...$y])));
        if (count($map) > 254) {
            return 0;
        }
        $bytes = fn (array $l) => implode('', array_map(fn ($c) => chr($map[$c] + 1), $l));
        similar_text($bytes($x), $bytes($y), $percent);

        return $percent;
    }

    /**
     * Database fallback for suggestions: a title or name that begins as the words do, if close enough.
     */
    protected function getDatabaseSuggestion(string $query, string $type): ?string
    {
        $prefix = mb_substr($query, 0, 3);
        if (mb_strlen($prefix) < 2) {
            return null;
        }

        if (self::isPeople($type)) {
            $p = Person::where('name', 'LIKE', "{$prefix}%")
                ->orderByDesc('works_count')
                ->value('name');
            if ($p && mb_strtolower($p) !== mb_strtolower($query) && self::closeness($query, $p) >= self::SUGGESTION_CLOSENESS) {
                return $p;
            }
        }

        $w = Work::where('primary_title', 'LIKE', "{$prefix}%")
            ->orderByDesc('manuscripts_count')
            ->value('primary_title');

        return ($w && mb_strtolower($w) !== mb_strtolower($query) && self::closeness($query, $w) >= self::SUGGESTION_CLOSENESS) ? $w : null;
    }
}

