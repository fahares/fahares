<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Bookmark;
use App\Models\FieldSuggestion;
use App\Support\DeskUsage;
use App\Support\PageViews;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «آمار میز کار» (step 14.876): how far members get with each of the desk's tools (seen, opened, used, used again),
 * where they give up, what they keep there and what they wrote about it. Counts only: no member is named and no
 * private note is read. The site's own staff are left out unless asked for, since on so small a number they would
 * be most of it.
 */
class DeskStatsController extends Controller
{
    public const PERIODS = MemberStatsController::PERIODS;

    private const STAFF = ['admin', 'editor'];

    /** Where the kept things of each tool are; what was deleted since is not in them */
    private const TABLES = ['bookmark' => 'bookmarks', 'note' => 'notes', 'reading' => 'reading_items', 'follow' => 'follows',
        'search' => 'saved_searches', 'project' => 'projects'];

    public function index(Request $request)
    {
        $days = (int) $request->query('days', 30);
        $days = array_key_exists($days, self::PERIODS) ? $days : 30;
        $staff = $request->boolean('staff');
        $since = now(PageViews::TIMEZONE)->startOfDay()->subDays($days - 1);
        $sinceDay = $since->toDateString();
        $members = fn ($query, string $column) => $staff ? $query
            : $query->whereNotIn($column, fn ($q) => $q->select('id')->from('users')->whereIn('role', self::STAFF));

        // one row per member and event: the times and the days
        $events = $members(DB::table('desk_events_daily')->where('day', '>=', $sinceDay), 'user_id')
            ->get(['user_id', 'day', 'event', 'n'])->groupBy('event');
        $of = fn (array $keys): Collection => collect($keys)->flatMap(fn ($key) => $events[$key] ?? []);
        $sum = fn (Collection $rows) => ['members' => $rows->pluck('user_id')->unique()->count(), 'times' => (int) $rows->sum('n')];

        $kept = [];
        foreach (self::TABLES as $tool => $table) {
            $kept[$tool] = $members(DB::table($table), 'user_id')->get(['user_id', 'created_at']);
        }

        $tools = $users = [];
        foreach (DeskUsage::TOOLS as $key => $tool) {
            $use = $of($tool['use']);
            $tools[$key] = [
                'label' => $tool['label'],
                'seen' => $sum($of([$tool['tab']])),
                'opened' => $tool['open'] ? $sum($of([$tool['open']])) : null,
                'used' => $sum($use),
                'again' => $use->groupBy('user_id')->filter(fn ($rows) => $rows->pluck('day')->unique()->count() > 1)->count(),
                'failed' => $sum($of(["fail.$key"])),
                'kept' => ['members' => $kept[$key]->pluck('user_id')->unique()->count(), 'n' => $kept[$key]->count()],
            ];
            foreach ($kept[$key]->where('created_at', '>=', $since->copy()->utc()->toDateTimeString())->concat($use)->pluck('user_id')->unique() as $id) {
                $users[$id] = ($users[$id] ?? 0) + 1;
            }
        }

        // what was made each week, from the desk's first day, long before the events
        $weekOf = fn ($time) => Carbon::parse($time, 'UTC')->setTimezone(PageViews::TIMEZONE)->startOfWeek(CarbonInterface::SATURDAY)->toDateString();
        $weeks = [];
        foreach ($kept as $tool => $rows) {
            foreach ($rows->groupBy(fn ($r) => $weekOf($r->created_at)) as $week => $made) {
                $weeks[$week][$tool] = ['n' => $made->count(), 'members' => $made->pluck('user_id')->unique()->count()];
            }
        }
        krsort($weeks);

        $marks = $members(DB::table('bookmarks'), 'user_id')->selectRaw('bookmarkable_type, page > 0 AS paged, COUNT(*) AS n')
            ->groupBy('bookmarkable_type', DB::raw('page > 0'))->get()
            ->map(fn ($r) => ['label' => Bookmark::TYPES[Bookmark::typeOf(new $r->bookmarkable_type, $r->paged ? 1 : 0)][1] ?? '؟', 'n' => (int) $r->n])
            ->sortByDesc('n')->values();
        $markTotal = max(1, $marks->sum('n'));

        $feedback = FieldSuggestion::where('kind', 'feedback')->where('payload->section', DeskUsage::FEEDBACK_SECTION);

        return view('admin.desk_stats.index', [
            'days' => $days,
            'staff' => $staff,
            'firstEvent' => DB::table('desk_events_daily')->min('day'),
            'active' => $members(DB::table('member_days')->where('day', '>=', $sinceDay), 'user_id')->distinct()->count('user_id'),
            'visited' => $of(array_map(fn ($tab) => "tab.$tab", array_keys(DeskUsage::TABS)))->pluck('user_id')->unique()->count(),
            'users' => count($users),
            'depth' => ['1' => count(array_filter($users, fn ($n) => $n === 1)), '2' => count(array_filter($users, fn ($n) => $n === 2)),
                '3' => count(array_filter($users, fn ($n) => $n > 2))],
            'tools' => $tools,
            'tabs' => collect(DeskUsage::TABS)->map(fn ($label, $tab) => ['label' => $label, 'seen' => $sum($of(["tab.$tab"])), 'empty' => $sum($of(["empty.$tab"]))]),
            'done' => collect(DeskUsage::EVENTS)->map(fn ($label, $event) => ['label' => $label] + $sum($of([$event])))->where('times', '>', 0)->sortByDesc('times'),
            'left' => $sum($of(['leave.note'])),
            'found' => $sum($of(['find'])),
            'notFound' => $sum($of(['find.none'])),
            'weeks' => array_slice($weeks, 0, 26, true),
            'marks' => $marks->map(fn ($m) => $m + ['share' => 100 * $m['n'] / $markTotal])->all(),
            'feedbackTotal' => (clone $feedback)->count(),
            'feedback' => $request->user()->can('suggestions.review') ? $feedback->latest('id')->limit(10)->get() : collect(),
        ]);
    }
}
