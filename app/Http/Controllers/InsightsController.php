<?php

namespace App\Http\Controllers;

use App\Helpers\TextNormalizer;
use App\Models\CatalogVolume;
use App\Models\Language;
use App\Models\Library;
use App\Models\Person;
use App\Models\Script;
use App\Models\Subject;
use App\Models\Work;
use App\Models\SearchLog;
use App\Support\CopyPlaces;
use App\Support\ExportQuota;
use App\Support\InsightsExport;
use App\Support\SearchExport;
use App\Support\FirsthandCoverage;
use App\Support\Insights;
use App\Support\TextSearch;
use App\Support\InsightsScope;
use App\Support\PageViews;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class InsightsController extends Controller
{
    /** The hub of the statistics, or one of its topic pages (config insights.topics, backlog item 153) */
    public function index(Request $request, ?string $topic = null)
    {
        $scope = $this->scope($request);
        if ($topic !== null) {
            PageViews::describe($request, $topic); // which topic, for the visit stats (step 14.813)
        }

        // How far the copies stand on their libraries' own catalogues (step 14.256): a measure of the whole site, so
        // only on the page that is not narrowed to a scope
        $coverage = $scope->isEmpty() ? FirsthandCoverage::summary() : null;

        return view('insights.index', ['data' => Insights::localized(Insights::get($scope)), 'map' => Insights::MAP, 'scope' => $scope, 'coverage' => $coverage,
            'topic' => $topic, 'topics' => array_map(fn (array $t) => [...$t, 'name' => __($t['name']), 'title' => __($t['title']), 'lead' => __($t['lead'])],
                config('insights.topics'))]);
    }

    /**
     * The cities of the map with their counts by decade in every layer (step 14.377): the script of the map asks for
     * them when the map comes into view, so the page of the places is not sent with them. The same scope as the page.
     */
    public function map(Request $request)
    {
        return response()->json(['cities' => Insights::mapCities(Insights::get($this->scope($request))['places']['cities'])])
            ->header('Cache-Control', 'private, max-age=600');
    }

    /**
     * One table of the page as an Excel or CSV file, under the page's filters (backlog item 204): `table` is its file
     * key (InsightsTables). The same row limits and daily quota as the export of a search, and it counts among the
     * exports in the search stats, with the table as its query and the scope as its filters.
     */
    public function export(Request $request)
    {
        $file = (string) $request->query('table', '');
        abort_unless(preg_match('/^[a-z0-9-]{1,60}$/', $file), 404);
        $remaining = ExportQuota::remaining($request->user(), $request->ip());
        if ($remaining === 0) {
            return ExportQuota::refuse($request->user());
        }
        $scope = $this->scope($request);
        $table = InsightsExport::tables($scope)[$file] ?? abort(404);
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';
        $rows = InsightsExport::rows($table, min($request->user() ? SearchExport::MEMBER_LIMIT : SearchExport::GUEST_LIMIT, $remaining));
        ExportQuota::take($request->user(), $request->ip(), count($rows));
        if (SearchLog::isCountable($request)) {
            rescue(fn () => SearchLog::create(['query' => $file, 'type' => 'insights', 'scope' => 'insights', 'filters' => $scope->query() ?: null,
                'results_count' => count($table['rows']), 'is_member' => $request->user() !== null,
                'user_id' => $request->user()?->search_history ? $request->user()->id : null, 'kind' => SearchLog::KIND_EXPORT, 'format' => $format]), report: false);
        }

        return InsightsExport::download($table, $rows, $format, InsightsExport::fileName($file, $scope));
    }

    private function scope(Request $request): InsightsScope
    {
        $scope = InsightsScope::fromRequest($request);
        // A scope not yet in the cache is built now, which reads much of the data: a few per visitor and hour
        if (! $scope->isEmpty() && ! Insights::isCached($scope)) {
            $key = 'insights-scope:' . $request->ip();
            abort_if(RateLimiter::tooManyAttempts($key, (int) config('insights.scope_builds_per_hour')), 429);
            RateLimiter::hit($key, 3600);
        }

        return $scope;
    }

    /**
     * The choices of one filter of the form, matching what is typed: [{v: value, label, note}]. The short lists
     * (subjects, languages, scripts, cities) also answer an empty text, with their largest entries.
     */
    public function lookup(Request $request)
    {
        $field = (string) $request->query('field', '');
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 80));
        $people = function (string $role) use ($q) {
            if (mb_strlen($q) < 2) {
                return collect();
            }
            try {
                $found = Person::search(TextNormalizer::normalize($q))->take(30)->get()->filter(fn (Person $p) => $p->{"is_{$role}"})->take(10);
            } catch (\Throwable) {
                $found = TextSearch::where(Person::where("is_{$role}", true), 'name', $q)->orderByDesc('manuscripts_count')->limit(10)->get();
            }

            return $found->map(fn (Person $p) => ['v' => $p->id, 'label' => $p->tr('name'), 'note' => $p->life_span]);
        };

        $items = match ($field) {
            'author' => $people('author'),
            'scribe' => $people('scribe'),
            'work' => mb_strlen($q) < 2 ? collect() : rescue(
                fn () => Work::search(TextNormalizer::normalize($q))->take(10)->get(),
                fn () => TextSearch::where(Work::query(), 'primary_title', $q)->orderByDesc('manuscripts_count')->limit(10)->get(),
                false,
            )->map(fn (Work $w) => ['v' => $w->id, 'label' => $w->primary_title, 'note' => $w->author_name]),
            'library' => Library::when($q !== '', fn ($w) => TextSearch::where($w, ['name', 'full_name', 'city'], $q))
                ->orderByDesc('manuscripts_count')->limit(12)->get()
                ->map(fn (Library $l) => ['v' => $l->id, 'label' => $l->tr('name'), 'note' => \App\Support\Vocab::term($l->city)]),
            'city' => collect(Cache::remember('insights.lookup.cities', 86400, fn () => DB::table('manuscripts')->whereNotNull('city')->where('city', '!=', '')
                ->selectRaw('city, COUNT(*) AS n')->groupBy('city')->orderByDesc('n')->pluck('n', 'city')->all()))
                ->filter(fn ($n, $city) => $q === '' || str_contains(TextNormalizer::normalize((string) $city), TextNormalizer::normalize($q)))
                ->take(12)->map(fn ($n, $city) => ['v' => (string) $city, 'label' => (string) \App\Support\Vocab::term((string) $city), 'note' => null])->values(),
            'copy_city' => collect(CopyPlaces::cities())
                ->filter(fn ($info, $city) => $q === '' || collect([$city, ...$info['aliases']])->contains(fn ($name) => str_contains(TextNormalizer::normalize($name), TextNormalizer::normalize($q))))
                ->take(12)->map(fn ($info, $city) => ['v' => $city, 'label' => \App\Support\Vocab::term($city), 'note' => $info['aliases'] ? implode('، ', $info['aliases']) : null])->values(),
            'subject' => Subject::with('parent:id,name')->when($q !== '', fn ($w) => TextSearch::where($w, 'name', $q))->orderByDesc('works_count')->limit(12)->get()
                ->map(fn (Subject $s) => ['v' => $s->id, 'label' => $s->tr('name'), 'note' => $s->parent?->tr('name')]),
            'language' => Language::when($q !== '', fn ($w) => TextSearch::where($w, 'name', $q))->withCount('works')->orderByDesc('works_count')->limit(12)->get()
                ->map(fn (Language $l) => ['v' => $l->id, 'label' => $l->tr('name'), 'note' => null]),
            'script' => Script::when($q !== '', fn ($w) => TextSearch::where($w, 'name', $q))->withCount('manuscripts')->orderByDesc('manuscripts_count')->limit(12)->get()
                ->map(fn (Script $s) => ['v' => $s->id, 'label' => $s->tr('name'), 'note' => null]),
            'catalog' => CatalogVolume::when($q !== '', fn ($w) => TextSearch::where($w, 'title', $q))->where('manuscripts_count', '>', 0)
                ->orderByDesc('manuscripts_count')->limit(12)->get(['id', 'title', 'volume_number'])
                ->map(fn (CatalogVolume $c) => ['v' => $c->id, 'label' => $c->title, 'note' => $c->volume_number ? __('ج :n', ['n' => $c->volume_number]) : null]),
            default => collect(),
        };

        return response()->json($items->values());
    }
}
