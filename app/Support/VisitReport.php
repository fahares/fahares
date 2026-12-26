<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of «آمار بازدید» for some days (step 14.838), from the counts of PageViews.
 *
 * On the days config('visits.crawled') names, most views were crawlers'. Of those days the whole is estimated from the
 * phones' views, and every share (countries, ways in, kinds of page) is taken from the other days only, unless the
 * recorded counts themselves are asked for ($raw).
 */
final class VisitReport
{
    /** @var array<string, Collection> type => rows of day, ref, views, visitors */
    private array $rows;

    private const TYPES = [PageViews::SITE, '_device', '_member', '_locale', '_country', '_referrer', PageViews::LANDING];

    public function __construct(public readonly VisitPeriod $period, private readonly bool $raw = false)
    {
        $this->rows = PageViews::rows($period->since(), self::TYPES, $period->until())->groupBy('type')->all();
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

    /** The days of the period whose readers are estimated */
    public function estimatedDays(): array
    {
        return $this->raw ? [] : array_values(array_filter($this->period->days(), [self::class, 'isCrawled']));
    }

    /** The ranges of days no share or list of pages is taken from */
    public function leftOut(): array
    {
        return $this->raw ? [] : (array) config('visits.crawled');
    }

    /** day => [views, visitors, estimated], every day of the period @return array<string, array> */
    public function daily(): array
    {
        $site = $this->of(PageViews::SITE)->keyBy('day');
        $phones = $this->of('_device')->where('ref', 'mobile')->keyBy('day');
        $daily = [];
        foreach ($this->period->days() as $day) {
            $views = (int) ($site[$day]->views ?? 0);
            $visitors = (int) ($site[$day]->visitors ?? 0);
            $estimated = ! $this->raw && $views > 0 && self::isCrawled($day);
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
            'visitors' => array_sum(array_column($daily, 'visitors')) / max(1, count($daily)),
            'busiest' => max(0, ...array_column($daily, 'visitors')),
        ];
    }

    /** ref => views of a breakdown, over the days not estimated */
    public function breakdown(string $type): Collection
    {
        return $this->clean($type)->groupBy('ref')->map(fn ($rows) => (int) $rows->sum('views'))->sortDesc();
    }

    /** The views of a value of a breakdown by day, for a small line; null on an estimated day */
    public function line(string $type, string $ref): array
    {
        $byDay = $this->clean($type)->where('ref', $ref)->pluck('views', 'day');

        return array_map(fn ($day) => ! $this->raw && self::isCrawled($day) ? null : (int) ($byDay[$day] ?? 0), $this->period->days());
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

        return array_map(fn ($line) => array_map(fn ($day) => ! $this->raw && self::isCrawled($day) ? null : $line[$day], $days), $lines);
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
        $folded = DB::table('page_view_daily')->tap($within)->where('day', '<=', $last)->select('type')->selectRaw('SUM(views) AS views')->groupBy('type')->get();
        $live = DB::table('page_views')->tap($within)->where('day', '>', $last)->select('type')->selectRaw('COUNT(*) AS views')->groupBy('type')->get();

        return $folded->concat($live)->groupBy('type')->map(fn ($rows) => (int) $rows->sum('views'))->sortDesc();
    }

    /** The pages whose views rose or fell most against the days before, as type, ref, now, before */
    public function movers(VisitPeriod $before, bool $rising, int $limit = 10): Collection
    {
        $change = 'SUM(IF(day >= ?, views, 0)) - SUM(IF(day < ?, views, 0))';
        $since = $this->period->since();

        return DB::table('page_view_daily')->whereBetween('day', [$before->since(), $this->period->until()])
            ->whereIn('type', array_keys(PageViews::TYPE_LABELS))->select('type', 'ref')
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

    /** Readers seen in the period, and how many of them had also been seen on an earlier day */
    public function readers(): array
    {
        $firsts = DB::table('page_views AS v')->whereIn('v.reader', $this->single()->whereNotNull('reader')->select('reader')->distinct())
            ->where('v.day', '<=', $this->period->until())
            ->select('v.reader')->selectRaw('MIN(v.day) AS first, MAX(v.day) AS last')->groupBy('v.reader');
        $row = DB::query()->fromSub($firsts, 'r')->selectRaw('COUNT(*) AS n, COALESCE(SUM(first < last), 0) AS back')->first();

        return ['all' => (int) $row->n, 'returning' => (int) $row->back];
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

    /** kind of page => its mean seconds in view and depth, for kinds with a few measured views */
    public function reading(): Collection
    {
        return $this->single()->whereNotNull('seconds')->select('type')
            ->selectRaw('COUNT(*) AS n, AVG(seconds) AS seconds, AVG(scroll) AS scroll')
            ->groupBy('type')->havingRaw('COUNT(*) >= 5')->orderByDesc('seconds')->get();
    }

    private function single(): \Illuminate\Database\Query\Builder
    {
        return DB::table('page_views')->whereBetween('day', [$this->period->since(), $this->period->until()]);
    }

    private function of(string $type): Collection
    {
        return $this->rows[$type] ?? collect();
    }

    private function clean(string $type): Collection
    {
        return $this->raw ? $this->of($type) : $this->of($type)->reject(fn ($row) => self::isCrawled($row->day));
    }
}
