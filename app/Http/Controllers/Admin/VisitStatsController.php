<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Post;
use App\Models\SiteSetting;
use App\Models\Source;
use App\Models\Subject;
use App\Models\Work;
use App\Support\Fa;
use App\Support\GeoCountry;
use App\Support\PageViews;
use App\Support\Referrers;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * «آمار بازدید» (backlog item 103): the site's daily views and visitors, the devices and referrers, and the most
 * viewed records of each type. The counts come from App\Support\PageViews.
 */
class VisitStatsController extends Controller
{
    public const PERIODS = SearchStatsController::PERIODS;

    /** Other pages by their route name */
    public const PAGE_LABELS = [
        'compare' => 'مقایسۀ نسخه‌ها',
        'cite.show' => 'ارجاع آماده',
        'open-data' => 'دادۀ باز',
        'home' => 'صفحۀ خانه',
        'about' => 'درباره ما',
        'contact' => 'تماس با ما',
        'insights' => 'بینش‌ها',
        'sources.index' => 'منابع و مراجع',
        'libraries.index' => 'کتابخانه‌ها',
        'subjects.index' => 'موضوعات',
        'catalogers.index' => 'فهرست‌نگاران',
        'posts.index' => 'نوشته‌ها',
        'contribute.index' => 'مشارکت',
        'contributions.index' => 'مشارکت‌کنندگان',
        'login' => 'ورود',
        'register' => 'ثبت‌نام',
        'profile' => 'حساب من',
        'my.suggestions' => 'پیشنهادهای من',
        'notifications.index' => 'اعلان‌ها',
    ];

    /** The pages counted by their content too: route name => heading */
    private const DETAIL_LABELS = [
        'compare' => 'نسخه‌های مقایسه‌شده',
        'cite.show' => 'ارجاع‌های بازشده',
        'insights.topic' => 'موضوع‌های بینش‌ها',
    ];

    public function index(Request $request)
    {
        $days = (int) $request->query('days', 30);
        if (! array_key_exists($days, self::PERIODS)) {
            $days = 30;
        }
        $today = now(PageViews::TIMEZONE)->startOfDay();
        $since = $today->copy()->subDays($days - 1);
        $rows = PageViews::rows($since->toDateString(), [PageViews::SITE, '_device', '_member', '_locale', '_country', '_referrer', PageViews::LANDING]);

        $site = $rows->where('type', PageViews::SITE)->keyBy('day');
        // Every day of the period, so a quiet day shows as a gap rather than disappearing
        $calendar = [];
        for ($d = $since->copy(); $d->lte($today); $d->addDay()) {
            $row = $site->get($d->toDateString());
            $calendar[] = ['day' => $d->copy(), 'views' => (int) ($row->views ?? 0), 'visitors' => (int) ($row->visitors ?? 0)];
        }
        $sum = fn (string $type) => $rows->where('type', $type)->groupBy('ref')->map(fn ($g) => (int) $g->sum('views'));

        $views = (int) $site->sum('views');
        $referrers = $sum('_referrer');
        $sources = array_fill_keys(array_keys(Referrers::GROUPS), 0);
        $sites = [];
        $internal = 0;
        foreach ($referrers as $host => $n) {
            $group = Referrers::group((string) $host);
            // A click inside the site, or the way back from signing in with Google
            if ($group === 'self' || $group === 'sign_in') {
                $internal += $n;

                continue;
            }
            $sources[$group] += $n;
            if ($group !== 'direct') {
                $label = Referrers::label((string) $host);
                $sites[$label] = ($sites[$label] ?? 0) + $n;
            }
        }
        arsort($sites);

        // Landing pages (step 14.473): the pages reached from outside, with the ways in to each
        $landing = [];
        foreach ($rows->where('type', PageViews::LANDING) as $row) {
            [$group, $type, $ref] = array_pad(explode('|', $row->ref, 3), 3, '');
            $entry = $landing["$type|$ref"] ??= (object) ['type' => $type, 'ref' => $ref, 'views' => 0, 'groups' => []];
            $entry->views += (int) $row->views;
            $entry->groups[$group] = ($entry->groups[$group] ?? 0) + (int) $row->views;
        }
        $landing = collect($landing)->sortByDesc('views')->take(20);
        foreach ($landing->groupBy('type') as $type => $entries) {
            $labels = $this->labels($type, $entries->pluck('ref'));
            foreach ($entries as $entry) {
                $entry->label = $labels[$entry->ref]['label'] ?? $entry->ref;
                $entry->url = $labels[$entry->ref]['url'] ?? null;
                arsort($entry->groups);
            }
        }

        $top = [];
        foreach (array_keys(PageViews::TYPE_LABELS) as $type) {
            $items = PageViews::top($type, $since->toDateString(), $type === 'source_page' ? 20 : 10);
            if ($items->isNotEmpty()) {
                $labels = $this->labels($type, $items->keys());
                $top[$type] = $items->map(fn ($n, $ref) => (object) (['views' => $n->views, 'visitors' => $n->visitors] + ($labels[$ref] ?? ['label' => $ref, 'url' => null])));
            }
        }

        // What the pages of many contents showed (step 14.813), by page
        $details = [];
        foreach (self::DETAIL_LABELS as $page => $label) {
            $items = PageViews::topDetails($page, $since->toDateString());
            if ($items->isNotEmpty()) {
                $labels = $this->detailLabels($page, $items->keys());
                $details[$label] = $items->map(fn ($n, $ref) => (object) (['views' => $n->views, 'visitors' => $n->visitors] + ($labels[$ref] ?? ['label' => $ref, 'url' => null])));
            }
        }

        return view('admin.visit_stats.index', [
            'days' => $days,
            'daily' => $calendar,
            'totals' => [
                'views' => $views,
                'visitors' => (int) $site->sum('visitors'),
                'busiest' => (int) $site->max('visitors'),
                'mobile' => (int) ($sum('_device')['mobile'] ?? 0),
                'members' => (int) ($sum('_member')['member'] ?? 0),
                'internal' => $internal,
            ],
            // Views by language, only when more than one language has views in the period (step 14.641)
            'locales' => $this->localeViews($sum('_locale')),
            // Views by the visitor's country (step 14.748)
            'countries' => $this->countryViews($sum('_country')),
            'geoipVersion' => GeoCountry::available() ? (GeoCountry::version() ?? '') : null,
            'sources' => $sources,
            'sites' => array_slice($sites, 0, 15, true),
            'landing' => $landing->values(),
            'beaconSince' => SiteSetting::get('visits.beacon_since'),
            'top' => $top,
            'details' => $details,
            // At most the last 30 days: read from the single views
            'networks' => PageViews::networks($today->copy()->subDays(min($days, 30) - 1)->toDateString())
                ->each(fn ($n) => $n->country = $n->country ? \Locale::getDisplayRegion('-' . $n->country, 'fa') : 'نامعلوم'),
            'lastAggregated' => PageViews::lastAggregated(),
        ]);
    }

    /** name of language => views, or [] when one language only has views */
    private function localeViews(Collection $byCode): array
    {
        $byCode = $byCode->filter();
        if ($byCode->count() < 2) {
            return [];
        }
        $named = [];
        foreach ($byCode->sortDesc() as $code => $n) {
            $name = config("locales.supported.$code.name", $code);
            $named[$name] = ($named[$name] ?? 0) + $n;
        }

        return $named;
    }

    /** Persian name of country => views, the first 15, then «دیگر» and «نامعلوم» (no country known) */
    private function countryViews(Collection $byCode): array
    {
        $byCode = $byCode->filter();
        $unknown = (int) ($byCode[''] ?? 0);
        $known = $byCode->except([''])->sortDesc();
        $named = [];
        foreach ($known->take(15) as $code => $n) {
            $name = \Locale::getDisplayRegion('-' . $code, 'fa');
            $named[$name !== '' && $name !== $code ? $name : $code] = $n;
        }
        if ($rest = (int) $known->slice(15)->sum()) {
            $named['کشورهای دیگر'] = $rest;
        }
        if ($unknown) {
            $named['نامعلوم'] = $unknown;
        }

        return $named;
    }

    /** detail => [label, url] of a page's contents, as its controller described them (PageViews::describe) */
    private function detailLabels(string $page, Collection $details): array
    {
        if ($page === 'compare') {
            $names = $this->labels('manuscript', $details->flatMap(fn ($ids) => explode(',', $ids))->unique()->values());

            return $details->mapWithKeys(fn ($ids) => [$ids => [
                'label' => implode(' / ', array_map(fn ($id) => $names[$id]['label'] ?? 'نسخۀ ' . Fa::digits($id), explode(',', $ids))),
                'url' => route('compare', ['ms' => $ids]),
            ]])->all();
        }
        if ($page === 'insights.topic') {
            return $details->mapWithKeys(fn ($topic) => [$topic => [
                'label' => config("insights.topics.$topic.name", $topic),
                'url' => config("insights.topics.$topic") ? route('insights.topic', $topic) : null,
            ]])->all();
        }
        $sources = Source::whereIn('code', $details->map(fn ($d) => explode('/', $d)[0])->unique())->get()->keyBy('code');

        return $details->mapWithKeys(function ($detail) use ($sources) {
            [$code, $volume, $at] = array_pad(explode('/', $detail, 3), 3, null);
            $entry = $at !== null && str_starts_with($at, 'e:') ? substr($at, 2) : null;
            $label = ($sources->get($code)?->short_name ?: $sources->get($code)?->title ?: $code) . ($volume !== null ? '، ج ' . Fa::digits($volume) : '')
                . ($entry !== null ? '، مدخل ' . Fa::digits($entry) : ($at !== null ? '، ص ' . Fa::digits($at) : ''));

            return [$detail => ['label' => $label, 'url' => route('cite.show', array_filter(
                ['source' => $code, 'volume' => $volume, 'entry' => $entry, 'page' => $entry === null ? $at : null], fn ($v) => $v !== null))]];
        })->all();
    }

    /** ref => [label, url] of the records or pages of a type */
    private function labels(string $type, Collection $refs): array
    {
        $ids = $refs->map(fn ($ref) => (int) $ref)->all();
        $records = fn (string $model, callable $label, string $route, array $with = []) => $model::with($with)->whereIn('id', $ids)->get()
            ->mapWithKeys(fn ($record) => [(string) $record->id => ['label' => $label($record), 'url' => route($route, $record)]])->all();
        $sourceNames = fn () => Source::whereIn('code', $refs->map(fn ($ref) => explode('/', $ref)[0])->unique())->get()
            ->mapWithKeys(fn ($s) => [$s->code => $s->short_name ?: $s->title]);

        return match ($type) {
            'manuscript' => $records(Manuscript::class, fn ($m) => trim(($m->work?->primary_title ?? '') . ' — ' . ($m->libraryRecord?->name ?? $m->library) . ' ' . Fa::digits($m->shelfmark), ' —'),
                'manuscripts.show', ['work:id,primary_title', 'libraryRecord:id,name']),
            'work' => $records(Work::class, fn ($w) => $w->primary_title, 'works.show'),
            'person' => $records(Person::class, fn ($p) => $p->name, 'people.show'),
            'library' => $records(Library::class, fn ($l) => $l->display_name, 'libraries.show'),
            'cataloger' => $records(Cataloger::class, fn ($c) => $c->display_name, 'catalogers.show'),
            'subject' => $records(Subject::class, fn ($s) => $s->name, 'subjects.show'),
            'post' => $records(Post::class, fn ($p) => $p->title, 'posts.show'),
            'source_page', 'source_item' => (function () use ($type, $refs, $sourceNames) {
                $names = $sourceNames();

                return $refs->mapWithKeys(function ($ref) use ($type, $names) {
                    [$code, $volume, $at] = array_pad(explode('/', $ref, 3), 3, '');
                    $label = ($names[$code] ?? $code) . '، ج ' . Fa::digits($volume) . ($type === 'source_page' ? '، ص ' : '، مدخل ') . Fa::digits($at);
                    $url = $type === 'source_page'
                        ? route('source-pages.show', ['code' => $code, 'volume' => $volume, 'page' => $at])
                        : route('source-items.show', ['code' => $code, 'volume' => $volume, 'key' => $at]);

                    return [$ref => ['label' => $label, 'url' => $url]];
                })->all();
            })(),
            'source' => $sourceNames()->mapWithKeys(fn ($name, $code) => [$code => ['label' => $name, 'url' => route('sources.show', $code)]])->all(),
            'search' => $refs->mapWithKeys(fn ($tab) => [$tab => [
                'label' => ['works' => 'آثار', 'manuscripts' => 'نسخه‌ها', 'authors' => 'پدیدآوران', 'scribes' => 'کاتبان', 'sources' => 'منابع', 'people' => 'اشخاص (زبانۀ پیشین)'][$tab] ?? ($tab === '' ? 'بی تب' : $tab),
                'url' => route('search', array_filter(['type' => $tab])),
            ]])->all(),
            default => $refs->mapWithKeys(function ($name) {
                try {
                    $url = route($name);
                } catch (\Throwable) {
                    $url = null;
                }

                return [$name => ['label' => self::PAGE_LABELS[$name] ?? $name, 'url' => $url]];
            })->all(),
        };
    }
}
