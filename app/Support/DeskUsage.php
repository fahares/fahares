<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * How members use the «میز کار» (step 14.876), so that its tools can be made better: which of them a member saw,
 * opened, used and came back to, and where they gave up. A row of desk_events_daily is one member, one day, one kind
 * of thing and how many times; the record, the address and the text are not kept, and the panel's report
 * (Admin\DeskStatsController) shows counts only.
 *
 * The server notes what it does itself by the name of the route (RecordDeskUse); what never reaches it, such as a
 * drawer opened and closed again, the page sends to `desk.event` (the `desk-event` window event, x-quick-note).
 */
final class DeskUsage
{
    /** The mark of the desk's own question among the site's feedback (payload.section) */
    public const FEEDBACK_SECTION = 'میز کار';

    /** What a page may send: a note's drawer opened, or closed with a text not saved; a bookmark's or the queue's menu opened */
    public const CLIENT_EVENTS = ['open.note', 'leave.note', 'open.bookmark', 'open.reading'];

    /**
     * The desk's tools: the tab that shows each, the event of opening its box or menu (where it has one), the events
     * that count as using it, and the event of a use that failed.
     */
    public const TOOLS = [
        'bookmark' => ['label' => 'نشان', 'tab' => 'tab.bookmarks', 'open' => 'open.bookmark', 'use' => ['bookmark.add', 'bookmark.edit', 'bookmark.export']],
        'note' => ['label' => 'یادداشت', 'tab' => 'tab.notes', 'open' => 'open.note', 'use' => ['note.free', 'note.record', 'note.text', 'note.edit', 'note.export']],
        'reading' => ['label' => 'صف خواندن', 'tab' => 'tab.reading', 'open' => 'open.reading', 'use' => ['reading.add', 'reading.done']],
        'follow' => ['label' => 'دنبال کردن', 'tab' => 'tab.follows', 'open' => null, 'use' => ['follow.add', 'follow.seen']],
        'search' => ['label' => 'جست‌وجوی ذخیره‌شده', 'tab' => 'tab.follows', 'open' => null, 'use' => ['search.add', 'search.edit', 'search.seen']],
        'project' => ['label' => 'پروژه', 'tab' => 'tab.projects', 'open' => null, 'use' => ['project.add', 'project.edit', 'project.view', 'project.export', 'project.share']],
    ];

    /** Every single thing a member may do, for the report's list */
    public const EVENTS = [
        'bookmark.add' => 'گذاشتن نشان',
        'bookmark.edit' => 'وضعیت یا برچسب نشان',
        'bookmark.remove' => 'برداشتن نشان',
        'bookmark.export' => 'خروجی CSV نشان‌ها',
        'note.free' => 'یادداشت آزاد',
        'note.record' => 'یادداشت روی یک رکورد یا صفحه',
        'note.text' => 'یادداشت روی تکه‌ای از متن منبع',
        'note.edit' => 'ویرایش یا پیوند یادداشت',
        'note.remove' => 'حذف یادداشت',
        'note.export' => 'خروجی متنی یادداشت‌ها',
        'reading.add' => 'افزودن به صف خواندن',
        'reading.done' => '«خواندم» در صف',
        'reading.remove' => 'برداشتن از صف',
        'follow.add' => 'دنبال کردن رکورد',
        'follow.seen' => 'دیدن خبر یک دنبال‌شده',
        'follow.remove' => 'دنبال نکردن',
        'search.add' => 'ذخیرۀ جست‌وجو',
        'search.edit' => 'ویرایش جست‌وجوی ذخیره‌شده',
        'search.seen' => 'دیدن نتیجۀ تازۀ جست‌وجو',
        'search.remove' => 'حذف جست‌وجوی ذخیره‌شده',
        'project.add' => 'ساختن پروژه',
        'project.view' => 'باز کردن صفحۀ پروژه',
        'project.edit' => 'ویرایش یا چیدن پروژه',
        'project.export' => 'خروجی فهرست منابع',
        'project.share' => 'اشتراک یا انتشار پروژه',
        'project.remove' => 'حذف پروژه',
        'recent.clear' => 'پاک کردن بازدیدهای اخیر',
        'find' => 'جست‌وجو یا فیلتر در میز کار',
    ];

    public const TABS = [
        'notes' => 'یادداشت‌ها', 'bookmarks' => 'نشان‌ها', 'projects' => 'پروژه‌ها',
        'reading' => 'صف خواندن', 'follows' => 'دنبال‌شده‌ها', 'recent' => 'بازدیدهای اخیر',
    ];

    /** The routes whose event needs nothing but their name; `projects.choices` is not one, since a bookmark's menu asks for it by itself */
    private const ROUTES = [
        'desk.export' => 'bookmark.export',
        'desk.bookmarks.store' => 'bookmark.add',
        'desk.bookmarks.update' => 'bookmark.edit',
        'desk.bookmarks.destroy' => 'bookmark.remove',
        'desk.reading.following' => 'reading.add',
        'desk.reading.read' => 'reading.done',
        'desk.reading.destroy' => 'reading.remove',
        'desk.reading.clear' => 'reading.remove',
        'desk.searches.store' => 'search.add',
        'desk.searches.update' => 'search.edit',
        'desk.searches.seen' => 'search.seen',
        'desk.searches.destroy' => 'search.remove',
        'desk.follows.seen' => 'follow.seen',
        'desk.follows.destroy' => 'follow.remove',
        'desk.projects.store' => 'project.add',
        'desk.projects.show' => 'project.view',
        'desk.projects.update' => 'project.edit',
        'desk.projects.destroy' => 'project.remove',
        'desk.projects.add' => 'project.edit',
        'desk.projects.remove' => 'project.edit',
        'desk.projects.order' => 'project.edit',
        'desk.projects.share' => 'project.share',
        'desk.projects.bibliography' => 'project.export',
        'desk.recent.clear' => 'recent.clear',
        'desk.notes.export' => 'note.export',
        'desk.notes.update' => 'note.edit',
        'desk.notes.public' => 'note.edit',
        'desk.notes.link' => 'note.edit',
        'desk.notes.unlink' => 'note.edit',
        'desk.notes.reanchor' => 'note.edit',
        'desk.notes.destroy' => 'note.remove',
    ];

    /** Set by the desk's page on its request: whether the open tab had nothing to show */
    public const EMPTY = 'desk.empty';

    /**
     * The events of an answered request; a refused or failed one is «fail.» and the tool's name. Somebody else's or a
     * deleted item (404) and a lapsed sign-in (401) say nothing of the tool.
     *
     * @return string[]
     */
    public static function eventsOf(string $route, Request $request, Response $response): array
    {
        $event = match ($route) {
            'desk.notes.store' => $request->filled('anchor.quote') ? 'note.text' : ($request->filled('link.type') ? 'note.record' : 'note.free'),
            'desk.follows.toggle' => self::answer($response, 'on') === false ? 'follow.remove' : 'follow.add',
            'desk.reading.toggle' => self::answer($response, 'queued') === false ? 'reading.remove' : 'reading.add',
            default => self::ROUTES[$route] ?? null,
        };
        $status = $response->getStatusCode();
        if ($status >= 400) {
            return $event && ! in_array($status, [401, 404], true)
                && isset(self::TOOLS[$tool = strtok($event, '.')]) ? ["fail.$tool"] : [];
        }
        // a form sent back with its errors
        if ($status === 302 && ! $request->isMethod('GET') && $request->hasSession() && $request->session()->has('errors')) {
            return $event ? ['fail.' . strtok($event, '.')] : [];
        }
        if ($route !== 'desk') {
            return $event ? [$event] : [];
        }

        $tab = $request->attributes->get('desk.tab', 'notes');
        $empty = (bool) $request->attributes->get(self::EMPTY);
        $found = array_filter($request->only(['q', 'tag', 'type', 'project', 'status']), fn ($v) => is_string($v) && $v !== '');

        return $found ? array_merge(['find'], $empty ? ['find.none'] : []) : array_merge(["tab.$tab"], $empty ? ["empty.$tab"] : []);
    }

    private static function answer(Response $response, string $key): mixed
    {
        return json_decode((string) $response->getContent(), true)[$key] ?? null;
    }

    /** @param  string[]  $events */
    public static function count(User $user, array $events): void
    {
        if (! $events) {
            return;
        }
        try {
            $day = PageViews::today();
            DB::table('desk_events_daily')->upsert(
                array_map(fn ($event) => ['user_id' => $user->id, 'day' => $day, 'event' => $event, 'n' => 1], array_values(array_unique($events))),
                ['user_id', 'day', 'event'], ['n' => DB::raw('n + 1')]);
        } catch (\Throwable $e) {
            // the stats must never break the desk
            Log::warning('Desk use count failed: ' . $e->getMessage());
        }
    }

    public static function prune(): int
    {
        return DB::table('desk_events_daily')->where('day', '<', now(PageViews::TIMEZONE)->subDays(SiteMetrics::KEEP_DAYS)->toDateString())->delete();
    }
}
