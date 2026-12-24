<?php

namespace App\Support;

use App\Http\Controllers\Admin\VisitStatsController;
use App\Notifications\SystemNotices;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Watches for a surge of crawlers and tells the admins (step 14.815), every five minutes. Two kinds are looked for:
 *
 * - in the visit stats: crawlers that run the pages and pass as readers, such as those that gave the compare page 9,500
 *   views «from Google» in five days of Dec 2026. Many guests on one page by one way in, nearly each another visitor,
 *   far above that page's own past week; or one network with many addresses;
 * - in the requests: a load that slows the site down, whoever sends it, as on 20 Dec 2026.
 *
 * It only tells: closing a network is left to a person, since a link shared in a large channel looks much the same.
 * The thresholds are in config/visits.php.
 */
final class SurgeWatch
{
    /** Looks for surges and tells of those not told lately; returns the lines told */
    public static function run(): array
    {
        $new = [];
        foreach (self::found() as $key => $line) {
            if (Cache::add('surge-told:' . sha1($key), true, now()->addHours((int) config('visits.surge.quiet_hours')))) {
                $new[] = $line;
            }
        }
        if ($new) {
            SystemNotices::surge(array_merge($new, self::context()));
        }

        return $new;
    }

    /** The surges of now: key => the line that tells of it */
    public static function found(): array
    {
        return self::pages() + self::networksFound() + self::load();
    }

    /** Guests' views of the last hour */
    private static function views()
    {
        return DB::table('page_views')->where('day', '>=', now(PageViews::TIMEZONE)->subDay()->toDateString())
            ->where('noted_at', '>=', now('UTC')->subHour())->where('is_member', false);
    }

    private static function pages(): array
    {
        $limits = config('visits.surge');
        // A record or source page alone is rarely opened twice: these are taken together by their kind
        $what = "IF(type = 'page', ref, '')";
        $groups = self::views()->where(fn ($q) => $q->whereNull('referrer')->orWhere('referrer', '<>', PageViews::SELF))
            ->select('type')->selectRaw("$what AS page, COALESCE(referrer, '') AS host, COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors")
            ->groupBy('type', 'page', 'host')->having('views', '>=', $limits['views'])->get();

        $found = [];
        foreach ($groups as $group) {
            if ($group->visitors < $limits['visitors_share'] * $group->views) {
                continue;
            }
            $today = now(PageViews::TIMEZONE);
            $week = DB::table('page_views')->whereBetween('day', [$today->copy()->subDays(7)->toDateString(), $today->copy()->subDay()->toDateString()])
                ->where('is_member', false)->where('type', $group->type)->whereRaw("$what = ?", [$group->page])
                ->whereRaw("COALESCE(referrer, '') = ?", [$group->host])->count();
            if ($group->views < $limits['views_times'] * $week / (7 * 24)) {
                continue;
            }
            $name = $group->type === 'page' ? '«' . (VisitStatsController::PAGE_LABELS[$group->page] ?? $group->page) . '»' : 'صفحه‌های «' . (PageViews::TYPE_LABELS[$group->type] ?? $group->type) . '»';
            $found["page|{$group->type}|{$group->page}|{$group->host}"] = $name . ': ' . Fa::num((int) $group->views) . ' بازدید مهمان در یک ساعت، تقریباً هر کدام از بازدیدکننده‌ای جدا، '
                . ($group->host === '' ? 'بی ارجاع‌دهنده' : 'با ارجاع ' . $group->host) . '؛ میانگین هفتۀ گذشته ' . Fa::num((int) round($week / (7 * 24))) . ' در ساعت.';
        }

        return $found;
    }

    private static function networksFound(): array
    {
        $limits = config('visits.surge');
        $found = [];
        $rows = PageViews::groupNetworks(self::views())->having('views', '>=', $limits['network_views'])
            ->having('ips', '>=', $limits['network_ips'])->orderByDesc('views')->limit(5)->get();
        foreach ($rows as $row) {
            $found["network|{$row->network}"] = "شبکۀ {$row->network}: " . Fa::num((int) $row->views) . ' بازدید مهمان از ' . Fa::num((int) $row->ips) . ' نشانی در یک ساعت.';
        }

        return $found;
    }

    private static function load(): array
    {
        $limits = config('visits.surge');
        $now = now('UTC');
        // The last two minutes are still being noted
        $last = DB::table('traffic_minutes')->whereBetween('minute', [$now->copy()->subMinutes(13), $now->copy()->subMinutes(3)])
            ->selectRaw('COUNT(*) AS minutes, SUM(requests) AS requests, SUM(very_slow) AS slow')->first();
        if ((int) $last->minutes < 5) {
            return [];
        }
        $rate = $last->requests / $last->minutes;
        $usual = (float) DB::table('traffic_minutes')->whereBetween('minute', [$now->copy()->subDay(), $now->copy()->subMinutes(14)])->avg('requests');
        $found = [];
        if ($usual > 0 && $rate >= $limits['requests'] && $rate >= $limits['requests_times'] * $usual) {
            $found['requests'] = 'بار سایت: ' . Fa::num((int) round($rate)) . ' درخواست در دقیقه؛ میانگین یک روز گذشته ' . Fa::num((int) round($usual)) . '.';
        }
        if ($last->slow >= $limits['slow'] && $last->slow >= $limits['slow_share'] * $last->requests) {
            $found['slow'] = 'کندی سایت: ' . Fa::num((int) round(100 * $last->slow / $last->requests)) . '٪ درخواست‌های ده دقیقۀ گذشته بیش از سه ثانیه طول کشیده‌اند.';
        }

        return $found;
    }

    /** Where the last hour's guests came from, to tell a crawler from a link that was shared */
    private static function context(): array
    {
        $lines = [];
        $countries = self::views()->whereNotNull('country')->select('country')->selectRaw('COUNT(*) AS views')->groupBy('country')->orderByDesc('views')->limit(4)->pluck('views', 'country');
        if ($countries->isNotEmpty()) {
            $lines[] = 'کشورهای مهمانان در این ساعت: ' . $countries->map(fn ($n, $code) => \Locale::getDisplayRegion('-' . $code, 'fa') . ' ' . Fa::num((int) $n))->implode('، ');
        }
        $networks = PageViews::groupNetworks(self::views())->orderByDesc('views')->limit(3)->get();
        if ($networks->isNotEmpty()) {
            $lines[] = 'پربازدیدترین شبکه‌ها: ' . $networks->map(fn ($n) => $n->network . ' (' . Fa::num((int) $n->views) . ')')->implode('، ');
        }
        $lines[] = 'پیوندی که در کانالی بزرگ گذاشته شده باشد هم چنین نشانه‌ای دارد؛ پیش از بستن شبکه‌ای، آمار بازدید را ببینید.';

        return $lines;
    }
}
