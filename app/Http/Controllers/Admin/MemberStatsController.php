<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\PageViews;
use App\Support\SiteMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «اعضا و سلامت سایت» (step 14.535): how many members come back, how sign-ups turn into work, the day's account
 * events, the 404s with where their links were, and the slowest routes. Counts only: no member is named.
 */
class MemberStatsController extends Controller
{
    public const PERIODS = [7 => '۷ روز', 30 => '۳۰ روز', 90 => '۹۰ روز', 365 => 'یک سال'];

    public function index(Request $request)
    {
        $days = (int) $request->query('days', 30);
        if (! array_key_exists($days, self::PERIODS)) {
            $days = 30;
        }
        $tz = PageViews::TIMEZONE;
        $today = now($tz)->startOfDay();
        $since = $today->copy()->subDays($days - 1);
        $sinceDay = $since->toDateString();
        $tehranDay = fn ($time) => \Illuminate\Support\Carbon::parse($time, 'UTC')->setTimezone($tz)->toDateString();

        // Active members, by the last day each was seen and by the days they were seen
        $activeSince = fn (int $n) => DB::table('users')->where('last_active_at', '>=', $today->copy()->subDays($n - 1)->utc())->count();
        $activeDaily = DB::table('member_days')->where('day', '>=', $sinceDay)->selectRaw('day, COUNT(*) AS n')->groupBy('day')->pluck('n', 'day');
        $signups = DB::table('users')->where('created_at', '>=', $since->copy()->utc())->get(['id', 'created_at', 'email_verified_at']);
        $signupsDaily = $signups->countBy(fn ($u) => $tehranDay($u->created_at));
        $calendar = [];
        for ($d = $since->copy(); $d->lte($today); $d->addDay()) {
            $key = $d->toDateString();
            $calendar[] = ['day' => $d->copy(), 'active' => (int) ($activeDaily[$key] ?? 0), 'signups' => (int) ($signupsDaily[$key] ?? 0)];
        }
        $firstActivity = DB::table('member_days')->min('day');

        // From sign-up to work, by the week of sign-up: verified the address, came back on a later day, did something
        $ids = $signups->pluck('id');
        $acted = collect(['field_suggestions', 'scholarly_annotations', 'search_logs'])
            ->flatMap(fn ($table) => DB::table($table)->whereIn('user_id', $ids)->distinct()->pluck('user_id'))->unique()->flip();
        $returned = DB::table('member_days')->join('users', 'users.id', '=', 'member_days.user_id')->whereIn('users.id', $ids)
            ->select('member_days.user_id', 'member_days.day', 'users.created_at')->get()
            ->filter(fn ($r) => $r->day > $tehranDay($r->created_at))->pluck('user_id')->unique()->flip();
        $funnel = $signups->groupBy(fn ($u) => \Illuminate\Support\Carbon::parse($u->created_at, 'UTC')->setTimezone($tz)->startOfWeek(\Carbon\CarbonInterface::SATURDAY)->toDateString())
            ->sortKeysDesc()->map(fn ($week) => [
                'signups' => $week->count(),
                'verified' => $week->whereNotNull('email_verified_at')->count(),
                'returned' => $week->filter(fn ($u) => isset($returned[$u->id]))->count(),
                'acted' => $week->filter(fn ($u) => isset($acted[$u->id]))->count(),
            ]);

        $auth = DB::table('auth_events_daily')->where('day', '>=', $sinceDay)->get();
        $authTotals = $auth->groupBy('event')->map(fn ($rows) => ['n' => (int) $rows->sum('n'), 'max' => (int) $rows->max('n'),
            'maxDay' => $rows->sortByDesc('n')->first()->day]);

        $notFound = DB::table('not_found_daily')->where('day', '>=', $sinceDay)
            ->select('path')->selectRaw("SUM(hits) AS hits, MAX(day) AS last_day, GROUP_CONCAT(DISTINCT NULLIF(referrer, '') ORDER BY referrer SEPARATOR '، ') AS referrers")
            ->groupBy('path')->orderByDesc('hits')->limit(40)->get();
        $notFoundTotal = (int) DB::table('not_found_daily')->where('day', '>=', $sinceDay)->sum('hits');

        $routes = DB::table('route_timings_daily')->where('day', '>=', $sinceDay)->select('route')
            ->selectRaw('SUM(requests) AS requests, SUM(total_ms) / SUM(requests) AS avg_ms, MAX(max_ms) AS max_ms, SUM(over_1s) AS over_1s, SUM(over_3s) AS over_3s')
            ->groupBy('route')->havingRaw('SUM(requests) >= 5')->orderByDesc('avg_ms')->limit(30)->get();
        $requests = (int) DB::table('route_timings_daily')->where('day', '>=', $sinceDay)->sum('requests');
        $slow = (int) DB::table('route_timings_daily')->where('day', '>=', $sinceDay)->sum('over_1s');

        // The bot trap (step 14.789): the addresses that opened the link no reader sees, most hits first
        $trapped = DB::table('bot_trap_daily')->where('day', '>=', $sinceDay)->select('ip')
            ->selectRaw('SUM(hits) AS hits, MAX(country) AS country, MAX(user_agent) AS user_agent, MAX(banned) AS banned, MAX(last_at) AS last_at, COUNT(*) AS days')
            ->groupBy('ip')->orderByDesc('hits')->limit(40)->get();
        $trapDays = DB::table('bot_trap_daily')->where('day', '>=', $sinceDay)->select('day')
            ->selectRaw('COUNT(*) AS addresses, SUM(hits) AS hits, SUM(banned) AS banned')->groupBy('day')->orderByDesc('day')->get();

        return view('admin.member_stats.index', [
            'days' => $days,
            'members' => DB::table('users')->count(),
            'verified' => DB::table('users')->whereNotNull('email_verified_at')->count(),
            'active' => [1 => $activeSince(1), 7 => $activeSince(7), 30 => $activeSince(30)],
            'signups' => $signups->count(),
            'daily' => $calendar,
            'firstActivity' => $firstActivity,
            'funnel' => $funnel,
            'authTotals' => $authTotals,
            'notFound' => $notFound,
            'notFoundTotal' => $notFoundTotal,
            'routes' => $routes,
            'requests' => $requests,
            'slow' => $slow,
            'trapped' => $trapped,
            'trapDays' => $trapDays,
        ]);
    }
}
