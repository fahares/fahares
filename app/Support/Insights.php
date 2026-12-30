<?php

namespace App\Support;

use App\Helpers\TextNormalizer;
use App\Models\Person;
use App\Models\PersonPeriod;
use App\Models\SourceEntry;
use App\Models\Work;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The figures of the statistical insights page (/insights). They read the whole manuscripts
 * table, so they are built once a day by `insights:build` and kept in the cache; a page view
 * builds them only when the cache is empty. A page narrowed to a scope (InsightsScope, backlog
 * item 107) is built when it is first asked for and kept for a day.
 */
class Insights
{
    // v2: the timelines read the date ranges and their hedges (backlog item 104)
    // v3: places of composition, movement of copies, subjects and features per century (backlog item 107)
    // v4: scribes, libraries, sizes, languages and scripts per century, sources (backlog item 107, charts 5-9)
    // v5: the map, the scribes and the libraries read the range of the copy date (step 14.115)
    // v6: patrons and facsimile copies (step 14.117)
    // v9: copies per work, the works of each century, works with no note of a printing, bound volumes and the
    // catalogues that describe one copy (backlog item 146, step 14.228)
    // v10: copies under each dynasty, and dedications and patrons by court (backlog item 154, step 14.265)
    // v11: the cities of the map by decade, with their scribes and authors (backlog item 137, step 14.275)
    // v12: the origins, birthplaces and places of death of the map (backlog item 137, step 14.276)
    // v13: every dynasty's count, for the chart of rows (step 14.278)
    // v14: the density and the share of each dynasty (step 14.281)
    // v15: the works composed under each dynasty (step 14.288)
    // v23: the texts other works are made on (backlog item 162, step 14.350)
    // v22: what the catalogues wrote of each copy (backlog item 162, step 14.348)
    // v16: the periods of residence, and the reviewers' word on the places of a life (step 14.291)
    // v24: the cities of the periods of people's lives (backlog item 139, step 14.369)
    // v25: every scribe of a copy and every author of a work is counted, not the first one alone (backlog item 160, step 14.391)
    private const CACHE_KEY = 'insights.v27';

    // The copies of one century per work and century (build)
    private const WORK_CENTURIES = 'insights_work_centuries';

    // The century of a copy dated within one century (inOneCentury)
    private const CENTURY = 'FLOOR((manuscripts.copy_date_from - 1) / 100) + 1';

    // Map frame (degrees) and its SVG size, the same frame as resources/views/insights/map-base
    public const MAP = ['lon0' => 28.0, 'lon1' => 90.0, 'lat0' => 10.0, 'lat1' => 44.0, 'width' => 1000, 'height' => 633];

    public static function get(InsightsScope $scope = new InsightsScope): array
    {
        $key = self::cacheKey($scope);
        if (($data = Cache::get($key)) !== null) {
            return $data;
        }

        // One build at a time per scope: a second visitor waits for the first one's figures
        return Cache::lock($key . '.lock', 300)->block(120, function () use ($key, $scope) {
            if (($data = Cache::get($key)) !== null) {
                return $data;
            }
            // The largest scopes take some 20 s on the local copy of the data, near php-fpm's default limit.
            // Not in tests: the timer would run on for the rest of a ParaTest worker and stop it mid-run (step 14.603)
            if (! app()->runningUnitTests()) {
                set_time_limit(120);
            }
            $data = self::build($scope);
            $scope->isEmpty() ? Cache::forever($key, $data) : Cache::put($key, $data, (int) config('insights.scope_ttl'));

            return $data;
        });
    }

    /**
     * The figures as the page shows them in its language (backlog item 138): the names of subjects, languages, scripts
     * and libraries, and the cities of libraries, put in the page's language. The cache holds the Persian names
     * (one build for every language), so this runs after it is read; the ids and keys, which the links use, stay.
     * Cities and dynasties, which the page also uses as values of searches, are translated where they are shown
     * (the templates, InsightsNotes, InsightsTables), not here.
     */
    public static function localized(array $data): array
    {
        $locale = app()->getLocale();
        if ($locale === config('locales.default')) {
            return $data;
        }
        $name = fn (string $class, $id, ?string $raw) => Translations::of($class, $locale)[(int) $id]['name'] ?? Vocab::term($raw, $locale);
        $one = function (array $row, string $class, string $id, bool $city) use ($name, $locale) {
            if (isset($row['name'], $row[$id])) {
                $row['name'] = $name($class, $row[$id], $row['name']);
            }
            if ($city && isset($row['city'])) {
                $row['city'] = Vocab::term($row['city'], $locale);
            }

            return $row;
        };
        // a list of rows at a path of the data, when it is there
        $rows = function (string $path, string $class, string $id, bool $city = false) use (&$data, $one) {
            if (is_array($list = \Illuminate\Support\Arr::get($data, $path))) {
                \Illuminate\Support\Arr::set($data, $path, array_map(fn ($row) => is_array($row) ? $one($row, $class, $id, $city) : $row, $list));
            }
        };
        $subject = \App\Models\Subject::class;
        $library = \App\Models\Library::class;
        $language = \App\Models\Language::class;
        $script = \App\Models\Script::class;
        $rows('subjects.rows', $subject, 'key');
        $rows('language_scripts.languages.rows', $language, 'key');
        $rows('language_scripts.scripts.rows', $script, 'key');
        foreach (['libraries.largest', 'libraries.oldest', 'facsimiles.libraries', 'completeness.libraries', 'library_subjects.items'] as $path) {
            $rows($path, $library, 'id', true);
        }
        foreach (array_keys((array) ($data['library_subjects']['items'] ?? [])) as $i) {
            $rows("library_subjects.items.{$i}.subjects", $subject, 'id');
        }
        $rows('library_subjects.subjects', $subject, 'id');
        foreach (array_keys((array) ($data['library_subjects']['subjects'] ?? [])) as $i) {
            if (is_array($data['library_subjects']['subjects'][$i]['library'] ?? null)) {
                $data['library_subjects']['subjects'][$i]['library'] = $one($data['library_subjects']['subjects'][$i]['library'], $library, 'id', true);
            }
        }
        $rows('anonymous.subjects', $subject, 'id');
        $rows('formats.subjects', $subject, 'id');
        $rows('derived.languages', $language, 'id');
        $rows('scripts.items', $script, 'id');
        $rows('languages.items', $language, 'id');

        return $data;
    }

    /**
     * The same figures for the sentences and tables under the charts, which only print them: the cities and the
     * dynasties too are put in the page's language here (the charts keep the Persian values their links search by).
     */
    public static function spoken(array $data): array
    {
        $locale = app()->getLocale();
        if ($locale === config('locales.default')) {
            return $data;
        }
        $term = fn ($word) => Vocab::term($word, $locale);
        $names = fn (array $list) => array_map(fn ($r) => is_array($r) && isset($r['name']) ? ['name' => $term($r['name'])] + $r : $r, $list);
        // a row with a name, and the rows under it that have one
        $row = fn ($r) => is_array($r) ? array_replace($r, isset($r['name']) ? ['name' => $term($r['name'])] : [],
            isset($r['items']) ? ['items' => $names($r['items'])] : [], isset($r['cities']) ? ['cities' => $names($r['cities'])] : []) : $r;
        $set = function (string $path, callable $each) use (&$data) {
            if (is_array($list = \Illuminate\Support\Arr::get($data, $path))) {
                \Illuminate\Support\Arr::set($data, $path, array_map($each, $list));
            }
        };
        foreach (['places.cities', 'movement.origins', 'movement.destinations', 'dynasties.items', 'dynasties.works.items', 'life_cities.cities',
            'dedications.courts', 'patrons.courts'] as $path) {
            $set($path, $row);
        }
        $set('dynasties.centuries', fn ($c) => is_array($c) && isset($c['city']) ? ['city' => $term($c['city'])] + $c : $c);
        $set('scribes.items', fn ($r) => is_array($r) && isset($r['city']) ? ['city' => $term($r['city'])] + $r : $r);

        return $data;
    }

    /**
     * The cities of the map as its script reads them (resources/js/insights-map.js, step 14.377): for each layer the
     * whole count and the counts by decade, [[the year the decade ends in, count], …]. Sent apart from the page.
     */
    public static function mapCities(array $cities): array
    {
        $pairs = fn (array $decades) => array_map(null, array_keys($decades), array_values($decades));

        return array_map(fn ($c) => ['n' => $c['name'], 'lat' => $c['lat'], 'lon' => $c['lon'],
            't' => $c['count'], 'd' => $pairs($c['decades']), 'w' => $c['works'], 'wd' => $pairs($c['work_decades']),
            's' => $c['scribes'], 'sd' => $pairs($c['scribe_decades']), 'a' => $c['authors'], 'ad' => $pairs($c['author_decades']),
            'o' => $c['origins'], 'od' => $pairs($c['origin_decades']), 'b' => $c['births'], 'bd' => $pairs($c['birth_decades']),
            'x' => $c['deaths'], 'xd' => $pairs($c['death_decades']), 'r' => $c['residences'], 'rd' => $pairs($c['residence_decades'])], $cities);
    }

    /** The years of the map's slider: the decades by the year they end in */
    public static function mapYears(): array
    {
        return [300, config('insights.centuries')[1] * 100 - 50];
    }

    /** The decade of the slider that holds the middle of a rule: where the link of a dynasty opens the map */
    public static function mapYearOf(int $from, int $to): int
    {
        [$first, $last] = self::mapYears();

        return (int) min($last, max($first, ceil(($from + $to) / 2 / 10) * 10));
    }

    public static function isCached(InsightsScope $scope): bool
    {
        return Cache::has(self::cacheKey($scope));
    }

    private static function cacheKey(InsightsScope $scope): string
    {
        return $scope->isEmpty() ? self::CACHE_KEY : self::CACHE_KEY . '.scope.' . $scope->key();
    }

    public static function refresh(): array
    {
        CopyPlaces::variantMap(fresh: true);
        $data = self::build();
        Cache::forever(self::CACHE_KEY, $data);

        return $data;
    }

    /** Builds a scope again and keeps it until after the next nightly build (the ready-made scopes, item 155) */
    public static function refreshScope(InsightsScope $scope): array
    {
        $data = self::build($scope);
        Cache::put(self::cacheKey($scope), $data, (int) config('insights.scope_ttl') + 7200);

        return $data;
    }

    public static function build(InsightsScope $scope = new InsightsScope): array
    {
        $scope->open();
        try {
            // The copies of one century per work, read by the grids of subjects and languages
            [$first, $last] = config('insights.centuries');
            $perWork = self::inOneCentury($scope)->whereNotNull('manuscripts.work_id')
                ->whereRaw(self::CENTURY . ' BETWEEN ? AND ?', [$first, $last])
                ->selectRaw('manuscripts.work_id, ' . self::CENTURY . ' AS c, COUNT(*) AS n')
                ->groupBy('manuscripts.work_id', 'c');
            DB::statement('CREATE TEMPORARY TABLE ' . self::WORK_CENTURIES . ' (KEY (work_id)) ' . $perWork->toSql(), $perWork->getBindings());

            return self::figures($scope);
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS ' . self::WORK_CENTURIES);
            $scope->close();
        }
    }

    private static function figures(InsightsScope $scope): array
    {
        $totals = [
            'manuscripts' => $scope->manuscripts()->count(),
            'works' => $scope->works()->count(),
        ];

        $copies = self::copyDates($scope);

        return [
            'built_at' => now()->toIso8601String(),
            'totals' => $totals,
            'timeline' => self::timeline($totals['manuscripts'], $copies['ranges']),
            'authors' => self::authors($scope),
            'compositions' => self::compositions($scope, $totals['works']),
            'copy_gap' => self::copyGap($copies['gaps']),
            'places' => self::places($scope, $totals['manuscripts'], $totals['works']),
            'movement' => self::movement($scope),
            'subjects' => self::subjectCenturies($scope),
            'features' => self::featureCenturies($scope),
            'scribes' => self::scribes($scope),
            'libraries' => self::libraries($scope),
            'sizes' => self::sizes($scope),
            'language_scripts' => self::languageScriptCenturies($scope),
            'scripts' => self::scripts($scope, $totals['manuscripts']),
            'languages' => self::languages($scope, $totals['works']),
            'top_works' => self::topWorks($scope),
            'sources' => self::sources($scope, $totals['manuscripts']),
            'dedications' => self::dedications($scope, $totals['works']),
            'patrons' => self::patrons($scope, $totals['manuscripts']),
            'facsimiles' => self::facsimiles($scope, $totals['manuscripts']),
            'copies_per_work' => self::copiesPerWork($scope),
            'century_works' => self::centuryWorks(),
            'unprinted' => self::unprinted($scope, $totals['works']),
            'collections' => self::collections($scope, $totals['manuscripts']),
            'source_overlap' => self::sourceOverlap($scope, $totals['manuscripts']),
            'dynasties' => self::dynasties($scope, $totals['manuscripts'], $totals['works']),
            'top_authors' => self::topAuthors($scope),
            'life_cities' => self::lifeCities($scope),
            'formats' => self::formats($scope),
            'autographs' => self::autographs($scope),
            'anonymous' => self::anonymous($scope),
            'library_subjects' => self::librarySubjects($scope),
            'catalogers' => self::catalogers($scope, $totals['manuscripts']),
            'completeness' => self::completeness($scope),
            'derived' => self::derived($scope),
        ];
    }

    /**
     * The copy dates in one pass over the manuscripts table: the ranges ({f, t, d, n}: from, to, doubtful, count) for
     * the timeline, and the gaps to the author's death ({lo, hi, d, n}) for copyGap. A join of the manuscripts to their
     * authors in SQL reads the copies row by row through the work index and takes several times longer.
     */
    private static function copyDates(InsightsScope $scope): array
    {
        $span = (int) config('insights.exact_span');
        // A range is a known year (its middle) or the whole range: [earliest, latest]
        $ends = fn (?int $f, ?int $t) => $t - $f <= $span ? [intdiv($f + $t, 2), intdiv($f + $t, 2)] : [$f, $t];
        $deaths = $scope->works()->join('people', 'people.id', '=', 'works.author_id')
            ->whereRaw(self::DEATH_FROM . ' IS NOT NULL')->whereRaw(self::DEATH_TO . ' IS NOT NULL')
            ->select('works.id', 'people.death_certainty')->selectRaw(self::DEATH_FROM . ' AS death_from, ' . self::DEATH_TO . ' AS death_to')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->id => [...$ends((int) $r->death_from, (int) $r->death_to), $r->death_certainty !== null]])
            ->all();

        $ranges = [];
        $gaps = [];
        $rows = $scope->manuscripts()
            ->where(fn ($q) => $q->whereNotNull('copy_date_from')->orWhereNotNull('copy_date_to'))
            ->selectRaw('work_id AS w, copy_date_from AS f, copy_date_to AS t, copy_date_certainty IS NOT NULL AS d, COUNT(*) AS n')
            ->groupBy('w', 'f', 't', 'd')
            ->cursor();
        foreach ($rows as $row) {
            $n = (int) $row->n;
            $key = "{$row->f}|{$row->t}|{$row->d}";
            $ranges[$key] ??= (object) ['f' => $row->f, 't' => $row->t, 'd' => (bool) $row->d, 'n' => 0];
            $ranges[$key]->n += $n;
            if ($row->f === null || $row->t === null || ! isset($deaths[$row->w])) {
                continue;
            }
            [$c0, $c1] = $ends((int) $row->f, (int) $row->t);
            [$d0, $d1, $dd] = $deaths[$row->w];
            $d = $row->d || $dd;
            $key = ($c0 - $d1) . '|' . ($c1 - $d0) . '|' . (int) $d;
            $gaps[$key] ??= (object) ['lo' => $c0 - $d1, 'hi' => $c1 - $d0, 'd' => $d, 'n' => 0];
            $gaps[$key]->n += $n;
        }

        return ['ranges' => array_values($ranges), 'gaps' => array_values($gaps)];
    }

    /** Copies per century, from the range of the copy date (copy_date_from/to, step 13.82). */
    private static function timeline(int $total, array $rows): array
    {
        [$from, $to] = config('insights.centuries');
        $layers = self::centuryLayers($rows, $from, $to);

        return $layers + ['coverage' => self::share($layers['shown'], $total)];
    }

    /** The death range, or the century of a person known by the century of the life alone (step 14.213). */
    private const DEATH_FROM = 'COALESCE(people.death_from, people.century_hijri * 100 - 99)';

    private const DEATH_TO = 'COALESCE(people.death_to, people.century_hijri * 100)';

    /**
     * The copies of the scope with the scribes tied to them, a row for each scribe of a copy (manuscript_people; backlog
     * item 160, step 14.391): where the people of a role are counted, a copy of two scribes counts for both, and
     * `manuscripts.scribe_id`, the first of them alone, is not what is read.
     */
    private static function scribeLinks(InsightsScope $scope): \Illuminate\Database\Query\Builder
    {
        return DB::table('manuscript_people')->where('manuscript_people.role', \App\Models\ManuscriptPerson::SCRIBE)->whereNotNull('manuscript_people.person_id')
            ->join($scope->manuscriptsTable(), 'manuscripts.id', '=', 'manuscript_people.manuscript_id');
    }

    /** The works of the scope with the authors tied to them, a row for each author of a work (work_people) */
    private static function authorLinks(InsightsScope $scope): \Illuminate\Database\Query\Builder
    {
        return DB::table('work_people')->where('work_people.role', \App\Models\WorkPerson::AUTHOR)->whereNotNull('work_people.person_id')
            ->join($scope->worksTable(), 'works.id', '=', 'work_people.work_id');
    }

    /** The authors and scribes of the scope, each once: `id` */
    private static function scopePeople(InsightsScope $scope): \Illuminate\Database\Query\Builder
    {
        return self::authorLinks($scope)->select('work_people.person_id AS id')->union(self::scribeLinks($scope)->select('manuscript_people.person_id AS id'));
    }

    /** Authors (people with a work) per century of death, from the death range (death_from/to, step 13.101). */
    private static function authors(InsightsScope $scope): array
    {
        [$from, $to] = config('insights.author_centuries');
        $rows = DB::table('people')
            ->whereRaw('(' . self::DEATH_FROM . ' IS NOT NULL OR ' . self::DEATH_TO . ' IS NOT NULL)')
            ->whereIn('people.id', self::authorLinks($scope)->select('work_people.person_id'))
            ->selectRaw(self::DEATH_FROM . ' AS f, ' . self::DEATH_TO . ' AS t, death_certainty IS NOT NULL AS d, COUNT(*) AS n')
            ->groupBy('f', 't', 'd')
            ->get();
        $authors = self::authorLinks($scope)->distinct()->count('work_people.person_id');
        $layers = self::centuryLayers($rows, $from, $to);

        return $layers + ['total' => $authors, 'coverage' => self::share($layers['counted'], $authors)];
    }

    /** Works per century of composition (composition_date_from/to, step 13.91). */
    private static function compositions(InsightsScope $scope, int $totalWorks): array
    {
        [$from, $to] = config('insights.author_centuries');
        $rows = $scope->works()
            ->where(fn ($q) => $q->whereNotNull('composition_date_from')->orWhereNotNull('composition_date_to'))
            ->selectRaw('composition_date_from AS f, composition_date_to AS t, composition_date_certainty IS NOT NULL AS d, COUNT(*) AS n')
            ->groupBy('f', 't', 'd')
            ->get();
        $layers = self::centuryLayers($rows, $from, $to);

        $layers = self::withEstimates($layers, $scope);

        return $layers + ['coverage' => self::share($layers['counted'], $totalWorks),
            'with_estimates_coverage' => self::share($layers['counted'] + $layers['estimated'], $totalWorks)];
    }

    /**
     * The works of no date of composition that fahares:estimate-dates placed in time (EstimateText::placedCompositions,
     * «میان ۱۱۸۵ و ۱۲۴۰ ق» on the work's page), as a layer of their own over the dated ones (step 14.468, backlog item
     * 104): each spread over the centuries its estimate covers by their share of its years, as a range of a century is.
     */
    private static function withEstimates(array $layers, InsightsScope $scope): array
    {
        $rows = self::estimatedWorks($scope)
            ->selectRaw('date_estimates.year_from AS f, date_estimates.year_to AS t, COUNT(*) AS n')
            ->groupBy('f', 't')
            ->get();
        $cells = [];
        $works = 0;
        foreach ($rows as $row) {
            $f = max(1, (int) $row->f);
            $t = max($f, (int) $row->t);
            $works += (int) $row->n;
            for ($c = intdiv($f - 1, 100) + 1; $c <= intdiv($t - 1, 100) + 1; $c++) {
                $cells[$c] = ($cells[$c] ?? 0) + $row->n * (min($t, $c * 100) - max($f, $c * 100 - 99) + 1) / ($t - $f + 1);
            }
        }
        foreach ($layers['centuries'] as &$century) {
            $century['estimated'] = (int) round($cells[$century['century']] ?? 0);
        }
        unset($century);

        return $layers + ['estimated' => $works, 'estimated_shown' => array_sum(array_column($layers['centuries'], 'estimated'))];
    }

    /** The works of the scope with no date of composition and an estimate that places them (`date_estimates.year_from`, `year_to`) */
    private static function estimatedWorks(InsightsScope $scope): \Illuminate\Database\Query\Builder
    {
        return \App\Support\DateEstimates\EstimateText::placedCompositions(DB::query())
            ->join($scope->worksTable(), 'works.id', '=', 'date_estimates.subject_id')
            ->whereNull('works.composition_date_from')->whereNull('works.composition_date_to')
            // the scope's table has no titles; the Quran gets no estimate (EstimateText::for)
            ->whereNotIn('works.id', DB::table('works as untimed')->whereIn('untimed.primary_title', \App\Support\DateEstimates\EstimateText::UNDATED_TITLES)->select('untimed.id'));
    }

    /**
     * Ranges of Hijri years ({f, t, d, n}: from, to, doubtful, count) per century, in four layers: a known year (a
     * range of up to `exact_span` years, put at its middle, also counted per decade) or only a century or a part of
     * one, spread over the centuries it covers by their share of its years; each certain or doubtful. A range with
     * one end open («پیش از 1100») is counted apart.
     */
    private static function centuryLayers(iterable $rows, int $first, int $last): array
    {
        $span = config('insights.exact_span');
        $cells = [];
        $open = 0;
        $counted = 0;
        $doubtful = 0;
        $outside = 0.0;
        foreach ($rows as $row) {
            $n = (int) $row->n;
            if ($row->f === null || $row->t === null) {
                $open += $n;

                continue;
            }
            $f = max(1, min((int) $row->f, (int) $row->t));
            $t = max(1, (int) $row->f, (int) $row->t);
            $d = (bool) $row->d;
            $counted += $n;
            $doubtful += $d ? $n : 0;
            if ($t - $f <= $span) {
                $year = intdiv($f + $t, 2);
                $c = intdiv($year - 1, 100) + 1;
                if ($c < $first || $c > $last) {
                    $outside += $n;

                    continue;
                }
                $cells[$c][$d ? 'exact_doubtful' : 'exact'] = ($cells[$c][$d ? 'exact_doubtful' : 'exact'] ?? 0) + $n;
                $decade = intdiv(($year - 1) % 100, 10);
                $cells[$c][$d ? 'dd' : 'dc'][$decade] = ($cells[$c][$d ? 'dd' : 'dc'][$decade] ?? 0) + $n;

                continue;
            }
            for ($c = intdiv($f - 1, 100) + 1; $c <= intdiv($t - 1, 100) + 1; $c++) {
                $part = $n * (min($t, $c * 100) - max($f, $c * 100 - 99) + 1) / ($t - $f + 1);
                if ($c < $first || $c > $last) {
                    $outside += $part;
                } else {
                    $cells[$c][$d ? 'range_doubtful' : 'range'] = ($cells[$c][$d ? 'range_doubtful' : 'range'] ?? 0) + $part;
                }
            }
        }

        $centuries = [];
        for ($c = $first; $c <= $last; $c++) {
            $row = ['century' => $c];
            foreach (['exact', 'exact_doubtful', 'range', 'range_doubtful'] as $layer) {
                $row[$layer] = (int) round($cells[$c][$layer] ?? 0);
            }
            $row['count'] = $row['exact'] + $row['exact_doubtful'] + $row['range'] + $row['range_doubtful'];
            $row['decades'] = array_map(fn ($d) => (int) ($cells[$c]['dc'][$d] ?? 0), range(0, 9));
            $row['decades_doubtful'] = array_map(fn ($d) => (int) ($cells[$c]['dd'][$d] ?? 0), range(0, 9));
            $centuries[] = $row;
        }
        $sum = fn (string ...$layers) => array_sum(array_map(fn ($l) => array_sum(array_column($centuries, $l)), $layers));

        return [
            'centuries' => $centuries,
            'counted' => $counted,
            'shown' => $sum('exact', 'exact_doubtful', 'range', 'range_doubtful'),
            'exact' => $sum('exact', 'exact_doubtful'),
            'range' => $sum('range', 'range_doubtful'),
            'doubtful' => $doubtful,
            'doubtful_share' => self::share($doubtful, $counted),
            'outside' => (int) round($outside),
            'open' => $open,
        ];
    }

    /**
     * The years between a copy and its author's death (copyDates): the copy's year less the death year, each the
     * middle of its range when that is a known year (exact_span), else the whole range. A copy goes to the band of
     * `copy_gap` its possible gaps all fall in, or is counted apart when they cross a band edge.
     */
    private static function copyGap(array $rows): array
    {
        $edges = config('insights.copy_gap');

        // A gap's band: the number of edges below it, so a band runs from just above one edge up to the next
        $band = fn (int $gap) => count(array_filter($edges, fn ($e) => $gap > $e));
        $bands = array_fill(0, count($edges) + 1, ['certain' => 0, 'doubtful' => 0]);
        $paired = 0;
        $placed = 0;
        $doubtful = 0;
        foreach ($rows as $row) {
            $n = (int) $row->n;
            $paired += $n;
            $b = $band((int) $row->lo);
            if ($b !== $band((int) $row->hi)) {
                continue;
            }
            $placed += $n;
            $bands[$b][$row->d ? 'doubtful' : 'certain'] += $n;
            $doubtful += $row->d ? $n : 0;
        }
        $list = [];
        foreach ($bands as $i => $counts) {
            $list[] = ['above' => $edges[$i - 1] ?? null, 'upto' => $edges[$i] ?? null, 'count' => $counts['certain'] + $counts['doubtful']] + $counts;
        }

        return [
            'bands' => $list,
            'paired' => $paired,
            'placed' => $placed,
            'unplaced' => $paired - $placed,
            'doubtful' => $doubtful,
            'doubtful_share' => self::share($doubtful, $placed),
        ];
    }

    /**
     * The cities of copying (copy_place) and of composition (works.composition_place, backlog item 107), each with
     * its count per century: the century the whole range of the copy's date, or of the work's composition date,
     * lies in (step 14.115), as the century filter of the search takes it. A range across two centuries counts in
     * the city's total only; a copy dated by its century alone («قرن 11») counts in that century.
     */
    private static function places(InsightsScope $scope, int $total, int $totalWorks): array
    {
        [$from, $to] = config('insights.centuries');
        $span = (int) config('insights.exact_span');
        $copies = $scope->manuscripts()
            ->whereNotNull('copy_place')->where('copy_place', '!=', '')
            ->selectRaw('copy_place AS place, ' . self::oneCentury('manuscripts.copy_date_from', 'manuscripts.copy_date_to') . ' AS century, '
                . "manuscripts.copy_date_to - manuscripts.copy_date_from > {$span} AS wide, COUNT(*) AS n")
            ->groupBy('place', 'century', 'wide')
            ->get();
        $works = $scope->works()
            ->whereNotNull('composition_place')->where('composition_place', '!=', '')
            ->selectRaw('composition_place AS place, ' . self::oneCentury('works.composition_date_from', 'works.composition_date_to') . ' AS century, '
                . "works.composition_date_to - works.composition_date_from > {$span} AS wide, COUNT(*) AS n")
            ->groupBy('place', 'century', 'wide')
            ->get();

        $cities = [];
        $cityOf = [];
        $layer = function (iterable $rows, string $count, string $centuries) use (&$cities, &$cityOf, $from, $to) {
            $sums = ['with_place' => 0, 'mapped' => 0, 'by_century' => 0, 'century_only' => 0];
            foreach ($rows as $row) {
                $sums['with_place'] += $row->n;
                $city = $cityOf[$row->place] ??= (CopyPlaces::cityOf($row->place) ?? '');
                if ($city === '') {
                    continue;
                }
                $sums['mapped'] += $row->n;
                $cities[$city] ??= self::CITY;
                $cities[$city][$count] += $row->n;
                $c = (int) $row->century;
                if ($row->century !== null && $c >= $from && $c <= $to) {
                    $cities[$city][$centuries][$c] = ($cities[$city][$centuries][$c] ?? 0) + $row->n;
                    $sums['by_century'] += $row->n;
                    $sums['century_only'] += $row->wide ? $row->n : 0;
                }
            }

            return $sums;
        };
        $copySums = $layer($copies, 'count', 'centuries');
        $workSums = $layer($works, 'works', 'work_centuries');

        // For the year slider of the map (backlog item 137, step 14.275): the copies and works of each city by the
        // decade their date ends in («by this year» is true of a copy once the whole range of its date has passed),
        // and its scribes and authors, each once per city, at the earliest such decade of their copies or works there
        $upto = fn (string $column) => "IF({$column} BETWEEN 1 AND 1500, CEIL({$column} / 10) * 10, NULL)";
        $decades = function (iterable $rows, string $key) use (&$cities, &$cityOf) {
            foreach ($rows as $row) {
                $city = $cityOf[$row->place] ??= (CopyPlaces::cityOf($row->place) ?? '');
                if ($city !== '' && $row->upto !== null && isset($cities[$city])) {
                    $cities[$city][$key][(int) $row->upto] = ($cities[$city][$key][(int) $row->upto] ?? 0) + $row->n;
                }
            }
        };
        $decades($scope->manuscripts()->whereNotNull('copy_place')->where('copy_place', '!=', '')
            ->selectRaw('copy_place AS place, ' . $upto('manuscripts.copy_date_to') . ' AS upto, COUNT(*) AS n')->groupBy('place', 'upto')->get(), 'decades');
        $decades($scope->works()->whereNotNull('composition_place')->where('composition_place', '!=', '')
            ->selectRaw('composition_place AS place, ' . $upto('works.composition_date_to') . ' AS upto, COUNT(*) AS n')->groupBy('place', 'upto')->get(), 'work_decades');
        $people = function (iterable $rows, string $count, string $key) use (&$cities, &$cityOf) {
            $first = [];
            foreach ($rows as $row) {
                $city = $cityOf[$row->place] ??= (CopyPlaces::cityOf($row->place) ?? '');
                if ($city === '' || ! isset($cities[$city])) {
                    continue;
                }
                $at = $row->upto === null ? PHP_INT_MAX : (int) $row->upto;
                $first[$city][$row->person] = min($first[$city][$row->person] ?? PHP_INT_MAX, $at);
            }
            $persons = [];
            foreach ($first as $city => $list) {
                $cities[$city][$count] = count($list);
                foreach ($list as $person => $at) {
                    $persons[$person] = true;
                    if ($at !== PHP_INT_MAX) {
                        $cities[$city][$key][$at] = ($cities[$city][$key][$at] ?? 0) + 1;
                    }
                }
            }

            return count($persons);
        };
        // Every scribe of a copy and every author of a work, not the first alone (backlog item 160)
        $scribesMapped = $people(self::scribeLinks($scope)->whereNotNull('manuscripts.copy_place')->where('manuscripts.copy_place', '!=', '')
            ->selectRaw('manuscript_people.person_id AS person, manuscripts.copy_place AS place, MIN(' . $upto('manuscripts.copy_date_to') . ') AS upto')->groupBy('person', 'place')->get(), 'scribes', 'scribe_decades');
        $authorsMapped = $people(self::authorLinks($scope)->whereNotNull('works.composition_place')->where('works.composition_place', '!=', '')
            ->selectRaw('work_people.person_id AS person, works.composition_place AS place, MIN(' . $upto('works.composition_date_to') . ') AS upto')->groupBy('person', 'place')->get(), 'authors', 'author_decades');
        [$withPlace, $mapped] = [$copySums['with_place'], $copySums['mapped']];
        [$worksWithPlace, $worksMapped] = [$workSums['with_place'], $workSums['mapped']];
        $origins = self::origins($scope, $cities);

        $config = CopyPlaces::cities();
        $list = [];
        foreach ($cities as $name => $info) {
            [$x, $y] = self::project($config[$name]['lat'], $config[$name]['lon']);
            foreach (['decades', 'work_decades', 'scribe_decades', 'author_decades', 'origin_decades', 'birth_decades', 'death_decades', 'residence_decades'] as $key) {
                ksort($info[$key]);
            }
            $list[] = ['name' => $name, 'x' => $x, 'y' => $y, 'lat' => $config[$name]['lat'], 'lon' => $config[$name]['lon']] + $info;
        }
        usort($list, fn ($a, $b) => [$b['count'], $b['works']] <=> [$a['count'], $a['works']]);

        return [
            'cities' => $list,
            // The cities with a copy; the list also holds those known only from a work or from a person
            'copy_cities' => count(array_filter($list, fn ($c) => $c['count'] > 0)),
            'with_place' => $withPlace,
            'mapped' => $mapped,
            'coverage' => self::share($mapped, $total),
            'place_coverage' => self::share($withPlace, $total),
            'mapped_share' => self::share($mapped, $withPlace),
            'by_century' => $copySums['by_century'],
            'century_only' => $copySums['century_only'],
            // The persons of the map's two layers of people, each counted once however many cities they have
            'scribes_mapped' => $scribesMapped,
            'authors_mapped' => $authorsMapped,
            // The persons with a nisba of a city, and those whose lives name a city of birth or of death
            'origins_mapped' => $origins[PersonOrigins::ORIGIN],
            'births_mapped' => $origins[PersonOrigins::BIRTH],
            'deaths_mapped' => $origins[PersonOrigins::DEATH],
            'residences_mapped' => $origins['residence'],
            'lives_read' => $origins['lives'],
            'composition' => [
                'cities' => count(array_filter($list, fn ($c) => $c['works'] > 0)),
                'with_place' => $worksWithPlace,
                'mapped' => $worksMapped,
                'coverage' => self::share($worksMapped, $totalWorks),
                'place_coverage' => self::share($worksWithPlace, $totalWorks),
                'mapped_share' => self::share($worksMapped, $worksWithPlace),
                'by_century' => $workSums['by_century'],
                'century_only' => $workSums['century_only'],
            ],
        ];
    }

    /**
     * Where the copies made in a city are kept today (backlog item 107): the city of copying (copy_place) against
     * the city of the present library (manuscripts.city), both read as the cities of the map where they are one.
     */
    private static function movement(InsightsScope $scope): array
    {
        $rows = $scope->manuscripts()
            ->whereNotNull('copy_place')->where('copy_place', '!=', '')
            ->whereNotNull('city')->where('city', '!=', '')
            ->selectRaw('copy_place, city, COUNT(*) AS n')
            ->groupBy('copy_place', 'city')
            ->get();

        $flows = [];
        $cityOf = [];
        foreach ($rows as $row) {
            $from = $cityOf['p:' . $row->copy_place] ??= CopyPlaces::cityOf($row->copy_place);
            if ($from === null) {
                continue;
            }
            $to = $cityOf['c:' . $row->city] ??= (CopyPlaces::cityOf($row->city) ?? $row->city);
            $flows[$from][$to] = ($flows[$from][$to] ?? 0) + $row->n;
        }

        $shown = config('insights.movement_shown');
        $ranked = function (array $counts) use ($shown) {
            arsort($counts);

            return [
                'items' => collect(array_slice($counts, 0, $shown, true))->map(fn ($n, $name) => ['name' => (string) $name, 'count' => $n])->values()->all(),
                'other' => array_sum(array_slice($counts, $shown)),
                'other_kinds' => max(0, count($counts) - $shown),
            ];
        };
        $origins = [];
        $into = [];
        $mapped = 0;
        $stayed = 0;
        foreach ($flows as $from => $to) {
            $total = array_sum($to);
            $mapped += $total;
            $stayed += $to[$from] ?? 0;
            $origins[] = ['name' => $from, 'total' => $total, 'stayed' => $to[$from] ?? 0] + $ranked($to);
            foreach ($to as $city => $n) {
                $into[$city][$from] = $n;
            }
        }
        usort($origins, fn ($a, $b) => $b['total'] <=> $a['total']);
        $destinations = [];
        foreach ($into as $city => $from) {
            $destinations[] = ['name' => (string) $city, 'total' => array_sum($from), 'stayed' => $from[$city] ?? 0] + $ranked($from);
        }
        usort($destinations, fn ($a, $b) => $b['total'] <=> $a['total']);
        $cities = config('insights.movement_cities');

        return [
            'origins' => array_slice($origins, 0, $cities),
            'destinations' => array_slice($destinations, 0, $cities),
            'mapped' => $mapped,
            'stayed' => $stayed,
            'stayed_share' => self::share($stayed, $mapped),
        ];
    }

    /**
     * The copies of one century: those whose date falls within one century, a year or the century itself; a range
     * across two centuries («قرن 12 و 13») has no one century and is left out of the charts per century below.
     */
    /**
     * The patrons of the copies (commissioned_by, backlog item 104 and 107): the names written most, each with the
     * centuries of its copies, and the share of copies with a patron in each century. The names are not linked to
     * people, so two forms of one name count apart; «مؤلف», «خودش» or «پدرش …» name the author, the scribe or his
     * kin rather than a patron of his own and are counted apart (step 14.117).
     */
    private static function patrons(InsightsScope $scope, int $total): array
    {
        [$first, $last] = config('insights.centuries');
        $century = self::oneCentury('manuscripts.copy_date_from', 'manuscripts.copy_date_to');
        // The patron rows of the scope's copies: a linked one by its person (step 14.120), with every spelling of
        // the name, else by the name as written
        $rows = DB::table('manuscript_people as mp')->join($scope->manuscriptsTable(), 'manuscripts.id', '=', 'mp.manuscript_id')
            ->leftJoin('people', 'people.id', '=', 'mp.person_id')->where('mp.role', 'patron')
            ->selectRaw("mp.person_id AS pid, COALESCE(people.name, mp.name) AS name, COUNT(DISTINCT mp.manuscript_id) AS n, MIN({$century}) AS c0, MAX({$century}) AS c1")
            ->groupBy('pid', 'name')->get();

        $names = [];
        $forms = [];
        $courts = [];
        $kin = 0;
        foreach ($rows as $row) {
            $name = trim(TextNormalizer::normalize((string) $row->name));
            if ($name === '') {
                continue;
            }
            if (! $row->pid && self::isKin($name)) {
                $kin += $row->n;

                continue;
            }
            // Grouped by the person, or by the normalized form, shown as it is written most
            $key = $row->pid ? 'p' . $row->pid : 'n' . $name;
            if ($row->pid && ($court = Dynasties::courtOf((string) $row->name))) {
                $courts[$court]['count'] = ($courts[$court]['count'] ?? 0) + (int) $row->n;
                $courts[$court]['names'][(string) $row->name] = (int) $row->n;
            }
            $names[$key] ??= ['name' => trim((string) $row->name), 'person' => $row->pid ? (int) $row->pid : null, 'count' => 0, 'centuries' => null];
            $names[$key]['count'] += (int) $row->n;
            if (! $row->pid) {
                $forms[$key][trim((string) $row->name)] = ($forms[$key][trim((string) $row->name)] ?? 0) + (int) $row->n;
            }
            if ($row->c0 !== null) {
                $c = $names[$key]['centuries'];
                $names[$key]['centuries'] = [min($c[0] ?? PHP_INT_MAX, (int) $row->c0), max($c[1] ?? 0, (int) $row->c1)];
            }
        }
        foreach ($forms as $key => $written) {
            arsort($written);
            $names[$key]['name'] = (string) array_key_first($written);
        }
        $withPatron = $scope->manuscripts()->whereNotNull('commissioned_by')->where('commissioned_by', '!=', '')->count();
        $linked = DB::table('manuscript_people as mp')->join($scope->manuscriptsTable(), 'manuscripts.id', '=', 'mp.manuscript_id')
            ->where('mp.role', 'patron')->whereNotNull('mp.person_id')->distinct()->count('mp.manuscript_id');
        $top = collect($names)->filter(fn ($p) => $p['count'] >= 2)
            ->sortBy([['count', 'desc'], ['name', 'asc']])->take(config('insights.patrons_shown'))->values()->all();
        $top = self::routeKeys($top);

        $byCentury = self::inOneCentury($scope)->whereRaw(self::CENTURY . ' BETWEEN ? AND ?', [$first, $last])
            ->selectRaw(self::CENTURY . " AS c, COUNT(*) AS n, SUM(commissioned_by IS NOT NULL AND commissioned_by != '') AS p")
            ->groupBy('c')->get()->keyBy(fn ($r) => (int) $r->c);
        $centuries = [];
        for ($c = $first; $c <= $last; $c++) {
            $r = $byCentury[$c] ?? null;
            $centuries[] = ['century' => $c, 'copies' => (int) ($r->n ?? 0), 'count' => (int) ($r->p ?? 0), 'share' => self::share((int) ($r->p ?? 0), (int) ($r->n ?? 0))];
        }

        return [
            'items' => $top,
            'with_patron' => $withPatron,
            'coverage' => self::share($withPatron, $total),
            'linked' => $linked,
            'names' => count($names),
            'kin' => $kin,
            'centuries' => $centuries,
            'courts' => self::courts($courts),
        ];
    }

    /**
     * The people works were dedicated to or written at the request of (work_people dedicatee and commissioner, from
     * the Fankha «اهدا / به درخواست» field): grouped by their person record, or by the normalized name when the
     * name is not linked, shown as it is written most; each with its works, those written at its request among
     * them, and the centuries of their composition. And the share of works with a dedication per century (step
     * 14.119). A work is counted once per person, whether dedicated to or commissioned by them.
     */
    private static function dedications(InsightsScope $scope, int $totalWorks): array
    {
        [$first, $last] = config('insights.centuries');
        $roles = ['dedicatee', 'commissioner'];
        $century = self::oneCentury('works.composition_date_from', 'works.composition_date_to');
        $rows = DB::table('work_people as wp')->join($scope->worksTable(), 'works.id', '=', 'wp.work_id')
            ->leftJoin('people', 'people.id', '=', 'wp.person_id')
            ->whereIn('wp.role', $roles)
            ->selectRaw("wp.person_id AS pid, people.name AS pname, COALESCE(people.name, wp.name) AS name, wp.work_id AS w,
                MAX(wp.role = ?) AS asked, MAX({$century}) AS c", ['commissioner'])
            ->groupBy('wp.work_id', 'wp.person_id', 'pname', 'name')->get();

        $people = [];
        $forms = [];
        $courts = [];
        $works = [];
        $linkedWorks = [];
        foreach ($rows as $row) {
            $works[$row->w] = true;
            if ($row->pid) {
                $linkedWorks[$row->w] = true;
            }
            $key = $row->pid ? 'p' . $row->pid : 'n' . trim(TextNormalizer::normalize((string) $row->name));
            if ($key === 'n') {
                continue;
            }
            $people[$key] ??= ['name' => (string) $row->name, 'person' => $row->pid ? (int) $row->pid : null,
                'count' => 0, 'asked' => 0, 'centuries' => null, 'works' => []];
            if (isset($people[$key]['works'][$row->w])) {
                continue;
            }
            $people[$key]['works'][$row->w] = true;
            $people[$key]['count']++;
            if ($court = Dynasties::courtOf($row->pname)) {
                $courts[$court]['works'][$row->w] = true;
                $courts[$court]['names'][$row->pname] = ($courts[$court]['names'][$row->pname] ?? 0) + 1;
            }
            $people[$key]['asked'] += (int) $row->asked;
            if (! $row->pid) {
                $forms[$key][trim((string) $row->name)] = ($forms[$key][trim((string) $row->name)] ?? 0) + 1;
            }
            if ($row->c !== null) {
                $c = $people[$key]['centuries'];
                $people[$key]['centuries'] = [min($c[0] ?? PHP_INT_MAX, (int) $row->c), max($c[1] ?? 0, (int) $row->c)];
            }
        }
        foreach ($forms as $key => $written) {
            arsort($written);
            $people[$key]['name'] = (string) array_key_first($written);
        }
        $linked = count(array_filter($people, fn ($p) => $p['person'] !== null));
        $top = collect($people)->filter(fn ($p) => $p['count'] >= 2)
            ->sortBy([['count', 'desc'], ['name', 'asc']])->take(config('insights.dedications_shown'))
            ->map(fn ($p) => array_diff_key($p, ['works' => true]))->values()->all();
        $top = self::routeKeys($top);

        $withDedication = DB::table('work_people')->whereIn('role', $roles)->select('work_id');
        $byCentury = $scope->works()
            ->whereNotNull('works.composition_date_from')->whereNotNull('works.composition_date_to')
            ->whereRaw('FLOOR((works.composition_date_from - 1) / 100) = FLOOR((works.composition_date_to - 1) / 100)')
            ->whereRaw('FLOOR((works.composition_date_from - 1) / 100) + 1 BETWEEN ? AND ?', [$first, $last])
            ->selectRaw('FLOOR((works.composition_date_from - 1) / 100) + 1 AS c, COUNT(*) AS n, SUM(works.id IN (' . $withDedication->toSql() . ')) AS d', $withDedication->getBindings())
            ->groupBy('c')->get()->keyBy(fn ($r) => (int) $r->c);
        // The works of no date whose estimated composition lies within one century, counted beside the dated ones for
        // the share «with estimates» (step 14.480, backlog item 104)
        $estimated = self::estimatedWorks($scope)
            ->whereRaw('FLOOR((date_estimates.year_from - 1) / 100) = FLOOR((date_estimates.year_to - 1) / 100)')
            ->whereRaw('FLOOR((date_estimates.year_from - 1) / 100) + 1 BETWEEN ? AND ?', [$first, $last])
            ->selectRaw('FLOOR((date_estimates.year_from - 1) / 100) + 1 AS c, COUNT(*) AS n, SUM(works.id IN (' . $withDedication->toSql() . ')) AS d', $withDedication->getBindings())
            ->groupBy('c')->get()->keyBy(fn ($r) => (int) $r->c);
        $centuries = [];
        for ($c = $first; $c <= $last; $c++) {
            $r = $byCentury[$c] ?? null;
            $e = $estimated[$c] ?? null;
            [$n, $d, $en, $ed] = [(int) ($r->n ?? 0), (int) ($r->d ?? 0), (int) ($e->n ?? 0), (int) ($e->d ?? 0)];
            $centuries[] = ['century' => $c, 'works' => $n, 'count' => $d, 'share' => self::share($d, $n),
                'estimated_works' => $en, 'estimated_count' => $ed, 'with_estimates_share' => self::share($d + $ed, $n + $en)];
        }

        return [
            'items' => $top,
            'works' => count($works),
            'coverage' => self::share(count($works), $totalWorks),
            'names' => count($people),
            'linked' => $linked,
            'linked_works' => count($linkedWorks),
            'centuries' => $centuries,
            'estimated_works' => array_sum(array_column($centuries, 'estimated_works')),
            'courts' => self::courts(array_map(fn ($c) => ['count' => count($c['works']), 'names' => $c['names']], $courts)),
        ];
    }

    /**
     * Counts by court (Dynasties::courtOf) as a list, largest first: the dynasty, its count, and the name counted
     * most in it. Only the rulers, ministers and scholars of KnownRulers have a court, so this is a part of the names.
     *
     * @param  array<string, array{count: int, names: array<string, int>}>  $courts
     */
    private static function courts(array $courts): array
    {
        $list = [];
        foreach ($courts as $name => $court) {
            arsort($court['names']);
            $list[] = ['name' => $name, 'count' => $court['count'], 'people' => count($court['names']), 'first' => (string) array_key_first($court['names'])];
        }
        usort($list, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $list;
    }

    /**
     * The copies made under each dynasty (backlog item 154): a copy with a known year and a city of copying on the
     * map goes to the dynasty whose territory held that city in that decade (Dynasties). Each dynasty with its
     * copies, the years of the first and the last of them, and the cities it has most copies from; and for each
     * century the city with the most such copies and who ruled it, for the band under the decades of the timeline.
     */
    private static function dynasties(InsightsScope $scope, int $total, int $totalWorks): array
    {
        [$first, $last] = config('insights.centuries');
        $span = (int) config('insights.exact_span');
        $rows = $scope->manuscripts()
            ->whereNotNull('copy_place')->where('copy_place', '!=', '')
            ->whereNotNull('copy_date_from')->whereNotNull('copy_date_to')
            ->whereRaw('manuscripts.copy_date_to - manuscripts.copy_date_from <= ?', [$span])
            ->selectRaw('copy_place AS place, FLOOR((manuscripts.copy_date_from + manuscripts.copy_date_to) / 2) AS y, COUNT(*) AS n')
            ->groupBy('place', 'y')->get();

        [$dynasties, $counted, $ruled, $perCentury] = self::underDynasties($rows);
        // The works composed under each dynasty, by the same rule (step 14.288): few works have both a year and a city
        // of composition, so this is a small sample
        $composed = self::underDynasties($scope->works()
            ->whereNotNull('composition_place')->where('composition_place', '!=', '')
            ->whereNotNull('composition_date_from')->whereNotNull('composition_date_to')
            ->whereRaw('works.composition_date_to - works.composition_date_from <= ?', [$span])
            ->selectRaw('composition_place AS place, FLOOR((works.composition_date_from + works.composition_date_to) / 2) AS y, COUNT(*) AS n')
            ->groupBy('place', 'y')->get());

        $centuries = [];
        for ($c = $first; $c <= $last; $c++) {
            if (empty($perCentury[$c])) {
                continue;
            }
            arsort($perCentury[$c]);
            $city = (string) array_key_first($perCentury[$c]);
            $centuries[$c] = ['city' => $city, 'count' => $perCentury[$c][$city], 'runs' => Dynasties::runs($city, ($c - 1) * 100 + 1, $c * 100)];
        }

        return [
            // Every dynasty with a copy, the largest first; the page lists dynasties_shown of them in each reading
            'items' => $dynasties,
            'kinds' => count($dynasties),
            'counted' => $counted,
            'ruled' => $ruled,
            'coverage' => self::share($ruled, $total),
            'centuries' => $centuries,
            'works' => ['items' => $composed[0], 'kinds' => count($composed[0]), 'counted' => $composed[1], 'ruled' => $composed[2],
                'coverage' => self::share($composed[2], $totalWorks)],
        ];
    }

    /**
     * Rows of [place, year, n] (copies by their place and year of copying, or works by those of composition) under the
     * dynasty that held the city in that year: the dynasties with their figures, the largest first; the rows with a
     * city of the map; those of them under a dynasty; and the rows of each century by city.
     *
     * @return array{0: array<int, array>, 1: int, 2: int, 3: array<int, array<string, int>>}
     */
    private static function underDynasties(iterable $rows): array
    {
        $cityOf = [];
        $dynasties = [];
        $perCentury = [];
        $perYear = [];
        $counted = 0;
        $ruled = 0;
        foreach ($rows as $row) {
            $city = $cityOf[$row->place] ??= (CopyPlaces::cityOf($row->place) ?? '');
            if ($city === '') {
                continue;
            }
            [$year, $n] = [(int) $row->y, (int) $row->n];
            $counted += $n;
            $perYear[$year] = ($perYear[$year] ?? 0) + $n;
            $century = intdiv($year - 1, 100) + 1;
            $perCentury[$century][$city] = ($perCentury[$century][$city] ?? 0) + $n;
            if (($name = Dynasties::of($city, $year)) === null) {
                continue;
            }
            $ruled += $n;
            $dynasties[$name] ??= ['name' => $name, 'count' => 0, 'from' => $year, 'to' => $year, 'cities' => []];
            $dynasties[$name]['count'] += $n;
            $dynasties[$name]['from'] = min($dynasties[$name]['from'], $year);
            $dynasties[$name]['to'] = max($dynasties[$name]['to'], $year);
            $dynasties[$name]['cities'][$city] = ($dynasties[$name]['cities'][$city] ?? 0) + $n;
        }
        // A long rule has many copies for its length alone (step 14.281): beside the count, the copies of every ten
        // years of the rule, and the dynasty's share of all the copies with a year and a city made anywhere in its years
        $rules = [];
        foreach (Dynasties::all() as $rule) {
            $rules[$rule['name']] = [min($rules[$rule['name']][0] ?? $rule['from'], $rule['from']), max($rules[$rule['name']][1] ?? $rule['to'], $rule['to'])];
        }
        foreach ($dynasties as &$dynasty) {
            [$from, $to] = $rules[$dynasty['name']] ?? [$dynasty['from'], $dynasty['to']];
            $then = 0;
            foreach ($perYear as $year => $n) {
                $then += $year >= $from && $year <= $to ? $n : 0;
            }
            $dynasty += ['rule_from' => $from, 'rule_to' => $to, 'years' => $to - $from + 1,
                'density' => round($dynasty['count'] * 10 / max(1, $to - $from + 1), 1),
                // Its own copies are among those of its years, save a copy the decade's rule puts a few years outside them
                'share' => self::share($dynasty['count'], max($then, $dynasty['count']))];
            arsort($dynasty['cities']);
            $dynasty['city_kinds'] = count($dynasty['cities']);
            $dynasty['cities'] = collect(array_slice($dynasty['cities'], 0, 3, true))->map(fn ($n, $city) => ['name' => (string) $city, 'count' => $n])->values()->all();
        }
        unset($dynasty);
        usort($dynasties, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return [$dynasties, $counted, $ruled, $perCentury];
    }

    /** The person ids of a list's items as the address of their page, «12-نام» */
    private static function routeKeys(array $items): array
    {
        $keys = \App\Models\Person::whereIn('id', array_filter(array_column($items, 'person')))->get()->mapWithKeys(fn ($p) => [$p->id => $p->getRouteKey()]);
        foreach ($items as &$item) {
            $item['person'] = $item['person'] ? ($keys[$item['person']] ?? (string) $item['person']) : null;
        }

        return $items;
    }

    /** A patron written as the author, the scribe himself or one of his kin: «مؤلف», «خودش», «پدرش ملا محمد» */
    public static function isKin(string $name): bool
    {
        $words = preg_split('/\s+/u', $name);
        if (in_array($words[0], ['مؤلف', 'مولف', 'مصنف', 'خود', 'خودش', 'کاتب'], true)) {
            return true;
        }
        foreach (array_slice($words, 0, 2) as $word) {
            if (preg_match('/^(پدر|مادر|برادر|خواهر|فرزند|پسر|دختر|همسر|استاد|عم|عمو|عموی|دایی|والد|نواده|نوه)(ش|یش)$/u', $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The facsimile copies (is_facsimile): photographs of a copy kept elsewhere, so the charts above count that copy
     * twice, with the date and place of the original. Their share, and the libraries that hold most of them, each
     * with the share of its holdings (step 14.117).
     */
    private static function facsimiles(InsightsScope $scope, int $total): array
    {
        $rows = $scope->manuscripts()->whereNotNull('library_id')
            ->selectRaw('library_id, COUNT(*) AS n, SUM(is_facsimile) AS f')
            ->groupBy('library_id')->havingRaw('SUM(is_facsimile) > 0')
            ->orderByDesc('f')->limit(config('insights.facsimile_libraries'))->get();
        $libraries = \App\Models\Library::whereIn('id', $rows->pluck('library_id'))->get(['id', 'name', 'city', 'slug'])->keyBy('id');
        $count = $scope->manuscripts()->where('is_facsimile', true)->count();

        return [
            'count' => $count,
            'share' => self::share($count, $total),
            'libraries' => $rows->filter(fn ($r) => isset($libraries[$r->library_id]))->map(fn ($r) => [
                'id' => (int) $r->library_id, 'key' => $libraries[$r->library_id]->getRouteKey(), 'name' => $libraries[$r->library_id]->name,
                'city' => $libraries[$r->library_id]->city, 'count' => (int) $r->f, 'holdings' => (int) $r->n, 'share' => self::share((int) $r->f, (int) $r->n),
            ])->values()->all(),
        ];
    }

    /** The century a range lies in, as SQL: null when either end is open or the range crosses a century */
    private static function oneCentury(string $from, string $to): string
    {
        return "CASE WHEN {$from} >= 1 AND {$to} IS NOT NULL AND FLOOR(({$from} - 1) / 100) = FLOOR(({$to} - 1) / 100) THEN FLOOR(({$from} - 1) / 100) + 1 END";
    }

    private static function inOneCentury(InsightsScope $scope): \Illuminate\Database\Query\Builder
    {
        return $scope->manuscripts()
            ->whereNotNull('manuscripts.copy_date_from')->whereNotNull('manuscripts.copy_date_to')
            ->whereRaw('FLOOR((manuscripts.copy_date_from - 1) / 100) = FLOOR((manuscripts.copy_date_to - 1) / 100)');
    }

    /**
     * The share of each subject in the copies of each century (backlog item 107): the main subjects, or the
     * subjects under the scope's own subject. A work of two subjects counts in each.
     */
    private static function subjectCenturies(InsightsScope $scope): array
    {
        [$first, $last] = config('insights.centuries');
        $family = ($subject = $scope->records['subject'] ?? null) ? collect([$subject->id])->concat($subject->children->pluck('id')) : null;
        // The copies per work and century, then the subjects of each work, so no copy is counted twice in one subject
        $copies = fn () => DB::table(self::WORK_CENTURIES . ' as m');
        $subjects = DB::table('subject_work')->join('subjects', 'subjects.id', '=', 'subject_work.subject_id')
            ->when($family, fn ($q) => $q->whereIn('subject_work.subject_id', $family))
            ->distinct()->selectRaw('subject_work.work_id, ' . ($family ? 'subject_work.subject_id' : 'COALESCE(subjects.parent_id, subjects.id)') . ' AS s');

        $cells = $copies()->joinSub($subjects, 'r', 'r.work_id', '=', 'm.work_id')
            ->selectRaw('r.s, m.c, SUM(m.n) AS n')->groupBy('r.s', 'm.c')->get();
        $totals = $copies()
            ->whereIn('m.work_id', DB::table('subject_work')->when($family, fn ($q) => $q->whereIn('subject_id', $family))->select('work_id'))
            ->selectRaw('m.c, SUM(m.n) AS n')->groupBy('m.c')->pluck('n', 'c')->map(fn ($n) => (int) $n)->all();

        $bySubject = [];
        foreach ($cells as $cell) {
            $bySubject[$cell->s][(int) $cell->c] = (int) $cell->n;
        }
        uasort($bySubject, fn ($a, $b) => array_sum($b) <=> array_sum($a));
        $shown = array_slice($bySubject, 0, config('insights.subjects_shown'), true);
        $names = \App\Models\Subject::whereIn('id', array_keys($shown))->get(['id', 'name', 'slug'])->keyBy('id');
        $rows = [];
        foreach ($shown as $id => $counts) {
            $rows[] = ['key' => (int) $id, 'name' => $names[$id]->name ?? '', 'total' => array_sum($counts), 'cells' => $counts];
        }

        return self::centuryGrid($rows, $totals, $first, $last) + ['kinds' => count($bySubject), 'children' => (bool) $family];
    }

    /** The share of the illuminated, corrected, collated, annotated and autograph copies in each century (backlog item 107) */
    private static function featureCenturies(InsightsScope $scope): array
    {
        [$first, $last] = config('insights.centuries');
        $features = config('insights.features');
        $sums = implode(', ', array_map(fn ($f) => "SUM(manuscripts.{$f}) AS {$f}", $features));
        $byCentury = self::inOneCentury($scope)
            ->whereRaw(self::CENTURY . ' BETWEEN ? AND ?', [$first, $last])
            ->selectRaw(self::CENTURY . " AS c, COUNT(*) AS n, {$sums}")
            ->groupBy('c')
            ->get()
            ->keyBy(fn ($r) => (int) $r->c);

        $rows = [];
        foreach ($features as $feature) {
            $cells = $byCentury->map(fn ($r) => (int) $r->$feature)->filter()->all();
            $rows[] = ['key' => $feature, 'name' => SearchFilters::FLAGS[$feature], 'total' => array_sum($cells), 'cells' => $cells];
        }

        return self::centuryGrid($rows, $byCentury->map(fn ($r) => (int) $r->n)->all(), $first, $last);
    }

    /** Rows of counts per century as shares of each century's copies, for a grid of centuries */
    private static function centuryGrid(array $rows, array $totals, int $first, int $last): array
    {
        $centuries = [];
        for ($c = $first; $c <= $last; $c++) {
            $centuries[] = ['century' => $c, 'count' => $totals[$c] ?? 0];
        }
        foreach ($rows as &$row) {
            $shares = [];
            foreach ($centuries as ['century' => $c, 'count' => $n]) {
                $shares[$c] = ['count' => $row['cells'][$c] ?? 0, 'share' => self::share($row['cells'][$c] ?? 0, $n)];
            }
            $row['cells'] = $shares;
        }

        return ['rows' => $rows, 'centuries' => $centuries, 'counted' => array_sum($totals)];
    }

    /**
     * The scribes with the most copies (backlog item 107, chart 5): each with the span of the known years of his
     * copies (a date of up to `exact_span` years, at its middle), the centuries of his copies dated to one century
     * (step 14.115), and the city he copied in most.
     */
    private static function scribes(InsightsScope $scope): array
    {
        $span = (int) config('insights.exact_span');
        $year = "CASE WHEN manuscripts.copy_date_to - manuscripts.copy_date_from <= {$span} THEN FLOOR((manuscripts.copy_date_from + manuscripts.copy_date_to) / 2) END";
        $century = self::oneCentury('manuscripts.copy_date_from', 'manuscripts.copy_date_to');
        // A copy counts for each of its scribes (manuscript_people), and once in the copies that have a scribe
        $top = self::scribeLinks($scope)
            ->selectRaw("manuscript_people.person_id AS scribe_id, COUNT(DISTINCT manuscripts.id) AS n, MIN({$year}) AS y0, MAX({$year}) AS y1, MIN({$century}) AS c0, MAX({$century}) AS c1")
            ->groupBy('manuscript_people.person_id')->orderByDesc('n')->orderBy('manuscript_people.person_id')->limit(config('insights.scribes_shown'))
            ->get()->keyBy('scribe_id');
        $places = self::scribeLinks($scope)->whereIn('manuscript_people.person_id', $top->keys())
            ->whereNotNull('manuscripts.copy_place')->where('manuscripts.copy_place', '!=', '')
            ->selectRaw('manuscript_people.person_id AS scribe_id, manuscripts.copy_place, COUNT(DISTINCT manuscripts.id) AS n')->groupBy('manuscript_people.person_id', 'manuscripts.copy_place')->get();
        $cities = [];
        foreach ($places as $row) {
            if ($city = CopyPlaces::cityOf($row->copy_place)) {
                $cities[$row->scribe_id][$city] = ($cities[$row->scribe_id][$city] ?? 0) + $row->n;
            }
        }
        $people = \App\Models\Person::whereIn('id', $top->keys())->get(['id', 'name', 'slug'])->keyBy('id');

        $items = [];
        foreach ($top as $id => $row) {
            if (! isset($people[$id])) {
                continue;
            }
            $city = null;
            if (! empty($cities[$id])) {
                arsort($cities[$id]);
                $city = array_key_first($cities[$id]);
            }
            $items[] = ['id' => (int) $id, 'key' => $people[$id]->getRouteKey(), 'name' => $people[$id]->name, 'count' => (int) $row->n,
                'from' => $row->y0 === null ? null : (int) $row->y0, 'to' => $row->y1 === null ? null : (int) $row->y1,
                'centuries' => $row->c0 === null ? null : [(int) $row->c0, (int) $row->c1], 'city' => $city];
        }

        return [
            'items' => $items,
            'with_scribe' => self::scribeLinks($scope)->distinct()->count('manuscripts.id'),
            'scribes' => self::scribeLinks($scope)->distinct()->count('manuscript_people.person_id'),
        ];
    }

    /**
     * The libraries of the scope (chart 6): the largest, and the oldest by the mean year of their dated copies,
     * among those with enough dated copies for a mean to say something. A copy is dated when its date is within
     * one century at most, and counts at the middle of its range: «قرن 11» at 1050 (step 14.115).
     */
    private static function libraries(InsightsScope $scope): array
    {
        $span = (int) config('insights.exact_span');
        $dated = 'manuscripts.copy_date_to - manuscripts.copy_date_from <= 100';
        $rows = $scope->manuscripts()->whereNotNull('library_id')
            ->selectRaw("library_id, COUNT(*) AS n, SUM({$dated}) AS dated, SUM({$dated} AND manuscripts.copy_date_to - manuscripts.copy_date_from > {$span}) AS wide, "
                . "AVG(CASE WHEN {$dated} THEN (manuscripts.copy_date_from + manuscripts.copy_date_to) / 2 END) AS mean")
            ->groupBy('library_id')->get();
        $min = config('insights.oldest_min_dated');
        $largest = $rows->sortByDesc('n')->take(config('insights.libraries_shown'));
        $oldest = $rows->filter(fn ($r) => $r->dated >= $min)->sortBy('mean')->take(config('insights.libraries_shown'));
        $libraries = \App\Models\Library::whereIn('id', $largest->pluck('library_id')->concat($oldest->pluck('library_id')))
            ->get(['id', 'name', 'city', 'slug'])->keyBy('id');
        $row = fn ($r) => isset($libraries[$r->library_id]) ? [
            'id' => (int) $r->library_id, 'key' => $libraries[$r->library_id]->getRouteKey(), 'name' => $libraries[$r->library_id]->name,
            'city' => $libraries[$r->library_id]->city, 'count' => (int) $r->n, 'dated' => (int) $r->dated, 'century_only' => (int) $r->wide,
            'mean' => $r->mean === null ? null : (int) round($r->mean),
        ] : null;

        return [
            'largest' => $largest->map($row)->filter()->values()->all(),
            'oldest' => $oldest->map($row)->filter()->values()->all(),
            'count' => $rows->count(),
            'min_dated' => $min,
        ];
    }

    /**
     * The size of the copies (chart 7): how many fall in each band of folios, and the mean folios and lines of the
     * copies of each century.
     */
    private static function sizes(InsightsScope $scope): array
    {
        [$first, $last] = config('insights.centuries');
        $edges = config('insights.folio_bands');
        $band = 'CASE ' . implode(' ', array_map(fn ($e, $i) => "WHEN folios <= {$e} THEN {$i}", $edges, array_keys($edges))) . ' ELSE ' . count($edges) . ' END';
        $counts = $scope->manuscripts()->where('folios', '>', 0)
            ->selectRaw("{$band} AS b, COUNT(*) AS n")->groupBy('b')->pluck('n', 'b');
        $bands = [];
        foreach (range(0, count($edges)) as $i) {
            $bands[] = ['above' => $edges[$i - 1] ?? 0, 'upto' => $edges[$i] ?? null, 'count' => (int) ($counts[$i] ?? 0)];
        }

        $means = self::inOneCentury($scope)
            ->whereRaw(self::CENTURY . ' BETWEEN ? AND ?', [$first, $last])
            ->selectRaw(self::CENTURY . ' AS c, AVG(NULLIF(folios, 0)) AS folios, COUNT(NULLIF(folios, 0)) AS with_folios, AVG(NULLIF(`lines`, 0)) AS `lines`, COUNT(NULLIF(`lines`, 0)) AS with_lines')
            ->groupBy('c')->get()->keyBy(fn ($r) => (int) $r->c);
        $centuries = [];
        for ($c = $first; $c <= $last; $c++) {
            $r = $means[$c] ?? null;
            $centuries[] = ['century' => $c,
                'folios' => $r && $r->with_folios ? round($r->folios) : null, 'with_folios' => (int) ($r->with_folios ?? 0),
                'lines' => $r && $r->with_lines ? round($r->lines, 1) : null, 'with_lines' => (int) ($r->with_lines ?? 0)];
        }

        return [
            'bands' => $bands,
            'with_folios' => (int) $counts->sum(),
            'with_lines' => $scope->manuscripts()->where('lines', '>', 0)->count(),
            'median' => self::medianFolios($scope, (int) $counts->sum()),
            'centuries' => $centuries,
        ];
    }

    /**
     * The authors with the most works and with the most copies (backlog item 162, step 14.314). An author is a person
     * tied to a work as its author (work_people), so a work of two authors counts for each, as in the scope's own
     * filter of an author. `single` is how many authors have one work alone.
     */
    private static function topAuthors(InsightsScope $scope): array
    {
        $shown = (int) config('insights.authors_shown');
        $tied = fn () => DB::table('work_people')->where('work_people.role', \App\Models\WorkPerson::AUTHOR);
        $works = $tied()->join($scope->worksTable(), 'works.id', '=', 'work_people.work_id')
            ->selectRaw('work_people.person_id, COUNT(DISTINCT work_people.work_id) AS n')->groupBy('work_people.person_id')
            ->pluck('n', 'person_id')->map(fn ($n) => (int) $n);
        $copies = $tied()->join($scope->manuscriptsTable(), 'manuscripts.work_id', '=', 'work_people.work_id')
            ->selectRaw('work_people.person_id, COUNT(DISTINCT manuscripts.id) AS n')->groupBy('work_people.person_id')
            ->pluck('n', 'person_id')->map(fn ($n) => (int) $n);
        $byWorks = $works->sortDesc()->take($shown)->keys();
        $byCopies = $copies->sortDesc()->take($shown)->keys();
        $people = \App\Models\Person::whereIn('id', $byWorks->concat($byCopies)->unique())->get(['id', 'name', 'slug', 'death_year_hijri'])->keyBy('id');
        $row = fn ($id) => isset($people[$id]) ? ['id' => (int) $id, 'key' => $people[$id]->getRouteKey(), 'name' => $people[$id]->name,
            'death' => $people[$id]->death_year_hijri === null ? null : (int) $people[$id]->death_year_hijri,
            'works' => $works[$id] ?? 0, 'copies' => $copies[$id] ?? 0] : null;

        return [
            'by_works' => $byWorks->map($row)->filter()->values()->all(),
            'by_copies' => $byCopies->map($row)->filter()->values()->all(),
            'authors' => $works->count(),
            'single' => $works->filter(fn ($n) => $n === 1)->count(),
            'works' => (int) $works->sum(),
        ];
    }

    /**
     * The cities of the approved periods of people's lives, by the kind of the period (backlog item 139, step 14.369):
     * how many people lived, studied, taught, held an office, travelled, were born or died in each city, or were from
     * it. A person counts once for a city and a kind, however many periods say it. With no scope every person with a
     * period is counted; in a scope, its authors and scribes.
     *
     * @return array{cities: array<int, array{name: string, people: int, kinds: array<string, int>}>, kinds: array<string, int>, people: int, periods: int, all_cities: int}
     */
    private static function lifeCities(InsightsScope $scope): array
    {
        $periods = fn () => DB::table('person_periods')->where('person_periods.status', PersonPeriod::APPROVED)
            ->when(! $scope->isEmpty(), fn ($q) => $q->joinSub(self::scopePeople($scope), 'scope_people', 'scope_people.id', '=', 'person_periods.person_id'));
        $cities = [];
        foreach ($periods()->whereNotNull('person_periods.city')->selectRaw('person_periods.city, person_periods.kind, COUNT(DISTINCT person_periods.person_id) AS n')
            ->groupBy('person_periods.city', 'person_periods.kind')->get() as $row) {
            $cities[$row->city]['kinds'][$row->kind] = (int) $row->n;
        }
        foreach ($periods()->whereNotNull('person_periods.city')->selectRaw('person_periods.city, COUNT(DISTINCT person_periods.person_id) AS n')
            ->groupBy('person_periods.city')->pluck('n', 'city') as $city => $n) {
            $cities[$city] += ['name' => $city, 'people' => (int) $n];
        }
        uasort($cities, fn ($a, $b) => [$b['people'], $a['name']] <=> [$a['people'], $b['name']]);
        $kinds = $periods()->selectRaw('person_periods.kind, COUNT(DISTINCT person_periods.person_id) AS n')->groupBy('person_periods.kind')
            ->pluck('n', 'kind')->map(fn ($n) => (int) $n)->all();

        return [
            'cities' => array_map(fn ($c) => ['name' => $c['name'], 'people' => $c['people'], 'kinds' => $c['kinds']], array_slice(array_values($cities), 0, (int) config('insights.life_cities_shown'))),
            'kinds' => array_intersect_key($kinds + array_fill_keys(array_keys(PersonPeriod::KINDS), 0), PersonPeriod::KINDS),
            'people' => (int) $periods()->distinct()->count('person_periods.person_id'),
            'periods' => (int) $periods()->count(),
            'all_cities' => count($cities),
        ];
    }

    /**
     * The copies in their author's own hand, and the authors who copied the works of others (backlog item 162, step
     * 14.336). A copy is its author's when its scribe is an author of its work, or when the catalogue calls it an
     * autograph and names no scribe; the few the catalogue calls so under a scribe who is not the author are in
     * `flagged` alone. `others` are the people with works of their own who copied works that are not theirs.
     */
    private static function autographs(InsightsScope $scope): array
    {
        $shown = (int) config('insights.authors_shown');
        $author = \App\Models\WorkPerson::AUTHOR;
        $own = fn () => DB::table('work_people')->where('work_people.role', $author)
            ->join($scope->manuscriptsTable(), 'manuscripts.work_id', '=', 'work_people.work_id')
            ->whereRaw("(EXISTS (SELECT 1 FROM manuscript_people WHERE manuscript_people.manuscript_id = manuscripts.id AND manuscript_people.role = 'scribe'"
                . ' AND manuscript_people.person_id = work_people.person_id) OR (manuscripts.is_autograph = 1 AND manuscripts.scribe_id IS NULL))');
        $totals = $own()->selectRaw('COUNT(DISTINCT manuscripts.id) AS copies, COUNT(DISTINCT manuscripts.work_id) AS works, COUNT(DISTINCT work_people.person_id) AS authors')->first();
        $top = $own()->selectRaw('work_people.person_id, COUNT(DISTINCT manuscripts.id) AS copies, COUNT(DISTINCT manuscripts.work_id) AS works')
            ->groupBy('work_people.person_id')->orderByDesc('copies')->orderBy('work_people.person_id')->limit($shown)->get();
        $ofWorks = DB::table('work_people')->where('work_people.role', $author)->whereIn('work_people.person_id', $top->pluck('person_id'))
            ->join($scope->worksTable(), 'works.id', '=', 'work_people.work_id')
            ->selectRaw('work_people.person_id, COUNT(DISTINCT work_people.work_id) AS n')->groupBy('work_people.person_id')->pluck('n', 'person_id');

        // The scribes who are authors too, with the copies of their own works among those they wrote
        $isOwn = "EXISTS (SELECT 1 FROM work_people WHERE work_people.work_id = manuscripts.work_id AND work_people.person_id = manuscript_people.person_id AND work_people.role = '{$author}')";
        $scribes = self::scribeLinks($scope)
            ->whereExists(fn ($q) => $q->from('work_people')->whereColumn('work_people.person_id', 'manuscript_people.person_id')->where('work_people.role', $author))
            ->selectRaw("manuscript_people.person_id AS scribe_id, COUNT(DISTINCT manuscripts.id) AS n, COUNT(DISTINCT CASE WHEN {$isOwn} THEN manuscripts.id END) AS own")
            ->groupBy('manuscript_people.person_id')->get();
        // The list names those with several works of their own: a scribe with one work, or a record of a common name
        // («علی بن محمد») that gathers namesakes, is no scholar copying for himself
        $several = DB::table('work_people')->where('role', $author)->whereIn('person_id', $scribes->pluck('scribe_id'))
            ->groupBy('person_id')->havingRaw('COUNT(DISTINCT work_id) >= ?', [(int) config('insights.author_scribe_min_works')])->pluck('person_id')->flip();
        $others = $scribes->map(fn ($r) => ['id' => (int) $r->scribe_id, 'others' => (int) $r->n - (int) $r->own, 'own' => (int) $r->own])
            ->filter(fn ($r) => $r['others'] > 0 && isset($several[$r['id']]))->sortBy([['others', 'desc'], ['id', 'asc']])->take($shown)->values();

        $people = \App\Models\Person::whereIn('id', $top->pluck('person_id')->concat($others->pluck('id')))->get(['id', 'name', 'slug', 'death_year_hijri'])->keyBy('id');
        $person = fn ($id) => ['id' => (int) $id, 'key' => $people[$id]->getRouteKey(), 'name' => $people[$id]->name,
            'death' => $people[$id]->death_year_hijri === null ? null : (int) $people[$id]->death_year_hijri];

        return [
            'flagged' => $scope->manuscripts()->where('is_autograph', 1)->count(),
            'copies' => (int) $totals->copies,
            'works' => (int) $totals->works,
            'authors' => (int) $totals->authors,
            'items' => $top->filter(fn ($r) => isset($people[$r->person_id]))
                ->map(fn ($r) => $person($r->person_id) + ['copies' => (int) $r->copies, 'works' => (int) $r->works, 'of_works' => (int) ($ofWorks[$r->person_id] ?? $r->works)])->values()->all(),
            'author_scribes' => $scribes->count(),
            'other_scribes' => $scribes->filter(fn ($r) => $r->n > $r->own)->count(),
            'other_copies' => (int) $scribes->sum(fn ($r) => $r->n - $r->own),
            'others' => $others->filter(fn ($r) => isset($people[$r['id']]))->map(fn ($r) => $person($r['id']) + ['others' => $r['others'], 'own' => $r['own']])->values()->all(),
        ];
    }

    /**
     * The works with no author (backlog item 162, step 14.339): how many of the scope's works name no author at all,
     * how many name one who has no record of a person, and the share of the nameless among the works of each main
     * subject and among the works first copied in each century (the century of a work's oldest copy dated to one
     * century: an anonymous work has no author's death to date it by).
     */
    private static function anonymous(InsightsScope $scope): array
    {
        [$first, $last] = config('insights.centuries');
        $anon = '(works.author_id IS NULL AND works.author_named = 0)';
        $perWork = $scope->manuscripts()->whereNotNull('work_id')->selectRaw('work_id, COUNT(*) AS n')->groupBy('work_id');
        $sides = $scope->works()->leftJoinSub($perWork, 'c', 'c.work_id', '=', 'works.id')
            ->selectRaw("{$anon} AS a, COUNT(*) AS works, SUM(COALESCE(c.n, 0)) AS copies, SUM(c.n = 1) AS single, SUM(c.n IS NOT NULL) AS copied")
            ->groupBy('a')->get()->keyBy(fn ($r) => (int) $r->a);
        $side = fn (int $a) => ['works' => (int) ($sides[$a]->works ?? 0), 'copies' => (int) ($sides[$a]->copies ?? 0),
            'single' => (int) ($sides[$a]->single ?? 0), 'copied' => (int) ($sides[$a]->copied ?? 0)];

        $ofSubject = DB::table('subject_work')->join('subjects', 'subjects.id', '=', 'subject_work.subject_id')
            ->distinct()->selectRaw('subject_work.work_id, COALESCE(subjects.parent_id, subjects.id) AS s');
        $rows = $scope->works()->joinSub($ofSubject, 'r', 'r.work_id', '=', 'works.id')
            ->selectRaw("r.s, COUNT(*) AS n, SUM({$anon}) AS a")->groupBy('r.s')
            ->having('n', '>=', config('insights.anonymous_min_works'))->orderByDesc('n')->limit(config('insights.anonymous_subjects_shown'))->get();
        $names = \App\Models\Subject::whereIn('id', $rows->pluck('s'))->pluck('name', 'id');
        $subjects = $rows->filter(fn ($r) => isset($names[$r->s]))
            ->map(fn ($r) => ['id' => (int) $r->s, 'name' => $names[$r->s], 'works' => (int) $r->n, 'anonymous' => (int) $r->a, 'share' => self::share((int) $r->a, (int) $r->n)])
            ->sortBy([['share', 'desc'], ['works', 'desc']])->values()->all();

        $oldest = DB::table(self::WORK_CENTURIES)->selectRaw('work_id, MIN(c) AS c')->groupBy('work_id');
        $cells = $scope->works()->joinSub($oldest, 'f', 'f.work_id', '=', 'works.id')
            ->selectRaw("f.c, COUNT(*) AS n, SUM({$anon}) AS a")->groupBy('f.c')->get()->keyBy(fn ($r) => (int) $r->c);
        $centuries = [];
        for ($c = $first; $c <= $last; $c++) {
            $r = $cells[$c] ?? null;
            $centuries[] = ['century' => $c, 'works' => (int) ($r->n ?? 0), 'anonymous' => (int) ($r->a ?? 0), 'share' => $r ? self::share((int) $r->a, (int) $r->n) : null];
        }

        return [
            'works' => $side(0)['works'] + $side(1)['works'],
            'nameless' => $side(1),
            'authored' => $side(0),
            'unlinked' => $scope->works()->whereNull('author_id')->where('author_named', 1)->count(),
            'subjects' => $subjects,
            'centuries' => $centuries,
        ];
    }

    /**
     * The subjects each library is strong in (backlog item 162, step 14.343): a subject whose share among the copies
     * of a library is above its share among the copies of all the scope's libraries, by the ratio of the two shares.
     * Only the copies whose work has a subject count, a copy of two subjects in each; a library with fewer than
     * `specialty_min_copies` such copies, and a subject with fewer than `specialty_min_cell` copies in a library, say
     * too little and are left out. `subjects` names for each subject the library where its share is highest.
     */
    private static function librarySubjects(InsightsScope $scope): array
    {
        $minCopies = (int) config('insights.specialty_min_copies');
        $minCell = (int) config('insights.specialty_min_cell');
        $ofSubject = DB::table('subject_work')->join('subjects', 'subjects.id', '=', 'subject_work.subject_id')
            ->distinct()->selectRaw('subject_work.work_id, COALESCE(subjects.parent_id, subjects.id) AS s');
        $cells = $scope->manuscripts()->whereNotNull('library_id')->joinSub($ofSubject, 'r', 'r.work_id', '=', 'manuscripts.work_id')
            ->selectRaw('manuscripts.library_id, r.s, COUNT(*) AS n')->groupBy('manuscripts.library_id', 'r.s')->get();
        $sizes = $scope->manuscripts()->whereNotNull('library_id')->whereIn('work_id', DB::table('subject_work')->select('work_id'))
            ->selectRaw('library_id, COUNT(*) AS n')->groupBy('library_id')->pluck('n', 'library_id')->map(fn ($n) => (int) $n);
        $all = (int) $sizes->sum();
        $ofAll = [];
        foreach ($cells as $cell) {
            $ofAll[$cell->s] = ($ofAll[$cell->s] ?? 0) + (int) $cell->n;
        }
        // A catch-all subject («متفرقه», «گوناگون») is no field a library is strong in
        $names = \App\Models\Subject::whereIn('id', array_keys($ofAll))->whereNotIn('name', config('insights.specialty_skip_subjects'))->pluck('name', 'id');

        $strong = [];
        $best = [];
        foreach ($cells as $cell) {
            $size = $sizes[$cell->library_id] ?? 0;
            if ($size < $minCopies || $cell->n < $minCell || ! isset($names[$cell->s])) {
                continue;
            }
            $share = $cell->n * 100 / $size;
            $overall = $ofAll[$cell->s] * 100 / $all;
            $row = ['id' => (int) $cell->s, 'name' => $names[$cell->s], 'count' => (int) $cell->n, 'share' => round($share, 1),
                'overall' => round($overall, 1), 'ratio' => round($share / $overall, 1)];
            if ($share > $overall) {
                $strong[$cell->library_id][] = $row;
            }
            if (! isset($best[$cell->s]) || $share > $best[$cell->s]['at']) {
                $best[$cell->s] = $row + ['library' => (int) $cell->library_id, 'at' => $share];
            }
        }
        $shown = collect($strong)->keys()->sortByDesc(fn ($id) => $sizes[$id])->take(config('insights.specialty_libraries_shown'));
        uasort($best, fn ($a, $b) => $ofAll[$b['id']] <=> $ofAll[$a['id']]);
        $best = array_slice($best, 0, (int) config('insights.anonymous_subjects_shown'), true);
        $libraries = \App\Models\Library::whereIn('id', $shown->concat(array_column($best, 'library')))->get(['id', 'name', 'city', 'slug'])->keyBy('id');
        $library = fn ($id) => ['id' => (int) $id, 'key' => $libraries[$id]->getRouteKey(), 'name' => $libraries[$id]->name, 'city' => $libraries[$id]->city];

        $items = [];
        foreach ($shown as $id) {
            if (! isset($libraries[$id])) {
                continue;
            }
            usort($strong[$id], fn ($a, $b) => [$b['ratio'], $b['count']] <=> [$a['ratio'], $a['count']]);
            $items[] = $library($id) + ['copies' => $sizes[$id], 'subjects' => array_slice($strong[$id], 0, 3)];
        }
        $subjects = [];
        foreach ($best as $row) {
            if (isset($libraries[$row['library']])) {
                unset($row['at']);
                $subjects[] = ['library' => $library($row['library'])] + $row;
            }
        }

        return [
            'items' => $items,
            'subjects' => $subjects,
            'copies' => $all,
            'libraries' => $sizes->filter(fn ($n) => $n >= $minCopies)->count(),
        ];
    }

    /**
     * The cataloguers who described the most copies (backlog item 162, step 14.344): each with the copies, the
     * libraries and the volumes of catalogues those copies are in. A copy has the cataloguer of the part of the
     * volume it is described in (CatalogVolumePart), one person, so a volume of several hands counts for its first.
     */
    private static function catalogers(InsightsScope $scope, int $total): array
    {
        $rows = $scope->manuscripts()->whereNotNull('cataloger_id')
            ->selectRaw('cataloger_id, COUNT(*) AS n, COUNT(DISTINCT library_id) AS libraries, COUNT(DISTINCT catalog_volume_id) AS volumes')
            ->groupBy('cataloger_id')->orderByDesc('n')->orderBy('cataloger_id')->get();
        $shown = $rows->take(config('insights.catalogers_shown'));
        $people = \App\Models\Cataloger::whereIn('id', $shown->pluck('cataloger_id'))->get(['id', 'name', 'slug', 'death_year_solar'])->keyBy('id');
        $counted = (int) $rows->sum('n');
        $items = $shown->filter(fn ($r) => isset($people[$r->cataloger_id]))->map(fn ($r) => [
            'id' => (int) $r->cataloger_id, 'key' => $people[$r->cataloger_id]->getRouteKey(), 'name' => $people[$r->cataloger_id]->name,
            'death' => $people[$r->cataloger_id]->death_year_solar, 'count' => (int) $r->n, 'share' => self::share((int) $r->n, $counted),
            'libraries' => (int) $r->libraries, 'volumes' => (int) $r->volumes,
        ])->values()->all();

        return [
            'items' => $items,
            'catalogers' => $rows->count(),
            'counted' => $counted,
            'unknown' => $total - $counted,
            'coverage' => self::share($counted, $total),
            // How much of the copies the first five described
            'top_five' => self::share((int) $rows->take(5)->sum('n'), $counted),
        ];
    }

    /**
     * What the catalogues wrote of each copy (backlog item 162, step 14.348): the share of the copies with each
     * datum, in the whole scope, in its largest libraries and in the work of its most productive cataloguers, and in
     * every catalogue volume with enough copies (for the data table). A copy with no date or no scribe is one the
     * print calls «بی‌تا» or «بی‌کا», or one it says nothing of.
     */
    private static function completeness(InsightsScope $scope): array
    {
        $fields = self::COMPLETENESS;
        $sums = implode(', ', array_map(fn ($key) => "SUM({$fields[$key][1]}) AS `{$key}`", array_keys($fields)));
        $row = function (object $r) use ($fields) {
            $shares = [];
            foreach ($fields as $key => $_) {
                $shares[$key] = self::share((int) $r->{$key}, (int) $r->n);
            }

            return ['count' => (int) $r->n, 'shares' => $shares, 'mean' => round(array_sum($shares) / count($shares), 1)];
        };
        $all = $scope->manuscripts()->selectRaw("COUNT(*) AS n, {$sums}, "
            . 'SUM(manuscripts.copy_date_from IS NULL AND manuscripts.is_bita) AS no_date, SUM(NOT manuscripts.scribe_named AND manuscripts.is_bika) AS no_scribe')->first();
        $total = (int) $all->n;
        $min = (int) config('insights.completeness_min_copies');
        $by = fn (string $column) => $scope->manuscripts()->whereNotNull("manuscripts.{$column}")
            ->selectRaw("manuscripts.{$column} AS k, COUNT(*) AS n, {$sums}")->groupBy("manuscripts.{$column}")
            ->havingRaw('COUNT(*) >= ?', [$min])->orderByDesc('n')->orderBy('k')->get();

        $rows = $by('library_id');
        $names = \App\Models\Library::whereIn('id', $rows->pluck('k'))->get(['id', 'name', 'city', 'slug'])->keyBy('id');
        $libraries = $rows->filter(fn ($r) => isset($names[$r->k]))->map(fn ($r) => ['id' => (int) $r->k, 'key' => $names[$r->k]->getRouteKey(),
            'name' => $names[$r->k]->name, 'city' => $names[$r->k]->city] + $row($r))->values();

        $rows = $by('cataloger_id')->take(config('insights.catalogers_shown'));
        $names = \App\Models\Cataloger::whereIn('id', $rows->pluck('k'))->get(['id', 'name', 'slug'])->keyBy('id');
        $catalogers = $rows->filter(fn ($r) => isset($names[$r->k]))->map(fn ($r) => ['id' => (int) $r->k, 'key' => $names[$r->k]->getRouteKey(),
            'name' => $names[$r->k]->name] + $row($r))->values();

        $rows = $by('catalog_volume_id');
        $names = \App\Models\CatalogVolume::whereIn('id', $rows->pluck('k'))->pluck('title', 'id');
        $volumes = $rows->filter(fn ($r) => isset($names[$r->k]))->map(fn ($r) => ['id' => (int) $r->k, 'title' => $names[$r->k]] + $row($r))->values();

        $ranked = $libraries->sortBy([['mean', 'desc'], ['id', 'asc']])->values();

        return [
            'copies' => $total,
            'fields' => array_map(fn ($key) => ['key' => $key, 'name' => $fields[$key][0], 'count' => (int) $all->{$key}, 'share' => self::share((int) $all->{$key}, $total)], array_keys($fields)),
            // The two the print has a word for: said to be absent, and not spoken of
            'absent' => [
                'date' => ['stated' => (int) $all->no_date, 'silent' => $total - (int) $all->date - (int) $all->no_date],
                'scribe' => ['stated' => (int) $all->no_scribe, 'silent' => $total - (int) $all->scribe - (int) $all->no_scribe],
            ],
            'libraries' => $libraries->take(config('insights.completeness_libraries_shown'))->all(),
            'library_count' => $libraries->count(),
            'fullest' => $ranked->count() > 1 ? $ranked->first() : null,
            'barest' => $ranked->count() > 1 ? $ranked->last() : null,
            'catalogers' => $catalogers->all(),
            'volumes' => $volumes->all(),
            'min_copies' => $min,
        ];
    }

    /**
     * The texts other works are made on (backlog item 162, step 14.350): the commentaries, glosses, translations and
     * the like that work_relations links to their base text. A text counts when it is in the scope, with every work
     * made on it. The links are those the catalogue's entries gave, so a count is the least there is: a commentary
     * the catalogue did not tie to its text is not here (`titled`: the works whose title opens with «شرح», and how
     * many of them have the link; only for the whole data).
     */
    private static function derived(InsightsScope $scope): array
    {
        $types = array_keys(self::DERIVED);
        $pairs = fn () => $scope->whereWork(DB::table('work_relations')->whereIn('work_relations.type', $types), 'work_relations.related_work_id');
        $cells = $pairs()->selectRaw('work_relations.related_work_id AS text, work_relations.type, COUNT(DISTINCT work_relations.work_id) AS n')
            ->groupBy('work_relations.related_work_id', 'work_relations.type')->get();
        // The types of a text, the largest first; equal ones in the order of DERIVED
        $kinds = function ($rows) use ($types) {
            $found = $rows->pluck('n', 'type');
            $kinds = [];
            foreach ($types as $type) {
                if (isset($found[$type])) {
                    $kinds[$type] = (int) $found[$type];
                }
            }
            arsort($kinds);

            return $kinds;
        };
        $byText = $cells->groupBy('text')->map(fn ($rows, $id) => ['id' => (int) $id, 'count' => (int) $rows->sum('n'), 'types' => $kinds($rows)]);
        $rank = fn ($rows) => $rows->sortBy([['count', 'desc'], ['id', 'asc']])->values();
        $top = $rank($byText)->take(config('insights.derived_shown'));
        $lists = [];
        foreach (config('insights.derived_lists') as $type) {
            $lists[$type] = $rank($cells->where('type', $type)->map(fn ($r) => ['id' => (int) $r->text, 'count' => (int) $r->n]))->take(config('insights.derived_list_shown'));
        }
        $works = self::worksById($top->pluck('id')->concat(collect($lists)->flatMap(fn ($l) => $l->pluck('id'))));
        $row = fn (array $r) => isset($works[$r['id']]) ? self::workRow($works[$r['id']], $r['count']) + ['types' => $r['types'] ?? []] : null;

        $totals = $pairs()->selectRaw('work_relations.type, COUNT(DISTINCT work_relations.work_id) AS made, COUNT(DISTINCT work_relations.related_work_id) AS texts')
            ->groupBy('work_relations.type')->get()->keyBy('type');
        $made = (int) $pairs()->distinct()->count('work_relations.work_id');

        $languages = $pairs()->where('work_relations.type', 'translation')->join('language_work', 'language_work.work_id', '=', 'work_relations.work_id')
            ->selectRaw('language_work.language_id, COUNT(DISTINCT work_relations.work_id) AS n')->groupBy('language_work.language_id')->orderByDesc('n')->orderBy('language_work.language_id')->get();
        $names = \App\Models\Language::whereIn('id', $languages->pluck('language_id'))->pluck('name', 'id');

        $titled = null;
        if ($scope->isEmpty()) {
            $t = DB::table('works')->whereRaw("clean_title REGEXP '^شرح'")
                ->selectRaw("COUNT(*) AS n, SUM(EXISTS (SELECT 1 FROM work_relations WHERE work_relations.work_id = works.id AND work_relations.type = 'commentary')) AS linked")->first();
            $titled = ['works' => (int) $t->n, 'linked' => (int) $t->linked, 'share' => self::share((int) $t->linked, (int) $t->n)];
        }

        return [
            'types' => collect(self::DERIVED)->map(fn ($name, $type) => ['key' => $type, 'name' => $name, 'made' => (int) ($totals[$type]->made ?? 0), 'texts' => (int) ($totals[$type]->texts ?? 0)])
                ->filter(fn ($t) => $t['made'] > 0)->values()->all(),
            'items' => $top->map($row)->filter()->values()->all(),
            'lists' => array_map(fn ($l) => $l->map($row)->filter()->values()->all(), $lists),
            'texts' => $byText->count(),
            'made' => $made,
            'languages' => $languages->filter(fn ($r) => isset($names[$r->language_id]))->map(fn ($r) => ['id' => (int) $r->language_id, 'name' => $names[$r->language_id], 'count' => (int) $r->n])->values()->all(),
            'titled' => $titled,
        ];
    }

    /**
     * The page of the copies (backlog item 162, step 14.314): how many fall in each band of height, the sizes written
     * most often, the mean height and width of the copies of each century, and of the copies of each main subject.
     * The height is the longer side (InsightsScope::open); a size outside `page_cm` is a slip of the catalogue or of
     * its reading and is left out.
     */
    private static function formats(InsightsScope $scope): array
    {
        [$first, $last] = config('insights.centuries');
        [$least, $most] = config('insights.page_cm');
        $edges = config('insights.height_bands');
        $sized = fn ($query) => $query->where('manuscripts.page_width', '>=', $least)->where('manuscripts.page_height', '<=', $most);
        $band = 'CASE ' . implode(' ', array_map(fn ($e, $i) => "WHEN page_height <= {$e} THEN {$i}", $edges, array_keys($edges))) . ' ELSE ' . count($edges) . ' END';
        $counts = $sized($scope->manuscripts())->selectRaw("{$band} AS b, COUNT(*) AS n")->groupBy('b')->pluck('n', 'b');
        $n = (int) $counts->sum();
        $bands = [];
        foreach (range(0, count($edges)) as $i) {
            $bands[] = ['above' => $edges[$i - 1] ?? 0, 'upto' => $edges[$i] ?? null, 'count' => (int) ($counts[$i] ?? 0)];
        }

        $means = $sized(self::inOneCentury($scope))
            ->whereRaw(self::CENTURY . ' BETWEEN ? AND ?', [$first, $last])
            ->selectRaw(self::CENTURY . ' AS c, AVG(page_height) AS h, AVG(page_width) AS w, COUNT(*) AS n')
            ->groupBy('c')->get()->keyBy(fn ($r) => (int) $r->c);
        $centuries = [];
        for ($c = $first; $c <= $last; $c++) {
            $r = $means[$c] ?? null;
            $centuries[] = ['century' => $c, 'height' => $r ? round($r->h, 1) : null, 'width' => $r ? round($r->w, 1) : null, 'count' => (int) ($r->n ?? 0)];
        }

        $common = $sized($scope->manuscripts())->selectRaw('page_width AS w, page_height AS h, COUNT(*) AS n')
            ->groupBy('w', 'h')->orderByDesc('n')->orderBy('h')->limit(config('insights.sizes_shown'))->get()
            ->map(fn ($r) => ['width' => (float) $r->w, 'height' => (float) $r->h, 'count' => (int) $r->n])->all();

        // The copies of each main subject; a work of two subjects counts in each, and once in one
        $ofSubject = DB::table('subject_work')->join('subjects', 'subjects.id', '=', 'subject_work.subject_id')
            ->distinct()->selectRaw('subject_work.work_id, COALESCE(subjects.parent_id, subjects.id) AS s');
        $rows = $sized($scope->manuscripts())->joinSub($ofSubject, 'r', 'r.work_id', '=', 'manuscripts.work_id')
            ->selectRaw('r.s, AVG(page_height) AS h, AVG(page_width) AS w, COUNT(*) AS n')->groupBy('r.s')
            ->having('n', '>=', config('insights.min_sample'))->orderByDesc('n')->limit(config('insights.subjects_shown'))->get();
        $names = \App\Models\Subject::whereIn('id', $rows->pluck('s'))->pluck('name', 'id');
        $subjects = $rows->filter(fn ($r) => isset($names[$r->s]))
            ->map(fn ($r) => ['id' => (int) $r->s, 'name' => $names[$r->s], 'height' => round($r->h, 1), 'width' => round($r->w, 1), 'count' => (int) $r->n])
            ->sortByDesc('height')->values()->all();

        $median = $n === 0 ? null : $sized($scope->manuscripts())->orderBy('page_height')->offset(intdiv($n - 1, 2))->limit(1)->value('page_height');

        return [
            'bands' => $bands,
            'with_size' => $n,
            'left_out' => $scope->manuscripts()->whereNotNull('page_height')->count() - $n,
            'median' => $median === null ? null : (float) $median,
            'centuries' => $centuries,
            'common' => $common,
            'subjects' => $subjects,
        ];
    }

    /** The middle number of folios, read by its rank rather than by loading the folios into PHP */
    private static function medianFolios(InsightsScope $scope, int $n): ?int
    {
        if ($n === 0) {
            return null;
        }
        $folios = $scope->manuscripts()->where('folios', '>', 0)->orderBy('folios')->offset(intdiv($n - 1, 2))->limit(1)->value('folios');

        return $folios === null ? null : (int) $folios;
    }

    /**
     * The share of each language and of each main script in the copies of each century (chart 8): Persian rising,
     * nastaliq rising. A work of two languages counts in each.
     */
    private static function languageScriptCenturies(InsightsScope $scope): array
    {
        [$first, $last] = config('insights.centuries');
        $copies = fn () => self::inOneCentury($scope)->whereRaw(self::CENTURY . ' BETWEEN ? AND ?', [$first, $last]);
        $grid = function ($cells, $totals, string $model, int $shown) use ($first, $last) {
            $byKey = [];
            foreach ($cells as $cell) {
                $byKey[$cell->k][(int) $cell->c] = (int) $cell->n;
            }
            uasort($byKey, fn ($a, $b) => array_sum($b) <=> array_sum($a));
            $byKey = array_slice($byKey, 0, $shown, true);
            $names = $model::whereIn('id', array_keys($byKey))->pluck('name', 'id');
            $rows = [];
            foreach ($byKey as $id => $counts) {
                $rows[] = ['key' => (int) $id, 'name' => $names[$id] ?? '', 'total' => array_sum($counts), 'cells' => $counts];
            }

            return self::centuryGrid($rows, $totals, $first, $last);
        };

        // Languages: the copies per work and century, joined to the work's languages
        $perWork = fn () => DB::table(self::WORK_CENTURIES . ' as m');
        $languages = $perWork()->join('language_work', 'language_work.work_id', '=', 'm.work_id')
            ->selectRaw('language_work.language_id AS k, m.c, SUM(m.n) AS n')->groupBy('language_work.language_id', 'm.c')->get();
        $languageTotals = $perWork()->whereIn('m.work_id', DB::table('language_work')->select('work_id'))
            ->selectRaw('m.c, SUM(m.n) AS n')->groupBy('m.c')->pluck('n', 'c')->map(fn ($n) => (int) $n)->all();

        // Scripts: the main script of each copy
        $scripts = $copies()->join('manuscript_script', 'manuscript_script.manuscript_id', '=', 'manuscripts.id')
            ->where('manuscript_script.is_primary', true)
            ->selectRaw('manuscript_script.script_id AS k, ' . self::CENTURY . ' AS c, COUNT(*) AS n')->groupBy('manuscript_script.script_id', 'c')->get();
        $scriptTotals = [];
        foreach ($scripts as $cell) {
            $scriptTotals[(int) $cell->c] = ($scriptTotals[(int) $cell->c] ?? 0) + (int) $cell->n;
        }

        return [
            'languages' => $grid($languages, $languageTotals, \App\Models\Language::class, config('insights.languages_grid')),
            'scripts' => $grid($scripts, $scriptTotals, \App\Models\Script::class, config('insights.scripts_grid')),
        ];
    }

    /** The catalogues the figures rest on (chart 9): the copies each catalogue volume gave */
    private static function sources(InsightsScope $scope, int $total): array
    {
        $rows = $scope->manuscripts()->whereNotNull('catalog_volume_id')
            ->selectRaw('catalog_volume_id, COUNT(*) AS n')->groupBy('catalog_volume_id')->orderByDesc('n')->get();
        $shown = $rows->take(config('insights.sources_shown'));
        $volumes = \App\Models\CatalogVolume::with('library:id,name,city')->whereIn('id', $shown->pluck('catalog_volume_id'))
            ->get(['id', 'title', 'volume_number', 'library_id'])->keyBy('id');
        $items = $shown->map(fn ($r) => isset($volumes[$r->catalog_volume_id]) ? [
            'id' => (int) $r->catalog_volume_id,
            'title' => $volumes[$r->catalog_volume_id]->title,
            'volume' => $volumes[$r->catalog_volume_id]->volume_number,
            'library' => $volumes[$r->catalog_volume_id]->library?->name,
            'count' => (int) $r->n,
        ] : null)->filter()->values()->all();
        $counted = (int) $rows->sum('n');

        return [
            'items' => $items,
            'other' => $counted - array_sum(array_column($items, 'count')),
            'other_kinds' => max(0, $rows->count() - count($items)),
            'volumes' => $rows->count(),
            'counted' => $counted,
            'unknown' => $total - $counted,
            'coverage' => self::share($counted, $total),
        ];
    }

    private static function scripts(InsightsScope $scope, int $total): array
    {
        $rows = $scope->whereManuscript(DB::table('manuscript_script'), 'manuscript_script.manuscript_id')
            ->join('scripts', 'scripts.id', '=', 'manuscript_script.script_id')
            ->where('manuscript_script.is_primary', true)
            ->selectRaw('scripts.id, scripts.name, COUNT(*) AS n')
            ->groupBy('scripts.id', 'scripts.name')
            ->orderByDesc('n')
            ->get();

        $named = $rows->take(config('insights.scripts_shown'));
        $items = $named->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'count' => (int) $r->n])->values()->all();
        $counted = (int) $rows->sum('n');

        return [
            'items' => $items,
            'other' => $counted - (int) $named->sum('n'),
            'other_kinds' => $rows->count() - $named->count(),
            'counted' => $counted,
            'coverage' => self::share($counted, $total),
        ];
    }

    private static function languages(InsightsScope $scope, int $totalWorks): array
    {
        $links = fn () => $scope->whereWork(DB::table('language_work'), 'language_work.work_id');
        $rows = $links()
            ->join('languages', 'languages.id', '=', 'language_work.language_id')
            ->selectRaw('languages.id, languages.name, COUNT(*) AS works')
            ->groupBy('languages.id', 'languages.name')
            ->orderByDesc('works')
            ->get();
        // The copies of each language: of the whole data, the works' counts; of a scope, its own copies
        $copies = $scope->isEmpty()
            ? DB::table('language_work')->join('works', 'works.id', '=', 'language_work.work_id')
                ->selectRaw('language_work.language_id AS lang, SUM(works.manuscripts_count) AS n')->groupBy('language_work.language_id')->pluck('n', 'lang')
            : DB::table('language_work')->join($scope->manuscriptsTable(), 'manuscripts.work_id', '=', 'language_work.work_id')
                ->selectRaw('language_work.language_id AS lang, COUNT(*) AS n')->groupBy('language_work.language_id')->pluck('n', 'lang');
        $rows->each(fn ($r) => $r->manuscripts = (int) ($copies[$r->id] ?? 0));

        $shown = config('insights.languages_shown');
        $items = $rows->take($shown)->map(fn ($r) => [
            'id' => $r->id, 'name' => $r->name, 'works' => (int) $r->works, 'manuscripts' => $r->manuscripts,
        ])->all();
        $withLanguage = $links()->distinct()->count('work_id');

        return [
            'items' => $items,
            'other' => [
                'works' => (int) $rows->skip($shown)->sum('works'),
                'manuscripts' => (int) $rows->skip($shown)->sum('manuscripts'),
                'kinds' => max(0, $rows->count() - $shown),
            ],
            'with_language' => $withLanguage,
            'multilingual' => $links()->select('work_id')->groupBy('work_id')->havingRaw('COUNT(*) > 1')->get()->count(),
            'coverage' => self::share($withLanguage, $totalWorks),
        ];
    }

    /** The works with the most copies: of the whole data, by their count; of a scope, by their copies in it */
    private static function topWorks(InsightsScope $scope): array
    {
        $generic = collect(config('insights.generic_titles'))->map(fn ($t) => TextNormalizer::normalize($t))->all();
        $limit = config('insights.top_works');
        $columns = ['id', 'slug', 'primary_title', 'author_id', 'author_name', 'manuscripts_count', 'composition_year_hijri'];

        if ($scope->isEmpty()) {
            $candidates = Work::query()->with('author:id,name,slug')->orderByDesc('manuscripts_count')->limit($limit * 4)->get($columns);
            $count = fn (Work $work) => $work->manuscripts_count;
        } else {
            $counts = $scope->manuscripts()->whereNotNull('work_id')
                ->selectRaw('work_id, COUNT(*) AS n')->groupBy('work_id')->orderByDesc('n')->limit($limit * 4)
                ->pluck('n', 'work_id');
            $candidates = Work::query()->with('author:id,name,slug')->whereIn('id', $counts->keys())->get($columns)
                ->sortByDesc(fn (Work $work) => $counts[$work->id])->values();
            $count = fn (Work $work) => (int) $counts[$work->id];
        }

        $works = [];
        $skipped = [];
        $candidates->each(function (Work $work) use (&$works, &$skipped, $generic, $limit, $count) {
            if (count($works) >= $limit) {
                return false;
            }
            $row = [
                'key' => $work->getRouteKey(),
                'title' => $work->primary_title,
                'count' => $count($work),
            ];
            if (! $work->author_id && in_array(TextNormalizer::normalize($work->primary_title), $generic, true)) {
                $skipped[] = $row;

                return;
            }
            $works[] = $row + [
                'author' => $work->author?->name ?? $work->author_name,
                'author_key' => $work->author?->getRouteKey(),
            ];
        });

        return ['items' => $works, 'skipped' => $skipped];
    }

    /** Whether a work is an author-less record whose title names a kind of text, not one work (generic_titles) */
    private static function isGeneric(Work $work): bool
    {
        static $generic;
        $generic ??= collect(config('insights.generic_titles'))->map(fn ($t) => TextNormalizer::normalize($t))->all();

        return ! $work->author_id && in_array(TextNormalizer::normalize($work->primary_title), $generic, true);
    }

    /** A work as a row of a table: its page, title and author, with a count */
    private static function workRow(Work $work, int $count): array
    {
        return [
            'id' => $work->id, 'key' => $work->getRouteKey(), 'title' => $work->primary_title, 'count' => $count,
            'author' => $work->author?->name ?? $work->author_name, 'author_key' => $work->author?->getRouteKey(),
        ];
    }

    private static function worksById(iterable $ids): \Illuminate\Support\Collection
    {
        return Work::query()->with('author:id,name,slug')->whereIn('id', collect($ids)->unique()->values())
            ->get(['id', 'slug', 'primary_title', 'author_id', 'author_name'])->keyBy('id');
    }

    /**
     * How many copies a work has (backlog item 146): the works in each band of copies with the copies they hold, and
     * the share of all copies that the most-copied hundredth and tenth of the works hold. A work counts by its
     * copies in the scope.
     */
    private static function copiesPerWork(InsightsScope $scope): array
    {
        $counts = $scope->manuscripts()->whereNotNull('work_id')
            ->selectRaw('COUNT(*) AS n')->groupBy('work_id')->orderByDesc('n')->pluck('n')->map(fn ($n) => (int) $n)->all();
        $works = count($counts);
        $copies = array_sum($counts);

        $edges = config('insights.copy_bands');
        $bands = [];
        foreach (range(0, count($edges)) as $i) {
            $bands[] = ['above' => $edges[$i - 1] ?? 0, 'upto' => $edges[$i] ?? null, 'works' => 0, 'copies' => 0];
        }
        foreach ($counts as $n) {
            $i = 0;
            while (isset($edges[$i]) && $n > $edges[$i]) {
                $i++;
            }
            $bands[$i]['works']++;
            $bands[$i]['copies'] += $n;
        }

        $top = [];
        foreach ([1, 10] as $percent) {
            $k = (int) ceil($works * $percent / 100);
            $held = array_sum(array_slice($counts, 0, $k));
            $top[] = ['percent' => $percent, 'works' => $k, 'copies' => $held, 'share' => self::share($held, $copies)];
        }

        return ['bands' => $bands, 'works' => $works, 'copies' => $copies, 'single' => $bands[0]['works'], 'top' => $top];
    }

    /**
     * The most-copied works of each century (backlog item 146), by the copies dated within that century
     * (WORK_CENTURIES), so the table shows which texts were in demand when.
     */
    private static function centuryWorks(): array
    {
        [$first, $last] = config('insights.centuries');
        $shown = (int) config('insights.century_works');
        // Three times the rows shown, as the generic titles among them are dropped
        $ranked = DB::table(self::WORK_CENTURIES)->selectRaw('work_id, c, n, ROW_NUMBER() OVER (PARTITION BY c ORDER BY n DESC, work_id) AS r');
        $rows = DB::query()->fromSub($ranked, 'ranked')->where('r', '<=', $shown * 3)->orderBy('c')->orderBy('r')->get();
        $totals = DB::table(self::WORK_CENTURIES)->selectRaw('c, SUM(n) AS n')->groupBy('c')->pluck('n', 'c');
        $works = self::worksById($rows->pluck('work_id'));

        $centuries = [];
        for ($c = $first; $c <= $last; $c++) {
            $items = [];
            foreach ($rows->where('c', $c) as $row) {
                $work = $works[$row->work_id] ?? null;
                if ($work && ! self::isGeneric($work) && count($items) < $shown) {
                    $items[] = self::workRow($work, (int) $row->n);
                }
            }
            $centuries[] = ['century' => $c, 'count' => (int) ($totals[$c] ?? 0), 'items' => $items];
        }

        return ['centuries' => $centuries, 'counted' => (int) $totals->sum()];
    }

    /**
     * The much-copied works of a known author with no note of a printing (backlog item 146): no `print_info`, and
     * the word «چاپ» nowhere in the record's text. An empty `print_info` alone does not say a work was never
     * printed (Golestan has none), so the page calls these «بی نشانی چاپ», not unprinted.
     */
    private static function unprinted(InsightsScope $scope, int $totalWorks): array
    {
        $limit = (int) config('insights.unprinted_shown');
        $counts = $scope->manuscripts()->join($scope->worksTable(), 'works.id', '=', 'manuscripts.work_id')
            ->where('works.printed', false)->whereNotNull('works.author_id')
            ->selectRaw('manuscripts.work_id, COUNT(*) AS n')->groupBy('manuscripts.work_id')->orderByDesc('n')->orderBy('manuscripts.work_id')
            ->limit($limit * 4)->pluck('n', 'work_id');
        $mentioned = DB::table('works')->whereIn('id', $counts->keys())
            // the entry's text and the bibliography's entries (step 14.399, backlog item 170)
            ->where(fn ($q) => $q->whereExists(fn ($e) => $e->from('source_entries as fe')->whereColumn('fe.legacy_id', 'works.id')->where('fe.legacy_type', 'work')->where('fe.entry_text', 'like', '%چاپ%'))
                ->orWhere('description', 'like', '%چاپ%')
                ->orWhereExists(fn ($e) => $e->from('source_entries as be')->whereColumn('be.legacy_id', 'works.id')->where('be.legacy_type', 'work_bibliography')->where('be.citation_text', 'like', '%چاپ%')))
            ->pluck('id')->flip();
        $works = self::worksById($counts->keys());

        $items = [];
        foreach ($counts as $id => $n) {
            // A work of one copy is not a much-copied one, in however small a scope
            if (count($items) < $limit && $n > 1 && isset($works[$id]) && ! isset($mentioned[$id])) {
                $items[] = self::workRow($works[$id], (int) $n);
            }
        }
        $printed = $scope->works()->where('printed', true)->count();

        return ['items' => $items, 'printed' => $printed, 'coverage' => self::share($printed, $totalWorks)];
    }

    /**
     * The bound volumes (backlog item 146): copies of one library with one `collection_key` are treatises of one
     * volume. How many treatises the volumes hold, and the pairs of works most often bound together. A volume
     * counts by its treatises in the scope; a key with one treatise there is counted apart.
     */
    private static function collections(InsightsScope $scope, int $total): array
    {
        $keyed = fn () => $scope->manuscripts()->whereNotNull('library_id')->whereNotNull('collection_key')->where('collection_key', '<>', '');
        $sizes = $keyed()->selectRaw('COUNT(*) AS n')->groupBy('library_id', 'collection_key')->pluck('n')->map(fn ($n) => (int) $n)->all();

        $edges = config('insights.collection_bands');
        $bands = [];
        foreach (range(0, count($edges)) as $i) {
            $bands[] = ['above' => $edges[$i - 1] ?? 0, 'upto' => $edges[$i] ?? null, 'volumes' => 0, 'copies' => 0];
        }
        foreach ($sizes as $n) {
            $i = 0;
            while (isset($edges[$i]) && $n > $edges[$i]) {
                $i++;
            }
            $bands[$i]['volumes']++;
            $bands[$i]['copies'] += $n;
        }
        $lone = array_shift($bands);
        $volumes = count($sizes) - $lone['volumes'];
        $copies = array_sum($sizes) - $lone['copies'];

        return [
            'bands' => $bands,
            'volumes' => $volumes,
            'copies' => $copies,
            'lone' => $lone['volumes'],
            'largest' => $sizes ? max($sizes) : 0,
            'mean' => $volumes ? round($copies / $volumes, 1) : null,
            'coverage' => self::share($copies, $total),
            'pairs' => $volumes ? self::boundPairs($keyed()) : [],
        ];
    }

    /**
     * The pairs of works found together in the most volumes. The works of each volume go into a temporary table
     * and its copy, as a temporary table cannot be joined to itself.
     */
    private static function boundPairs(\Illuminate\Database\Query\Builder $keyed): array
    {
        $limit = (int) config('insights.collection_pairs');
        $volumeWorks = $keyed->whereNotNull('work_id')->distinct()->select('library_id', 'collection_key', 'work_id');
        try {
            // Only a work of two volumes or more can be in a pair counted twice, which leaves a quarter of the rows out
            DB::statement('CREATE TEMPORARY TABLE insights_volume_works_all (KEY (work_id)) ' . $volumeWorks->toSql(), $volumeWorks->getBindings());
            DB::statement('CREATE TEMPORARY TABLE insights_volume_works_twice (PRIMARY KEY (work_id)) SELECT work_id FROM insights_volume_works_all GROUP BY work_id HAVING COUNT(*) > 1');
            DB::statement('CREATE TEMPORARY TABLE insights_volume_works (KEY (library_id, collection_key)) SELECT v.* FROM insights_volume_works_all v JOIN insights_volume_works_twice USING (work_id)');
            DB::statement('CREATE TEMPORARY TABLE insights_volume_works_b (KEY (library_id, collection_key)) SELECT * FROM insights_volume_works');
            $rows = DB::table('insights_volume_works as a')
                ->join('insights_volume_works_b as b', fn ($j) => $j->on('b.library_id', '=', 'a.library_id')
                    ->on('b.collection_key', '=', 'a.collection_key')->on('b.work_id', '>', 'a.work_id'))
                ->selectRaw('a.work_id AS w1, b.work_id AS w2, COUNT(*) AS n')->groupBy('a.work_id', 'b.work_id')
                ->havingRaw('COUNT(*) > 1')->orderByDesc('n')->orderBy('w1')->orderBy('w2')->limit($limit * 3)->get();
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS insights_volume_works_all, insights_volume_works_twice, insights_volume_works, insights_volume_works_b');
        }
        $works = self::worksById($rows->pluck('w1')->concat($rows->pluck('w2')));

        $pairs = [];
        foreach ($rows as $row) {
            [$a, $b] = [$works[$row->w1] ?? null, $works[$row->w2] ?? null];
            if (count($pairs) < $limit && $a && $b && ! self::isGeneric($a) && ! self::isGeneric($b)) {
                $pairs[] = ['count' => (int) $row->n, 'works' => [self::workRow($a, (int) $row->n), self::workRow($b, (int) $row->n)]];
            }
        }

        return $pairs;
    }

    /**
     * The library catalogues that describe one copy (backlog item 146): how many copies are described in none, one,
     * two or more of them, and the pairs of catalogues with the most copies in common. The union catalogue (Fankha)
     * describes every copy, so it is left out.
     */
    private static function sourceOverlap(InsightsScope $scope, int $total): array
    {
        // The catalogues by their ids: a join to the sources table takes four times as long. A scope's copies are read
        // first, each with its own entries; left to itself the database reads all the entries of the catalogues.
        $entries = $scope->isEmpty() ? DB::table('source_entries')
            : $scope->manuscripts()->straightJoin('source_entries', 'source_entries.citable_id', '=', 'manuscripts.id');
        $perCopy = $entries
            ->whereIn('source_entries.source_id', \App\Models\Source::where('kind', \App\Models\Source::KIND_LIBRARY_CATALOGUE)->pluck('id'))
            ->where('source_entries.citable_type', \App\Models\Manuscript::class)
            ->where('source_entries.status', '!=', \App\Models\SourceEntry::STATUS_REJECTED)
            ->selectRaw('COUNT(DISTINCT source_entries.source_id) AS k, GROUP_CONCAT(DISTINCT source_entries.source_id ORDER BY source_entries.source_id) AS s')
            ->groupBy('source_entries.citable_id');
        $sets = DB::query()->fromSub($perCopy, 'per_copy')->selectRaw('k, s, COUNT(*) AS n')->groupBy('k', 's')->get();

        $counts = [1 => 0, 2 => 0, 3 => 0];
        $shared = [];
        foreach ($sets as $set) {
            $counts[min(3, (int) $set->k)] += (int) $set->n;
            $ids = array_map('intval', explode(',', $set->s));
            foreach ($ids as $i => $a) {
                foreach (array_slice($ids, $i + 1) as $b) {
                    $shared["{$a}|{$b}"] = ($shared["{$a}|{$b}"] ?? 0) + (int) $set->n;
                }
            }
        }
        arsort($shared);
        $shown = array_slice($shared, 0, (int) config('insights.source_pairs'), true);
        $ids = collect(array_keys($shown))->flatMap(fn ($key) => explode('|', $key))->unique();
        $sources = \App\Models\Source::whereIn('id', $ids)->get()->keyBy('id');
        $pairs = [];
        foreach ($shown as $key => $n) {
            [$a, $b] = array_map('intval', explode('|', $key));
            if (isset($sources[$a], $sources[$b])) {
                $pairs[] = ['count' => $n, 'sources' => array_map(fn ($s) => ['id' => $s->id, 'key' => $s->code, 'title' => $s->title], [$sources[$a], $sources[$b]])];
            }
        }
        $described = array_sum($counts);

        return [
            'counts' => [0 => max(0, $total - $described)] + $counts,
            'described' => $described,
            'several' => $counts[2] + $counts[3],
            'coverage' => self::share($described, $total),
            'pairs' => $pairs,
            'pair_kinds' => count($shared),
        ];
    }

    /** @return array{0: float, 1: float} SVG coordinates on the map frame */
    // A city of the map with nothing counted in it yet
    private const CITY = ['count' => 0, 'centuries' => [], 'works' => 0, 'work_centuries' => [], 'decades' => [], 'work_decades' => [],
        'scribes' => 0, 'scribe_decades' => [], 'authors' => 0, 'author_decades' => [],
        'origins' => 0, 'origin_decades' => [], 'births' => 0, 'birth_decades' => [], 'deaths' => 0, 'death_decades' => [],
        'residences' => 0, 'residence_decades' => []];

    /**
     * Where the authors and scribes of the scope were from, were born and died (PersonOrigins, backlog item 137, step
     * 14.276): from the nisbas of their names and from their entries in the biographical dictionaries. Each person
     * once per city and kind, in the decade of the death (or of the last copy written): «by a year» they have lived.
     *
     * @return array{origin: int, birth: int, death: int, residence: int, lives: int} the persons of each kind, and those with a life read
     */
    private static function origins(InsightsScope $scope, array &$cities): array
    {
        $ids = fn () => self::scopePeople($scope);
        $at = [];
        $found = [];
        $people = DB::table('people')->joinSub($ids(), 'scope_people', 'scope_people.id', '=', 'people.id')
            ->selectRaw('people.id, people.name, COALESCE(people.death_to, people.death_year_hijri, people.scribed_to) AS year')->get();
        foreach ($people as $person) {
            $at[$person->id] = $person->year >= 1 && $person->year <= 1500 ? (int) (ceil($person->year / 10) * 10) : null;
            foreach (PersonOrigins::fromName($person->name) as $city) {
                $found[PersonOrigins::ORIGIN][$city][$person->id] = true;
            }
        }
        $lives = [];
        $entries = DB::table('source_entries')->join('source_items', 'source_items.id', '=', 'source_entries.source_item_id')
            ->joinSub($ids(), 'scope_people', 'scope_people.id', '=', 'source_entries.citable_id')
            ->where('source_entries.citable_type', Person::class)->where('source_entries.status', '!=', SourceEntry::STATUS_REJECTED)
            ->select(['source_entries.citable_id AS person', 'source_items.text'])->cursor();
        foreach ($entries as $entry) {
            $lives[$entry->person] = true;
            foreach (PersonOrigins::fromBiography($entry->text) as $hit) {
                $found[$hit['kind']][$hit['city']][$entry->person] = true;
            }
        }

        // The reviewers' word comes first (person_periods, step 14.291): a reading they rejected is dropped, and a
        // place they approved or the machine proposed is counted; the periods of residence are a layer of their own
        $periods = DB::table('person_periods')->joinSub($ids(), 'scope_people', 'scope_people.id', '=', 'person_periods.person_id')
            ->whereNotNull('person_periods.city')->whereIn('person_periods.kind', [...PersonPeriod::PLACE_KINDS, 'residence'])
            ->get(['person_periods.person_id', 'person_periods.kind', 'person_periods.city', 'person_periods.status']);
        foreach ($periods as $period) {
            if (! CopyPlaces::isCity($period->city)) {
                continue;
            }
            if ($period->status === PersonPeriod::REJECTED) {
                unset($found[$period->kind][$period->city][$period->person_id]);
            } else {
                $found[$period->kind][$period->city][$period->person_id] = true;
            }
        }

        $sums = ['lives' => count($lives)];
        foreach ([PersonOrigins::ORIGIN => 'origin', PersonOrigins::BIRTH => 'birth', PersonOrigins::DEATH => 'death', 'residence' => 'residence'] as $kind => $key) {
            $persons = [];
            foreach ($found[$kind] ?? [] as $city => $list) {
                $cities[$city] ??= self::CITY;
                $cities[$city]["{$key}s"] = count($list);
                foreach (array_keys($list) as $person) {
                    $persons[$person] = true;
                    if (($at[$person] ?? null) !== null) {
                        $cities[$city]["{$key}_decades"][$at[$person]] = ($cities[$city]["{$key}_decades"][$at[$person]] ?? 0) + 1;
                    }
                }
            }
            $sums[$kind] = count($persons);
        }

        return $sums;
    }

    public static function project(float $lat, float $lon): array
    {
        $m = self::MAP;
        $k = $m['width'] / (($m['lon1'] - $m['lon0']) * cos(deg2rad(30)));

        return [
            round(($lon - $m['lon0']) * $k * cos(deg2rad(30)), 1),
            round(($m['lat1'] - $lat) * $k, 1),
        ];
    }

    /**
     * The works made on another text that are counted (step 14.350): the type in work_relations, and its name
     * @i18n
     */
    public const DERIVED = ['commentary' => 'شرح', 'gloss' => 'حاشیه', 'translation' => 'ترجمه', 'abridgment' => 'تلخیص', 'supplement' => 'تکمله',
        'versification' => 'نظم', 'refutation' => 'ردیه'];

    /**
     * The data of a copy whose presence is counted (step 14.348): the name, and the condition on the scope's copies
     * (InsightsScope::open). The names stay Persian in the cached data and are translated where printed.
     * @i18n
     */
    public const COMPLETENESS = [
        'date' => ['تاریخ کتابت', 'manuscripts.copy_date_from IS NOT NULL'],
        'scribe' => ['نام کاتب', 'manuscripts.scribe_named'],
        'place' => ['جای کتابت', "COALESCE(manuscripts.copy_place, '') != ''"],
        'script' => ['خط', 'manuscripts.scripted'],
        'extent' => ['شمار برگ', 'manuscripts.extent_given'],
        'lines' => ['شمار سطر', 'manuscripts.`lines` IS NOT NULL'],
        'size' => ['ابعاد', 'manuscripts.size_given'],
        'incipit' => ['آغاز متن', 'manuscripts.incipit_given'],
    ];

    private static function share(int $part, int $whole): float
    {
        return $whole > 0 ? round($part * 100 / $whole, 1) : 0.0;
    }
}
