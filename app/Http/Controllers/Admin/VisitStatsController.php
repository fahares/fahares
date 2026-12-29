<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Post;
use App\Models\Source;
use App\Models\Subject;
use App\Models\Work;
use App\Support\DownloadClicks;
use App\Support\Fa;
use App\Support\GeoCountry;
use App\Support\Jalali;
use App\Support\PageViews;
use App\Support\Referrers;
use App\Support\SearchExport;
use App\Support\VisitFilter;
use App\Support\VisitPeriod;
use App\Support\VisitReport;
use App\Support\WorldMap;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «آمار بازدید» (backlog item 103; charts, tabs and comparison since step 14.838): the trend, the ways into the site,
 * the pages viewed, the readers and their visits. The counts come from App\Support\PageViews by way of VisitReport.
 */
class VisitStatsController extends Controller
{
    /** Other pages by their route name */
    public const PAGE_LABELS = [
        'compare' => 'مقایسۀ نسخه‌ها',
        'cite.show' => 'ارجاع آماده',
        'open-data' => 'دادۀ باز',
        'home' => 'صفحۀ خانه',
        'about' => 'درباره ما',
        'contact' => 'تماس با ما',
        'insights' => 'بینش‌ها',
        'insights.topic' => 'موضوع بینش‌ها',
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
        'notifications.settings' => 'تنظیم اعلان‌ها',
        'contributors.show' => 'صفحۀ مشارکت‌کننده',
        'contribute.show' => 'یک پرسش مشارکت',
        'guide.contribute' => 'راهنمای مشارکت',
        'account.complete' => 'تکمیل حساب',
        'verification.notice' => 'تأیید رایانامه',
        'password.request' => 'فراموشی گذرواژه',
        'password.reset' => 'گذرواژۀ تازه',
        'desk' => 'میز پژوهش',
        'desk.projects.show' => 'طرح پژوهشی',
        'my.messages' => 'پیام‌های من',
        'my.messages.show' => 'یک پیام',
        'lists.index' => 'فهرست‌های پژوهشگران',
        'list-stats' => 'آمار یک فهرست',
        'thanks' => 'سپاس‌گزاری',
        'sources.annotations' => 'تعلیقات یک منبع',
    ];

    /** The pages counted by their content too: route name => heading */
    private const DETAIL_LABELS = [
        'compare' => 'نسخه‌های مقایسه‌شده',
        'cite.show' => 'ارجاع‌های بازشده',
        'insights.topic' => 'موضوع‌های بینش‌ها',
    ];

    public const TABS = [
        'overview' => 'نمای کلی',
        'sources' => 'راه‌های ورود',
        'content' => 'محتوا',
        'audience' => 'مخاطبان',
        'behaviour' => 'رفتار و ربات‌ها',
        'paths' => 'مسیرها',
        'live' => 'هم‌اکنون',
    ];

    /** The week from its first day, as VisitReport::hours numbers it */
    public const WEEK = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];

    /** Minutes shown as «now», and those a view may still wait in the buffer (PageViews::flush) */
    private const LIVE_MINUTES = 30;

    private const LIVE_DELAY = 3;

    public function index(Request $request)
    {
        [$period, $raw, $filter, $firstDay] = $this->asked($request);
        $tab = $request->query('tab');
        $tab = is_string($tab) && isset(self::TABS[$tab]) ? $tab : 'overview';
        // One page has a report of its own, whatever the tab
        $tab = $filter->page ? 'page' : $tab;
        $report = new VisitReport($period, $raw, $filter);

        // The days that are over against as many before them, when views were counted then
        $whole = $period->whole();
        $before = $whole?->previous();
        if (! $before || ! $firstDay || $before->since() < $firstDay) {
            $before = null;
        }
        $now = $before ? new VisitReport($whole, $raw, $filter) : null;
        $past = $before ? new VisitReport($before, $raw, $filter) : null;
        // With a filter a crawled day is not estimated but left out, and then nothing can be compared
        if ($before && $filter->isActive() && ($now->estimatedDays() || $past->estimatedDays())) {
            $before = $now = $past = null;
        }
        // The shares and pages are compared only where no day of either side is an estimate
        $sharesCompare = $before && ! $now->estimatedDays() && ! $past->estimatedDays();
        [$sharesNow, $sharesPast] = $sharesCompare ? [$now, $past] : [null, null];

        return view('admin.visit_stats.index', [
            'period' => $period,
            'raw' => $raw,
            'tab' => $tab,
            'before' => $before,
            'estimatedDays' => $report->estimatedDays(),
            'crawledDays' => $filter->leavesCrawlersOut() ? [] : array_filter($period->days(), [VisitReport::class, 'isCrawled']),
            'filter' => $filter,
            'countries' => $this->countryOptions(),
            'query' => $period->query() + ($raw ? ['raw' => 1] : []) + $filter->query(),
            'lastAggregated' => PageViews::lastAggregated(),
        ] + match ($tab) {
            'sources' => $this->sources($request, $report, $sharesNow, $sharesPast),
            'content' => $this->content($request, $report, $sharesCompare ? $before : null, $whole),
            'audience' => $this->audience($report, $sharesNow, $sharesPast),
            'behaviour' => $this->behaviour($report),
            'paths' => ['paths' => $report->paths(), 'searching' => $report->searching()],
            'live' => $this->live($filter),
            'page' => $this->page($report, $now, $past),
            default => $this->overview($report, $now, $past, $sharesNow, $sharesPast),
        });
    }

    /** @return array{VisitPeriod, bool, VisitFilter, ?string} what is asked for, and the first day it can be told of */
    private function asked(Request $request): array
    {
        $filter = VisitFilter::fromRequest($request);
        $firstDay = DB::table($filter->isActive() ? 'page_views' : 'page_view_daily')->min('day');
        $firstDay = $firstDay ? Carbon::parse($firstDay)->toDateString() : null;

        return [VisitPeriod::fromRequest($request)->notBefore($firstDay), $request->boolean('raw'), $filter, $firstDay];
    }

    /** code => Persian name of the countries views came from, the most first */
    private function countryOptions(): array
    {
        return DB::table('page_view_daily')->where('type', '_country')->where('ref', '<>', '')->select('ref')->groupBy('ref')
            ->orderByRaw('SUM(views) DESC')->limit(60)->pluck('ref')->mapWithKeys(fn ($code) => [$code => self::country($code)])->all()
            + [VisitFilter::UNKNOWN => 'نامعلوم'];
    }

    /** The report of one page or record */
    private function page(VisitReport $report, ?VisitReport $now, ?VisitReport $past): array
    {
        [$type, $ref] = $report->filter->page;
        $daily = $report->daily();
        $totals = $report->totals();
        $entries = $report->entries();
        $visits = $report->visits();
        $was = $past?->totals();
        $is = $now?->totals();
        $percent = fn (string $key) => $was && $was[$key] > 0 ? ['percent' => 100 * ($is[$key] / $was[$key] - 1)] : null;
        $from = $this->groupBars($entries);
        $from[] = ['label' => 'از صفحه‌های خود سایت', 'n' => $entries['internal'], 'share' => 0, 'color' => 'inside', 'change' => null];
        $all = max(1, $entries['total'] + $entries['internal']);

        return [
            'subject' => $this->named(collect([(object) ['type' => $type, 'ref' => $ref]]))->first(),
            'downloads' => [$type, $ref] === ['page', DownloadClicks::PAGE] ? $this->downloads($report->period) : null,
            'tiles' => [
                ['label' => 'بازدید', 'value' => Fa::num($totals['views']), 'note' => 'از آغاز آمار: ' . Fa::num(PageViews::total($type, $ref)), 'change' => $percent('views'), 'line' => array_column($daily, 'views')],
                ['label' => 'بازدیدکنندۀ روزانه', 'value' => Fa::num($totals['visitorDays']), 'note' => 'جمع بازدیدکنندۀ هر روز', 'change' => $percent('visitorDays'), 'line' => array_column($daily, 'visitors')],
                ['label' => 'زمان خواندن', 'value' => $visits['pageSeconds'] ? self::duration($visits['pageSeconds']) : '—', 'note' => 'میانگین؛ ثبت از ۵ دی ۱۴۰۵', 'change' => null, 'line' => []],
                ['label' => 'ژرفای خواندن', 'value' => $visits['pageSeconds'] ? Fa::digits((int) round($visits['scroll'])) . '٪' : '—', 'note' => 'میانگین بخشی از صفحه که دیده شده', 'change' => null, 'line' => []],
            ],
            'trend' => $this->chart('trend', $report, [
                ['name' => 'بازدید', 'data' => array_column($daily, 'views'), 'color' => 0, 'area' => true],
                ['name' => 'بازدیدکننده', 'data' => array_column($daily, 'visitors'), 'color' => 1],
            ]),
            'fromBars' => array_map(fn ($bar) => ['share' => 100 * $bar['n'] / $all, 'color' => $bar['color'] === 'inside' ? null : $bar['color']] + $bar, $from),
            'pagesBefore' => $this->named($report->beside('from', 10)),
            'pagesAfter' => $this->named($report->beside('to', 10)),
            'siteBars' => $this->bars($entries['sites'], array_sum($entries['sites']), 15),
            'countryBars' => $this->bars($this->countryViews($report->breakdown('_country')), $report->whole(), 12),
            'deviceBars' => $this->bars($report->breakdown('_device')->mapWithKeys(fn ($n, $ref) => [VisitFilter::DEVICES[$ref] => $n])->all(), $report->whole(), 2),
            'memberBars' => $this->bars($report->breakdown('_member')->mapWithKeys(fn ($n, $ref) => [VisitFilter::MEMBERS[$ref] => $n])->all(), $report->whole(), 2),
        ];
    }

    /** The last half hour, as far as the views have been loaded */
    private function live(VisitFilter $filter): array
    {
        $end = now('UTC')->startOfMinute()->subMinutes(self::LIVE_DELAY);
        $start = $end->copy()->subMinutes(self::LIVE_MINUTES - 1);
        $since = $start->copy()->setTimezone(PageViews::TIMEZONE)->toDateString();
        $views = $filter->apply(DB::table('page_views')->whereBetween('day', [$since, PageViews::today()])->whereBetween('noted_at', [$start, $end]), $since, PageViews::today())
            ->get(['type', 'ref', 'visitor', 'referrer', 'country', 'is_mobile', 'noted_at']);

        $byMinute = $views->countBy(fn ($view) => substr($view->noted_at, 0, 16));
        $labels = $data = [];
        for ($at = $start->copy(); $at->lte($end); $at->addMinute()) {
            $labels[] = Fa::digits($at->copy()->setTimezone(PageViews::TIMEZONE)->format('H:i'));
            $data[] = $byMinute[$at->format('Y-m-d H:i')] ?? 0;
        }
        $pages = $views->groupBy(fn ($view) => "{$view->type}|{$view->ref}")
            ->map(fn ($group) => (object) ['type' => $group[0]->type, 'ref' => $group[0]->ref, 'views' => $group->count()])->sortByDesc('views')->take(20)->values();
        $ways = $views->countBy(fn ($view) => Referrers::group((string) $view->referrer));

        return [
            'liveViews' => $views->count(),
            'liveVisitors' => $views->unique('visitor')->count(),
            'liveChart' => ['kind' => 'stack', 'days' => array_map(fn ($label) => "ساعت $label", $labels), 'ticks' => $labels, 'marks' => [], 'bands' => [],
                'series' => [['name' => 'بازدید', 'data' => $data, 'color' => 0]]],
            'livePages' => $this->named($pages),
            'liveCountries' => $this->bars($this->countryViews($views->countBy(fn ($view) => (string) $view->country)), $views->count(), 10),
            'liveWays' => $this->bars(collect(Referrers::GROUPS)->mapWithKeys(fn ($label, $key) => [$label => $ways[$key] ?? 0])->sortDesc()->all(), $ways->only(array_keys(Referrers::GROUPS))->sum(), 5),
        ];
    }

    /** All the tables of a period and filter as one workbook */
    public function export(Request $request)
    {
        [$period, $raw, $filter] = $this->asked($request);
        $report = new VisitReport($period, $raw, $filter);
        $yes = fn (bool $is) => $is ? 'بله' : '';
        $days = $period->days();
        $pairs = fn (iterable $counts) => collect($counts)->map(fn ($n, $label) => [(string) $label, $n])->values()->all();
        $names = VisitFilter::DEVICES + VisitFilter::MEMBERS;

        $about = [['از', Jalali::format($period->from)], ['تا', Jalali::format($period->to)]];
        foreach ($this->filterLabels($filter) as $label => $value) {
            $about[] = [$label, $value];
        }
        if ($report->estimatedDays()) {
            $about[] = ['روزهای آلوده به ربات', $filter->isActive() ? 'کنار گذاشته شده‌اند' : 'شمار کل برآورد است؛ سهم‌ها و فهرست صفحه‌ها فقط از روزهای دیگرند'];
        }

        $ways = $report->entriesDaily();
        $pages = [];
        foreach (array_keys(PageViews::TYPE_LABELS) as $type) {
            $items = $report->top($type, 500);
            $labels = $this->labels($type, $items->keys());
            foreach ($items as $ref => $n) {
                $pages[] = [PageViews::TYPE_LABELS[$type], $labels[$ref]['label'] ?? (string) $ref, $labels[$ref]['url'] ?? '', $n->views, $n->visitors];
            }
        }
        $hours = [];
        foreach ($report->hours() as $d => $row) {
            $hours[] = [self::WEEK[$d], ...$row];
        }

        $steps = [];
        foreach ($report->paths() as $type => $next) {
            foreach ($next as $to => $n) {
                $steps[] = [PageViews::TYPE_LABELS[$type] ?? $type, $to === '' ? 'پایان نشست' : (PageViews::TYPE_LABELS[$to] ?? $to), $n];
            }
        }

        $sheets = [
            'گزارش' => [['مورد', 'مقدار'], $about],
            'روزها' => [['روز', 'میلادی', 'بازدید', 'بازدیدکننده', 'برآورد'], collect($report->daily())
                ->map(fn ($n, $day) => [Jalali::format(Carbon::parse($day)), $day, $n['views'], $n['visitors'], $yes($n['estimated'])])->values()->all()],
            'راه‌های ورود' => [['روز', ...array_values(Referrers::GROUPS)], array_map(fn ($i) => [Jalali::format(Carbon::parse($days[$i])), ...array_values(array_map(fn ($line) => $line[$i], $ways))], array_keys($days))],
            'سایت‌های ارجاع‌دهنده' => [['سایت', 'ورود'], $pairs($report->entries()['sites'])],
            'صفحه‌های فرود' => [['گونه', 'صفحه', 'نشانی', 'ورود از بیرون', 'از کجا'], $this->named($report->landing(500))->map(fn ($page) => [PageViews::TYPE_LABELS[$page->type] ?? $page->type, $page->label, $page->url ?? '', $page->views,
                collect($page->groups)->map(fn ($n, $g) => (Referrers::GROUPS[$g] ?? $g) . ' ' . $n)->implode('، ')])->all()],
            'صفحه‌ها' => [['گونه', 'صفحه', 'نشانی', 'بازدید', 'بازدیدکنندۀ روزانه'], $pages],
            'کشورها' => [['کشور', 'بازدید'], $pairs($report->breakdown('_country')->mapWithKeys(fn ($n, $code) => [self::country((string) $code) => $n]))],
            'دستگاه و کاربر' => [['مورد', 'بازدید'], $pairs($report->breakdown('_device')->union($report->breakdown('_member'))->mapWithKeys(fn ($n, $ref) => [$names[$ref] => $n])
                ->union($report->breakdown('_locale')->mapWithKeys(fn ($n, $code) => ['زبان: ' . config("locales.supported.$code.name", $code) => $n])))],
            'مرورگر و سیستم‌عامل' => [['مورد', 'بازدید'], $pairs($report->facts('browser')->union($report->facts('os')))],
            'مسیرها' => [['از', 'به', 'بار'], $steps],
            'ساعت دستگاه' => [['کشور ساعت دستگاه', 'کشور IP', 'بازدید'], $report->clocks()->map(fn ($row) => [self::country($row->clock), self::country($row->country), $row->views])->all()],
            'ساعت‌ها' => [['روز هفته', ...range(0, 23)], $hours],
        ];

        return response()->streamDownload(fn () => SearchExport::writeSheets($sheets, 'php://output'), "visits-{$period->since()}-{$period->until()}.xlsx",
            ['Content-Type' => SearchExport::contentType('xlsx')]);
    }

    /** The filter in words: what is filtered => its value */
    private function filterLabels(VisitFilter $filter): array
    {
        return array_filter([
            'کشور' => $filter->country ? ($filter->country === VisitFilter::UNKNOWN ? 'نامعلوم' : self::country($filter->country)) : null,
            'دستگاه' => $filter->device ? VisitFilter::DEVICES[$filter->device] : null,
            'راه ورود' => $filter->source ? Referrers::GROUPS[$filter->source] : null,
            'زبان صفحه' => $filter->locale ? config("locales.supported.{$filter->locale}.name", $filter->locale) : null,
            'کاربر' => $filter->member ? VisitFilter::MEMBERS[$filter->member] : null,
            'صفحه' => $filter->page ? $this->named(collect([(object) ['type' => $filter->page[0], 'ref' => $filter->page[1]]]))->first()->label : null,
        ]);
    }

    /** «۱ دقیقه و ۵ ثانیه» */
    public static function duration(float $seconds): string
    {
        $seconds = (int) round($seconds);

        return $seconds >= 60 ? Fa::digits(intdiv($seconds, 60)) . ' دقیقه' . ($seconds % 60 ? ' و ' . Fa::digits($seconds % 60) . ' ثانیه' : '') : Fa::digits($seconds) . ' ثانیه';
    }

    private function overview(VisitReport $report, ?VisitReport $now, ?VisitReport $past, ?VisitReport $sharesNow, ?VisitReport $sharesPast): array
    {
        $daily = $report->daily();
        $totals = $report->totals();
        $entries = $report->entries();
        $whole = $report->whole();
        $was = $past?->totals();
        $is = $now?->totals();
        $share = fn (?VisitReport $r, string $type, string $ref) => $r && $r->whole() ? 100 * ($r->breakdown($type)[$ref] ?? 0) / $r->whole() : null;
        $google = fn (?VisitReport $r) => $r && ($e = $r->entries())['total'] ? 100 * $e['groups']['google'] / $e['total'] : null;
        $points = fn (?float $a, ?float $b) => $a === null || $b === null ? null : ['points' => $a - $b];
        $percent = fn (string $key) => $was && $was[$key] > 0 ? ['percent' => 100 * ($is[$key] / $was[$key] - 1)] : null;
        $perReader = fn (?array $t) => $t && $t['visitorDays'] ? $t['views'] / $t['visitorDays'] : null;

        $previous = $past ? array_column($past->daily(), 'views') : [];

        return [
            'views' => $totals['views'],
            'tiles' => [
                ['label' => 'بازدید صفحه', 'value' => Fa::num($totals['views']), 'note' => 'میانگین ' . Fa::num((int) round($totals['views'] / max(1, $totals['days']))) . ' در روز',
                    'change' => $percent('views'), 'line' => array_column($daily, 'views')],
                ['label' => 'بازدیدکننده در روز', 'value' => self::decimal($totals['visitors']), 'note' => 'میانگین؛ بیشترین ' . Fa::num($totals['busiest']) . ' در یک روز',
                    'change' => $percent('visitors'), 'line' => array_column($daily, 'visitors')],
                ['label' => 'صفحه برای هر بازدیدکننده', 'value' => self::decimal($perReader($totals) ?? 0), 'note' => 'در یک روز',
                    'change' => $was && $perReader($was) ? ['percent' => 100 * ($perReader($is) / $perReader($was) - 1)] : null, 'line' => []],
                ['label' => 'ورود از Google', 'value' => self::share($entries['groups']['google'], $entries['total']), 'note' => Fa::num($entries['groups']['google']) . ' ورود',
                    'change' => $points($google($sharesNow), $google($sharesPast)), 'line' => $report->entriesDaily()['google']],
                ['label' => 'موبایل', 'value' => self::share($report->breakdown('_device')['mobile'] ?? 0, $whole), 'note' => Fa::num($report->breakdown('_device')['mobile'] ?? 0) . ' بازدید',
                    'change' => $points($share($sharesNow, '_device', 'mobile'), $share($sharesPast, '_device', 'mobile')), 'line' => $report->line('_device', 'mobile')],
                ['label' => 'کاربران واردشده', 'value' => self::share($report->breakdown('_member')['member'] ?? 0, $whole), 'note' => Fa::num($report->breakdown('_member')['member'] ?? 0) . ' بازدید؛ بقیه مهمان',
                    'change' => $points($share($sharesNow, '_member', 'member'), $share($sharesPast, '_member', 'member')), 'line' => $report->line('_member', 'member')],
            ],
            'daily' => $daily,
            'trend' => $this->chart('trend', $report, [
                ['name' => 'بازدید صفحه', 'data' => array_column($daily, 'views'), 'color' => 0, 'area' => true],
                ['name' => 'بازدیدکننده', 'data' => array_column($daily, 'visitors'), 'color' => 1],
                ...($previous ? [['name' => 'بازدید در دورۀ پیش', 'data' => $previous, 'color' => 'muted', 'dashed' => true]] : []),
            ]),
            'entryBars' => $this->groupBars($entries),
            'countryBars' => $this->bars($this->countryViews($report->breakdown('_country')), $whole, 6),
            'pages' => $this->topPages($report, 8),
            'landing' => $this->named($report->landing(8)),
        ];
    }

    private function sources(Request $request, VisitReport $report, ?VisitReport $now, ?VisitReport $past): array
    {
        $entries = $report->entries();
        $group = $request->query('group');
        $group = is_string($group) && isset(Referrers::GROUPS[$group]) && $group !== 'direct' ? $group : null;
        $color = 0;
        $series = [];
        foreach ($report->entriesDaily() as $key => $line) {
            $series[] = ['name' => Referrers::GROUPS[$key], 'data' => $line, 'color' => $color++];
        }

        return [
            'entries' => $entries,
            'entriesChart' => $this->chart('stack', $report, $series),
            'entryBars' => $this->groupBars($entries, $now?->entries(), $past?->entries()),
            'siteBars' => $this->bars($entries['sites'], array_sum($entries['sites']), 25),
            'campaigns' => $report->facts('campaign', 25)->mapWithKeys(fn ($n, $key) => [implode(' / ', array_filter(explode('|', $key))) => $n])->all(),
            'group' => $group,
            'landing' => $this->named($report->landing(40, $group)),
        ];
    }

    private function content(Request $request, VisitReport $report, ?VisitPeriod $before, ?VisitPeriod $whole): array
    {
        $kind = $request->query('kind');
        $kind = is_string($kind) && isset(PageViews::TYPE_LABELS[$kind]) ? $kind : null;
        $kinds = $report->kinds();

        $top = $details = [];
        foreach ($kind ? [$kind] : array_keys(PageViews::TYPE_LABELS) as $type) {
            $items = $report->top($type, $kind ? 100 : 10);
            if ($items->isNotEmpty()) {
                $top[$type] = $this->withLabels($items, $this->labels($type, $items->keys()));
            }
        }
        // What the pages of many contents showed (step 14.813), by page
        foreach ($kind === null || $kind === 'page' ? self::DETAIL_LABELS : [] as $page => $label) {
            $items = $report->topDetails($page, 10);
            if ($items->isNotEmpty()) {
                $details[$label] = $this->withLabels($items, $this->detailLabels($page, $items->keys()));
            }
        }
        $movers = [];
        if ($before && ! $kind) {
            $compared = new VisitReport($whole, false, $report->filter);
            $movers = ['رو به رشد' => $this->named($compared->movers($before, true)), 'رو به افت' => $this->named($compared->movers($before, false))];
        }

        return [
            'kind' => $kind,
            'kinds' => $kinds,
            'kindBars' => $this->bars($kinds->mapWithKeys(fn ($n, $type) => [PageViews::TYPE_LABELS[$type] => $n])->all(), $kinds->sum(), 12),
            'movers' => array_filter($movers, fn ($pages) => $pages->isNotEmpty()),
            'top' => $top,
            'details' => $details,
            'downloads' => $kind === null || $kind === 'page' ? $this->downloads($report->period) : null,
        ];
    }

    /** The clicks on the open data's download links (step 14.903); the filters of the views do not reach them */
    private function downloads(VisitPeriod $period): array
    {
        $clicks = DownloadClicks::report($period);

        return [
            'files' => $clicks['files'],
            'people' => $clicks['people'],
            'itemBars' => $this->bars($clicks['items'], array_sum($clicks['items']), 10),
            'countryBars' => $this->bars($this->countryViews($clicks['countries']), $clicks['countries']->sum(), 10),
        ];
    }

    private function audience(VisitReport $report, ?VisitReport $now, ?VisitReport $past): array
    {
        $whole = $report->whole();
        $names = ['mobile' => 'موبایل', 'desktop' => 'دسکتاپ', 'member' => 'کاربر واردشده', 'guest' => 'مهمان'];
        $named = fn (string $type) => $report->breakdown($type)->mapWithKeys(fn ($n, $ref) => [$names[$ref] ?? $ref => $n])->all();
        $change = function (string $type) use ($now, $past, $names) {
            if (! $now || ! $now->whole() || ! $past->whole()) {
                return [];
            }
            $a = $now->breakdown($type);
            $b = $past->breakdown($type);
            $label = fn ($ref) => $type === '_country' ? self::country((string) $ref) : ($names[$ref] ?? $ref);

            return $a->mapWithKeys(fn ($n, $ref) => [$label($ref) => ['points' => 100 * $n / $now->whole() - 100 * ($b[$ref] ?? 0) / $past->whole()]])->all();
        };
        $facts = fn (string $column) => ($found = $report->facts($column))->isEmpty() ? [] : $this->bars($found->all(), $found->sum(), 12);

        $countries = $report->breakdown('_country')->filter();
        [$mapped, $unmapped] = $countries->partition(fn ($n, $code) => WorldMap::has((string) $code));
        $unknown = (int) ($countries[''] ?? 0);

        // Views from abroad by their address, and those of them whose device keeps Iran's time: most likely a VPN
        $clocks = $report->clocks();
        $abroad = $clocks->filter(fn ($row) => $row->country !== '' && $row->country !== 'IR');
        $iranian = $abroad->where('clock', 'IR');

        return [
            'clocks' => ['known' => $clocks->sum('views'), 'abroad' => $abroad->sum('views'), 'iranian' => $iranian->sum('views'),
                'byAddress' => $clocks->where('country', 'IR')->sum('views'), 'byClock' => $clocks->where('clock', 'IR')->sum('views')],
            'vpnBars' => $this->bars($iranian->mapWithKeys(fn ($row) => [self::country($row->country) => $row->views])->all(), $iranian->sum('views'), 8),
            'mapViews' => $mapped->map(fn ($n, $code) => ['label' => self::country((string) $code), 'n' => (int) $n])->all(),
            'mapNote' => implode(' ', array_filter([
                $unknown ? Fa::num($unknown) . ' بازدید کشور نامعلوم دارند.' : null,
                $unmapped->sum() - $unknown ? Fa::num($unmapped->sum() - $unknown) . ' بازدید از جایی است که در نقشه نیست.' : null,
            ])),
            'countryBars' => $this->bars($this->countryViews($report->breakdown('_country')), $whole, 20, $change('_country')),
            'geoipVersion' => GeoCountry::available() ? (GeoCountry::version() ?? '') : null,
            'deviceBars' => $this->bars($named('_device'), $whole, 5, $change('_device')),
            'memberBars' => $this->bars($named('_member'), $whole, 5, $change('_member')),
            'localeBars' => $this->bars($this->localeViews($report->breakdown('_locale')), $whole, 10),
            'browserBars' => $facts('browser'),
            'osBars' => $facts('os'),
            'readers' => $report->readers(),
            'hours' => $report->hours(),
        ];
    }

    private function behaviour(VisitReport $report): array
    {
        return [
            'visits' => $report->visits(),
            'reading' => $report->reading(),
            'networks' => $report->networks(30)
                ->each(fn ($n) => $n->country = self::country((string) $n->country)),
        ];
    }

    /** What resources/js/visit-charts.js draws: the days, the lines, the estimated days and what happened when */
    private function chart(string $kind, VisitReport $report, array $series): array
    {
        $days = $report->period->days();
        $marks = [];
        foreach ((array) config('visits.events') as $day => $label) {
            if (($at = array_search($day, $days, true)) !== false) {
                $marks[] = ['at' => $at, 'label' => $label];
            }
        }
        // Runs of estimated days, as [first, last]
        $bands = [];
        foreach (array_keys(array_intersect($days, $report->estimatedDays())) as $at) {
            if ($bands && end($bands)[1] === $at - 1) {
                $bands[array_key_last($bands)][1] = $at;
            } else {
                $bands[] = [$at, $at];
            }
        }

        return [
            'kind' => $kind,
            'days' => array_map(fn ($day) => Jalali::format(Carbon::parse($day), 'EEEE d MMMM'), $days),
            'ticks' => array_map(fn ($day) => Jalali::format(Carbon::parse($day), 'd MMM'), $days),
            'series' => $series,
            'marks' => $marks,
            'bands' => $bands,
        ];
    }

    /** Rows for the bar list: label, n, share in percent, change. What is over $limit is dropped */
    private function bars(array $counts, int|float $whole, int $limit, array $changes = []): array
    {
        $bars = [];
        foreach (array_slice(array_filter($counts), 0, $limit, true) as $label => $n) {
            $bars[] = ['label' => (string) $label, 'n' => $n, 'share' => $whole ? 100 * $n / $whole : 0, 'change' => $changes[$label] ?? null];
        }

        return $bars;
    }

    /** The ways in, each with the colour it has in the chart */
    private function groupBars(array $entries, ?array $now = null, ?array $past = null): array
    {
        $bars = [];
        $color = 0;
        foreach (Referrers::GROUPS as $key => $label) {
            $bars[] = ['label' => $label, 'n' => $entries['groups'][$key], 'share' => $entries['total'] ? 100 * $entries['groups'][$key] / $entries['total'] : 0, 'color' => $color++,
                'change' => ! empty($past['groups'][$key]) ? ['percent' => 100 * ($now['groups'][$key] / $past['groups'][$key] - 1)] : null];
        }

        return $bars;
    }

    /** The most viewed records and pages of all kinds */
    private function topPages(VisitReport $report, int $limit): Collection
    {
        $pages = collect(array_keys(PageViews::TYPE_LABELS))->flatMap(fn ($type) => $report->top($type, $limit)
            ->map(fn ($n, $ref) => (object) ['type' => $type, 'ref' => (string) $ref, 'views' => $n->views])->values());

        return $this->named($pages->sortByDesc('views')->take($limit)->values());
    }

    /** Adds the label and address of the record or page each row (type, ref) stands for */
    private function named(Collection $rows): Collection
    {
        foreach ($rows->groupBy('type') as $type => $group) {
            $labels = $this->labels($type, $group->pluck('ref'));
            foreach ($group as $row) {
                $row->label = $labels[$row->ref]['label'] ?? $row->ref;
                $row->url = $labels[$row->ref]['url'] ?? null;
            }
        }

        return $rows;
    }

    private function withLabels(Collection $items, array $labels): Collection
    {
        return $items->map(fn ($n, $ref) => (object) (['views' => $n->views, 'visitors' => $n->visitors] + ($labels[$ref] ?? ['label' => $ref, 'url' => null]) + ['ref' => (string) $ref]));
    }

    private static function share(int|float $part, int|float $whole): string
    {
        return $whole ? Fa::digits((int) round(100 * $part / $whole)) . '٪' : '—';
    }

    private static function decimal(float $n): string
    {
        return $n < 10 ? Fa::digits(str_replace('.', '٫', (string) round($n, 1))) : Fa::num((int) round($n));
    }

    private static function country(string $code): string
    {
        if ($code === '') {
            return 'نامعلوم';
        }
        $name = \Locale::getDisplayRegion('-' . $code, 'fa');

        return $name !== '' ? $name : $code;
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
            $named[self::country((string) $code)] = $n;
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
