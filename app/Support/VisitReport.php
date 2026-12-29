<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of «آمار بازدید» for some days (step 14.838), from the counts of PageViews.
 *
 * On the days config('visits.crawled') names, most views were crawlers'. Of those days the whole is estimated from the
 * phones' views, and every share (countries, ways in, kinds of page) is taken from the other days only, unless the
 * recorded counts themselves are asked for ($raw).
 *
 * With a filter (step 14.868) every number is counted from the single views; a crawled day is then left empty rather
 * than estimated, unless the filter itself leaves the crawlers out.
 */
final class VisitReport
{
    /** @var array<string, Collection> type => rows of day, ref, views, visitors */
    private array $rows;

    private const TYPES = [PageViews::SITE, '_device', '_member', '_locale', '_country', '_referrer', PageViews::LANDING];

    private readonly bool $filtered;

    public function __construct(public readonly VisitPeriod $period, private readonly bool $raw = false, public readonly VisitFilter $filter = new VisitFilter)
    {
        $this->filtered = $filter->isActive();
        $rows = $this->filtered ? $this->filteredRows() : PageViews::rows($period->since(), self::TYPES, $period->until());
        $this->rows = $rows->groupBy('type')->all();
    }

    /** What PageViews::rows gives, of the views the filter lets through */
    private function filteredRows(): Collection
    {
        $keys = [
            PageViews::SITE => "''", '_device' => "IF(is_mobile, 'mobile', 'desktop')", '_member' => "IF(is_member, 'member', 'guest')",
            '_locale' => 'COALESCE(locale, ' . DB::getPdo()->quote((string) config('locales.default')) . ')', '_country' => "COALESCE(country, '')", '_referrer' => "COALESCE(referrer, '')",
        ];
        $count = 'COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors';
        $rows = collect();
        foreach ($keys as $type => $key) {
            $rows = $rows->concat($this->single()->selectRaw("day, $key AS ref, $count")->groupBy('day', DB::raw('2'))->get()->each(fn ($row) => $row->type = $type));
        }
        $landing = $this->single()->whereNotNull('referrer')->where('referrer', '<>', PageViews::SELF)
            ->select('day', 'type', 'ref', 'referrer')->selectRaw($count)->groupBy('day', 'type', 'ref', 'referrer')->get();
        foreach ($landing as $row) {
            $group = Referrers::group((string) $row->referrer);
            if (isset(Referrers::GROUPS[$group]) && $group !== 'direct') {
                $rows->push((object) ['day' => $row->day, 'type' => PageViews::LANDING, 'ref' => "$group|{$row->type}|{$row->ref}", 'views' => $row->views, 'visitors' => $row->visitors]);
            }
        }

        return $rows;
    }

    /** A day whose counts are mostly crawlers' */
    private function isTainted(string $day): bool
    {
        return ! $this->raw && self::isCrawled($day) && ! $this->filter->leavesCrawlersOut();
    }

    public static function isCrawled(string $day): bool
    {
        foreach ((array) config('visits.crawled') as [$from, $to]) {
            if ($day >= $from && $day <= $to) {
                return true;
            }
        }

        return false;
    }

    /** The days of the period whose readers are estimated or, with a filter, left out */
    public function estimatedDays(): array
    {
        return array_values(array_filter($this->period->days(), $this->isTainted(...)));
    }

    /** The ranges of days no share or list of pages is taken from */
    public function leftOut(): array
    {
        return $this->raw || $this->filter->leavesCrawlersOut() ? [] : (array) config('visits.crawled');
    }

    /** day => [views, visitors, estimated], every day of the period; null for a day left out @return array<string, array> */
    public function daily(): array
    {
        $site = $this->of(PageViews::SITE)->keyBy('day');
        $phones = $this->of('_device')->where('ref', 'mobile')->keyBy('day');
        $daily = [];
        foreach ($this->period->days() as $day) {
            $views = (int) ($site[$day]->views ?? 0);
            $visitors = (int) ($site[$day]->visitors ?? 0);
            if ($this->filtered && $this->isTainted($day)) {
                $daily[$day] = ['views' => null, 'visitors' => null, 'estimated' => false];

                continue;
            }
            $estimated = $views > 0 && $this->isTainted($day);
            if ($estimated) {
                $ratio = self::ratio();
                $views = min($views, (int) round(($phones[$day]->views ?? 0) * $ratio['views']));
                $visitors = min($visitors, $views, (int) round(($phones[$day]->visitors ?? 0) * $ratio['visitors']));
            }
            $daily[$day] = ['views' => $views, 'visitors' => $visitors, 'estimated' => $estimated];
        }

        return $daily;
    }

    /** The whole over the phones' on the clean days; 1 when those days are not in the table */
    private static function ratio(): array
    {
        static $known = [];
        [$from, $to] = config('visits.crawled_base');

        return $known["$from|$to|" . DB::connection()->getDatabaseName()] ??= (function () use ($from, $to) {
            $sum = fn (string $type, string $ref) => DB::table('page_view_daily')->where('type', $type)->where('ref', $ref)
                ->whereBetween('day', [$from, $to])->selectRaw('SUM(views) AS views, SUM(visitors) AS visitors')->first();
            $site = $sum(PageViews::SITE, '');
            $phones = $sum('_device', 'mobile');

            return ['views' => $phones->views ? $site->views / $phones->views : 1, 'visitors' => $phones->visitors ? $site->visitors / $phones->visitors : 1];
        })();
    }

    /** views of the period and the mean of its daily visitors */
    public function totals(): array
    {
        $daily = $this->daily();

        return [
            'views' => array_sum(array_column($daily, 'views')),
            'visitorDays' => array_sum(array_column($daily, 'visitors')),
            'days' => $counted = count(array_filter($daily, fn ($day) => $day['views'] !== null)),
            'visitors' => array_sum(array_column($daily, 'visitors')) / max(1, $counted),
            'busiest' => max(0, ...array_column($daily, 'visitors')),
        ];
    }

    /** ref => views of a breakdown, over the days not estimated */
    public function breakdown(string $type): Collection
    {
        $views = $this->clean($type)->groupBy('ref')->map(fn ($rows) => (int) $rows->sum('views'));
        // The days before countries were noted have no row of them at all: their views are of no known country
        if ($type === '_country' && ($missing = $this->whole() - $views->sum()) > 0) {
            $views[''] = ($views[''] ?? 0) + $missing;
        }

        return $views->sortDesc();
    }

    /** The views of a value of a breakdown by day, for a small line; null on an estimated day */
    public function line(string $type, string $ref): array
    {
        $byDay = $this->clean($type)->where('ref', $ref)->pluck('views', 'day');

        return array_map(fn ($day) => $this->isTainted($day) ? null : (int) ($byDay[$day] ?? 0), $this->period->days());
    }

    /** The views the shares are taken of: those of the days not estimated */
    public function whole(): int
    {
        return (int) $this->clean(PageViews::SITE)->sum('views');
    }

    /** The ways into the site: groups => views, sites => views by name, internal => clicks inside the site */
    public function entries(): array
    {
        $groups = array_fill_keys(array_keys(Referrers::GROUPS), 0);
        $sites = [];
        $internal = 0;
        foreach ($this->breakdown('_referrer') as $host => $views) {
            $group = Referrers::group((string) $host);
            // A click inside the site, or the way back from signing in with Google
            if ($group === 'self' || $group === 'sign_in') {
                $internal += $views;

                continue;
            }
            $groups[$group] += $views;
            if ($group !== 'direct') {
                $label = Referrers::label((string) $host);
                $sites[$label] = ($sites[$label] ?? 0) + $views;
            }
        }
        arsort($sites);

        return ['groups' => $groups, 'sites' => $sites, 'internal' => $internal, 'total' => array_sum($groups)];
    }

    /** group => the entries of each day; null on an estimated day */
    public function entriesDaily(): array
    {
        $days = $this->period->days();
        $lines = array_fill_keys(array_keys(Referrers::GROUPS),
            array_fill_keys($days, 0));
        foreach ($this->clean('_referrer') as $row) {
            $group = Referrers::group((string) $row->ref);
            if (isset($lines[$group][$row->day])) {
                $lines[$group][$row->day] += (int) $row->views;
            }
        }

        return array_map(fn ($line) => array_map(fn ($day) => $this->isTainted($day) ? null : $line[$day], $days), $lines);
    }

    /** The pages reached from outside, most first: type, ref, views, groups. $group keeps one way in only */
    public function landing(int $limit, ?string $group = null): Collection
    {
        $pages = [];
        foreach ($this->clean(PageViews::LANDING) as $row) {
            [$by, $type, $ref] = array_pad(explode('|', $row->ref, 3), 3, '');
            if ($group !== null && $group !== $by) {
                continue;
            }
            $page = $pages["$type|$ref"] ??= (object) ['type' => $type, 'ref' => $ref, 'views' => 0, 'groups' => []];
            $page->views += (int) $row->views;
            $page->groups[$by] = ($page->groups[$by] ?? 0) + (int) $row->views;
        }

        return collect($pages)->sortByDesc('views')->take($limit)->values()->each(fn ($page) => arsort($page->groups));
    }

    /** kind of page => views */
    public function kinds(): Collection
    {
        $last = PageViews::lastAggregated() ?? '0000-00-00';
        $within = function ($q) {
            $q->whereBetween('day', [$this->period->since(), $this->period->until()])->whereIn('type', array_keys(PageViews::TYPE_LABELS));
            foreach ($this->leftOut() as $range) {
                $q->whereNotBetween('day', $range);
            }
        };
        if ($this->filtered) {
            return $this->single()->select('type')->selectRaw('COUNT(*) AS views')->groupBy('type')->pluck('views', 'type')->map(fn ($n) => (int) $n)->sortDesc();
        }
        $folded = DB::table('page_view_daily')->tap($within)->where('day', '<=', $last)->select('type')->selectRaw('SUM(views) AS views')->groupBy('type')->get();
        $live = DB::table('page_views')->tap($within)->where('day', '>', $last)->select('type')->selectRaw('COUNT(*) AS views')->groupBy('type')->get();

        return $folded->concat($live)->groupBy('type')->map(fn ($rows) => (int) $rows->sum('views'))->sortDesc();
    }

    /** The pages whose views rose or fell most against the days before, as type, ref, now, before */
    public function movers(VisitPeriod $before, bool $rising, int $limit = 10): Collection
    {
        $change = 'SUM(IF(day >= ?, views, 0)) - SUM(IF(day < ?, views, 0))';
        $since = $this->period->since();

        // One row a day of each page, or one a view
        $counts = $this->filtered
            ? DB::query()->fromSub($this->filter->apply(DB::table('page_views')->whereBetween('day', [$before->since(), $this->period->until()]), $before->since(), $this->period->until())
                ->select('day', 'type', 'ref')->selectRaw('1 AS views'), 'v')
            : DB::table('page_view_daily')->whereBetween('day', [$before->since(), $this->period->until()]);

        return $counts->whereIn('type', array_keys(PageViews::TYPE_LABELS))->select('type', 'ref')
            ->selectRaw('SUM(IF(day >= ?, views, 0)) AS `now`, SUM(IF(day < ?, views, 0)) AS `before`', [$since, $since])
            ->groupBy('type', 'ref')->havingRaw($rising ? "$change >= 3" : "$change <= -3", [$since, $since])
            ->orderByRaw("$change " . ($rising ? 'DESC' : 'ASC'), [$since, $since])->limit($limit)->get();
    }

    /** Views by day of the week (0 is Saturday) and hour of the day, Tehran time; and the first day they are known of */
    public function hours(): array
    {
        $grid = array_fill(0, 7, array_fill(0, 24, 0));
        // Iran has had no daylight saving since 2022
        foreach ($this->single()->whereNotNull('noted_at')
            ->selectRaw('WEEKDAY(noted_at + INTERVAL 210 MINUTE) AS d, HOUR(noted_at + INTERVAL 210 MINUTE) AS h, COUNT(*) AS n')
            ->groupBy('d', 'h')->get() as $row) {
            // MariaDB's week starts on Monday
            $grid[((int) $row->d + 2) % 7][(int) $row->h] = (int) $row->n;
        }

        return $grid;
    }

    /** value => views of a column only the single views have (browser, os, campaign) */
    public function facts(string $column, int $limit = 12): Collection
    {
        abort_unless(in_array($column, ['browser', 'os', 'campaign'], true), 500);

        return $this->single()->whereNotNull($column)->select($column)->selectRaw('COUNT(*) AS n')
            ->groupBy($column)->orderByDesc('n')->limit($limit)->pluck('n', $column)->map(fn ($n) => (int) $n);
    }

    /**
     * The clock of the device against the address (step 14.880): rows of the zone's country ('' for UTC), the
     * country of the IP ('' when not known) and views, the most first; only of views whose browser named its zone.
     * The two are kept apart: a VPN changes the address and not the clock, but a clock can be set to anything.
     */
    public function clocks(): Collection
    {
        return $this->single()->whereNotNull('zone')->select('zone')->selectRaw("COALESCE(country, '') AS country, COUNT(*) AS n")->groupBy('zone', DB::raw('2'))->get()
            ->groupBy(fn ($row) => PageViews::zoneCountry($row->zone) . '|' . $row->country)
            ->map(fn ($rows, $key) => (object) ['clock' => explode('|', $key)[0], 'country' => explode('|', $key)[1], 'views' => (int) $rows->sum('n')])
            ->sortByDesc('views')->values();
    }

    /** Readers seen in the period, and how many of them had also been seen on an earlier day */
    public function readers(): array
    {
        $counts = ['all' => 0, 'returning' => 0];
        // In parts: a statement takes no more than 65,535 bindings
        foreach ($this->single()->whereNotNull('reader')->distinct()->pluck('reader')->chunk(5000) as $readers) {
            $days = DB::table('page_views')->whereIn('reader', $readers)->where('day', '<=', $this->period->until())
                ->select('reader')->selectRaw('MIN(day) AS first, MAX(day) AS last')->groupBy('reader');
            $counts['all'] += $readers->count();
            $counts['returning'] += DB::query()->fromSub($days, 'r')->whereColumn('first', '<', 'last')->count();
        }

        return $counts;
    }

    /** The visits (sessions): how many, pages in each, the share with one page; the time and depth pages were read */
    public function visits(): array
    {
        $visits = $this->single()->whereNotNull('session')->select('session')->selectRaw('COUNT(*) AS pages, SUM(seconds) AS seconds')->groupBy('session');
        $sum = DB::query()->fromSub($visits, 's')->selectRaw('COUNT(*) AS n, AVG(pages) AS pages, AVG(pages = 1) AS single, AVG(seconds) AS seconds')->first();
        $read = $this->single()->whereNotNull('seconds')->selectRaw('AVG(seconds) AS seconds, AVG(scroll) AS scroll')->first();

        return ['n' => (int) $sum->n, 'pages' => (float) $sum->pages, 'single' => (float) $sum->single,
            'seconds' => (float) $sum->seconds, 'pageSeconds' => (float) $read->seconds, 'scroll' => (float) $read->scroll];
    }

    /**
     * The views of the visits, each with the page before and after it in its visit (step 14.871); the same page loaded
     * again is one step, a new search is a step of its own. The page asked for is not filtered here, since its
     * neighbours are what is wanted.
     */
    private function steps(): Builder
    {
        $since = $this->period->since();
        $until = $this->period->until();
        $order = 'OVER (PARTITION BY session ORDER BY noted_at, id)';
        $views = $this->filter->general()->apply(DB::table('page_views')->whereBetween('day', [$since, $until]), $since, $until, $this->filtered ? $this->leftOut() : [])
            ->whereNotNull('session')->select('id', 'session', 'type', 'ref', 'noted_at')->selectRaw("LAG(type) $order AS was_type, LAG(ref) $order AS was_ref");
        $distinct = DB::query()->fromSub($views, 'v')->whereRaw("(was_type IS NULL OR type = 'search' OR type <> was_type OR ref <> was_ref)")->select('id', 'session', 'type', 'ref', 'noted_at');

        return DB::query()->fromSub(DB::query()->fromSub($distinct, 'd')->select('session', 'type', 'ref')
            ->selectRaw("LAG(type) $order AS from_type, LAG(ref) $order AS from_ref, LEAD(type) $order AS to_type, LEAD(ref) $order AS to_ref"), 'steps');
    }

    /** kind of page => kind opened after it ('' where the visit ended) => how many times; the most opened kind first */
    public function paths(): array
    {
        $paths = [];
        foreach ($this->steps()->select('type')->selectRaw("COALESCE(to_type, '') AS next, COUNT(*) AS n")->groupBy('type', 'next')->get() as $row) {
            $paths[$row->type][$row->next] = (int) $row->n;
        }
        uasort($paths, fn ($a, $b) => array_sum($b) <=> array_sum($a));

        return $paths;
    }

    /** The visits that searched: how many, those that opened a record right from the results, searches and records opened in all */
    public function searching(): array
    {
        $visits = $this->steps()->where('type', 'search')->select('session')
            ->selectRaw("COUNT(*) AS searches, SUM(COALESCE(to_type, '') NOT IN ('', 'search', 'page')) AS opened, SUM(to_type IS NULL) AS ended")->groupBy('session');
        $row = DB::query()->fromSub($visits, 's')->selectRaw('COUNT(*) AS n, SUM(opened > 0) AS found, SUM(searches) AS searches, SUM(opened) AS opened, SUM(ended) AS ended')->first();

        return array_map(intval(...), (array) $row);
    }

    /** The pages opened right before ('from') or after ('to') the page asked for, as rows of type, ref, views */
    public function beside(string $side, int $limit): Collection
    {
        [$type, $ref] = $this->filter->page;

        return $this->steps()->where('type', $type)->where('ref', $ref)->whereNotNull("{$side}_type")
            ->select(["{$side}_type AS type", "{$side}_ref AS ref"])->selectRaw('COUNT(*) AS views')
            ->groupBy("{$side}_type", "{$side}_ref")->orderByDesc('views')->orderBy("{$side}_ref")->limit($limit)->get();
    }

    /** kind of page => its mean seconds in view and depth, for kinds with a few measured views */
    public function reading(): Collection
    {
        return $this->single()->whereNotNull('seconds')->select('type')
            ->selectRaw('COUNT(*) AS n, AVG(seconds) AS seconds, AVG(scroll) AS scroll')
            ->groupBy('type')->havingRaw('COUNT(*) >= 5')->orderByDesc('seconds')->get();
    }

    /** The most viewed records or pages of a type: ref => views, visitors */
    public function top(string $type, int $limit): Collection
    {
        if (! $this->filtered) {
            return PageViews::top($type, $this->period->since(), $limit, $this->period->until(), $this->leftOut());
        }

        return $this->ranked($this->single()->where('type', $type), 'ref', $limit);
    }

    /** The most opened contents of a page (PageViews::describe) */
    public function topDetails(string $page, int $limit): Collection
    {
        if (! $this->filtered) {
            return PageViews::topDetails($page, $this->period->since(), $limit, $this->period->until(), $this->leftOut());
        }

        return $this->ranked($this->single()->where('type', 'page')->where('ref', $page)->whereNotNull('detail'), 'detail', $limit);
    }

    private function ranked(Builder $views, string $column, int $limit): Collection
    {
        return $views->select($column)->selectRaw('COUNT(*) AS views, COUNT(DISTINCT day, visitor) AS visitors')->groupBy($column)
            ->orderByDesc('views')->limit($limit)->get()
            ->mapWithKeys(fn ($row) => [$row->{$column} => (object) ['views' => (int) $row->views, 'visitors' => (int) $row->visitors]]);
    }

    /** The networks with the most views, at most in the last 30 days of the period */
    public function networks(int $limit): Collection
    {
        $since = max($this->period->since(), $this->period->to->copy()->subDays(29)->toDateString());

        return PageViews::groupNetworks($this->single()->where('day', '>=', $since))->orderByDesc('views')->limit($limit)->get();
    }

    /** The single views of the period; with a filter, those it lets through, without the days left out */
    private function single(): Builder
    {
        return $this->filter->apply(DB::table('page_views')->whereBetween('day', [$this->period->since(), $this->period->until()]),
            $this->period->since(), $this->period->until(), $this->filtered ? $this->leftOut() : []);
    }

    private function of(string $type): Collection
    {
        return $this->rows[$type] ?? collect();
    }

    private function clean(string $type): Collection
    {
        return $this->of($type)->reject(fn ($row) => $this->isTainted((string) $row->day));
    }
}
