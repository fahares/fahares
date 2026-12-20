@extends('layouts.admin')

@section('title', 'اعضا و سلامت سایت')
@section('page_title', 'اعضا و سلامت سایت')

@section('content')
@php
    use App\Http\Controllers\Admin\MemberStatsController as Stats;
    use App\Support\Fa;
    use App\Support\SiteMetrics;

    $periods = [];
    foreach (Stats::PERIODS as $d => $label) {
        $periods[] = ['label' => $label, 'url' => route('admin.member-stats.index', ['days' => $d]), 'active' => $days === $d];
    }
    $pct = fn ($part, $whole) => $whole ? Fa::digits(round(100 * $part / $whole)) . '٪' : '—';
    $maxDay = max(1, ...array_map(fn ($d) => max($d['active'], $d['signups']), $daily));
    $tiles = [
        ['اعضا', Fa::num($members), $pct($verified, $members) . ' با ایمیل تأییدشده'],
        ['فعال امروز', Fa::num($active[1]), 'عضوی که امروز دست‌کم یک صفحه باز کرد'],
        ['فعال در ۷ روز', Fa::num($active[7]), $pct($active[7], $members) . ' از اعضا'],
        ['فعال در ۳۰ روز', Fa::num($active[30]), $pct($active[30], $members) . ' از اعضا'],
        ['ثبت‌نام در این بازه', Fa::num($signups), 'میانگین ' . Fa::digits(str_replace('.', '٫', (string) round($signups / count($daily), 1))) . ' در روز'],
    ];
@endphp

<x-admin.tabs :options="$periods" />

<div class="space-y-6 text-[13px]">
    <x-admin.notice>
        فقط شمار ثبت می‌شود: روزهایی که هر عضو فعال بوده، بی آن‌که صفحه‌هایی که دیده نگه داشته شود؛ شمار روزانۀ ورود و خروج بی نام؛ و نشانی صفحه‌های ۴۰۴ و زمان پاسخ هر مسیر، بی IP.
        @if($firstActivity)
            فعالیت اعضا از @jdate(\Illuminate\Support\Carbon::parse($firstActivity), 'date') ثبت می‌شود؛ «بازگشت» پیش از آن دیده نمی‌شود.
        @endif
        روزها به وقت تهران‌اند.
        <a href="{{ route('admin.visit-stats.index', ['days' => $days]) }}" class="font-bold text-cinnabar hover:underline">آمار بازدید</a>
    </x-admin.notice>

    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
        @foreach($tiles as [$label, $value, $note])
            <x-ui.card class="!p-4">
                <div class="text-xs text-muted">{{ $label }}</div>
                <div class="text-2xl font-bold text-ink tabular-nums mt-1">{{ $value }}</div>
                <div class="text-[11px] text-muted mt-1">{{ $note }}</div>
            </x-ui.card>
        @endforeach
    </div>

    <x-ui.card class="space-y-3">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="rubric text-base">اعضای فعال و ثبت‌نام در هر روز</h2>
            <div class="flex items-center gap-3 text-[11px] text-muted">
                <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-cinnabar"></span> عضو فعال</span>
                <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-ink/30"></span> ثبت‌نام</span>
            </div>
        </div>
        <div class="flex items-end gap-[2px] h-32 border-b border-line-strong" role="img" aria-label="اعضای فعال و ثبت‌نام در هر روز">
            @foreach($daily as $d)
                <div class="flex-1 min-w-[1px] h-full flex items-end gap-px" title="@jdate($d['day'], 'date'): {{ Fa::num($d['active']) }} عضو فعال، {{ Fa::num($d['signups']) }} ثبت‌نام">
                    <div class="flex-1 rounded-t-[3px] bg-cinnabar" style="height: {{ $d['active'] ? max(2, round(100 * $d['active'] / $maxDay)) : 0 }}%"></div>
                    <div class="flex-1 rounded-t-[3px] bg-ink/30" style="height: {{ $d['signups'] ? max(2, round(100 * $d['signups'] / $maxDay)) : 0 }}%"></div>
                </div>
            @endforeach
        </div>
        <div class="flex justify-between text-[11px] text-muted tabular-nums">
            <span>@jdate($daily[0]['day'], 'date')</span>
            <span>@jdate(end($daily)['day'], 'date')</span>
        </div>
    </x-ui.card>

    <section class="space-y-2" data-funnel>
        <h2 class="rubric text-base">از ثبت‌نام تا کار</h2>
        <p class="text-[11px] text-muted">هر هفته (از شنبه) با اعضایی که در آن ثبت‌نام کردند: چند نفر ایمیل را تأیید کردند، چند نفر روز دیگری برگشتند، و چند نفر کاری کردند (پیشنهاد اصلاح، یادداشت پژوهشی، یا جست‌وجویی که با حسابشان نگه داشته شده).</p>
        <x-admin.table :is-empty="$funnel->isEmpty()" empty="در این بازه ثبت‌نامی نبوده است.">
            <x-slot:head>
                <x-admin.th>هفته</x-admin.th>
                <x-admin.th>ثبت‌نام</x-admin.th>
                <x-admin.th>تأیید ایمیل</x-admin.th>
                <x-admin.th>بازگشت</x-admin.th>
                <x-admin.th>کار</x-admin.th>
            </x-slot:head>
            @foreach($funnel as $week => $f)
                <x-admin.row>
                    <x-admin.cell main>@jdate(\Illuminate\Support\Carbon::parse($week), 'date')</x-admin.cell>
                    <x-admin.cell label="ثبت‌نام" class="tabular-nums">{{ Fa::num($f['signups']) }}</x-admin.cell>
                    @foreach(['verified' => 'تأیید ایمیل', 'returned' => 'بازگشت', 'acted' => 'کار'] as $key => $label)
                        <x-admin.cell :label="$label" class="tabular-nums">{{ Fa::num($f[$key]) }} <span class="text-[11px] text-muted">({{ $pct($f[$key], $f['signups']) }})</span></x-admin.cell>
                    @endforeach
                </x-admin.row>
            @endforeach
        </x-admin.table>
    </section>

    <section class="space-y-2" data-auth-events>
        <h2 class="rubric text-base">ورود و حساب‌ها</h2>
        <p class="text-[11px] text-muted">شمار رویدادها در این بازه، بی نام. جهشِ «ورود ناموفق» در یک روز می‌تواند نشانۀ حدس زدن گذرواژه باشد.</p>
        <x-admin.table :is-empty="$authTotals->isEmpty()" empty="رویدادی ثبت نشده است.">
            <x-slot:head>
                <x-admin.th>رویداد</x-admin.th>
                <x-admin.th>شمار</x-admin.th>
                <x-admin.th>بیشترین در یک روز</x-admin.th>
            </x-slot:head>
            @foreach(SiteMetrics::AUTH_EVENTS as $event => $label)
                @continue(! isset($authTotals[$event]))
                <x-admin.row>
                    <x-admin.cell main>{{ $label }}</x-admin.cell>
                    <x-admin.cell label="شمار" class="tabular-nums">{{ Fa::num($authTotals[$event]['n']) }}</x-admin.cell>
                    <x-admin.cell label="بیشترین در یک روز" class="tabular-nums">{{ Fa::num($authTotals[$event]['max']) }} <span class="text-[11px] text-muted">(@jdate(\Illuminate\Support\Carbon::parse($authTotals[$event]['maxDay']), 'date'))</span></x-admin.cell>
                </x-admin.row>
            @endforeach
        </x-admin.table>
    </section>

    <section class="space-y-2" data-not-found>
        <h2 class="rubric text-base">صفحه‌های ۴۰۴ <span class="font-sans text-xs font-normal text-muted">{{ Fa::num($notFoundTotal) }} بار</span></h2>
        <p class="text-[11px] text-muted">نشانی‌هایی که خواننده باز کرد و صفحه‌ای نداشتند، با سایتی که پیوندشان را داشت («self» یعنی پیوندی درون خود سایت). ربات‌ها و نشانی‌هایی که فقط اسکنرها می‌جویند (‎.php، wp-…) شمرده نمی‌شوند.</p>
        <x-admin.table :is-empty="$notFound->isEmpty()" empty="صفحۀ ۴۰۴ای دیده نشده است.">
            <x-slot:head>
                <x-admin.th>نشانی</x-admin.th>
                <x-admin.th>بار</x-admin.th>
                <x-admin.th>از کجا</x-admin.th>
                <x-admin.th>آخرین بار</x-admin.th>
            </x-slot:head>
            @foreach($notFound as $row)
                <x-admin.row>
                    <x-admin.cell main><span dir="ltr" class="font-mono text-[12px] break-all">{{ $row->path }}</span></x-admin.cell>
                    <x-admin.cell label="بار" class="tabular-nums">{{ Fa::num($row->hits) }}</x-admin.cell>
                    <x-admin.cell label="از کجا" class="text-[12px] text-muted" dir="auto">{{ $row->referrers ?: 'مستقیم' }}</x-admin.cell>
                    <x-admin.cell label="آخرین بار" class="text-muted whitespace-nowrap">@jdate(\Illuminate\Support\Carbon::parse($row->last_day), 'date')</x-admin.cell>
                </x-admin.row>
            @endforeach
        </x-admin.table>
    </section>

    <section class="space-y-2" data-bot-trap>
        <h2 class="rubric text-base">تلۀ ربات‌ها <span class="font-sans text-xs font-normal text-muted">{{ Fa::num($trapped->count()) }} نشانی</span></h2>
        <p class="text-[11px] text-muted">
            هر صفحه پیوندی دارد که خواننده نمی‌بیند و robots.txt آن را منع کرده است. هر کس آن را باز کند، رباتی است که قاعده‌ها را نمی‌خواند.
            نشانی‌اش تا {{ Fa::num(\App\Support\BotTrap::BAN_HOURS) }} ساعت روی همۀ صفحه‌ها پاسخ ۴۲۹ می‌گیرد، جز نشانی‌های ایران و کلودفلر که فقط شمرده می‌شوند.
        </p>
        @if($trapDays->isNotEmpty())
            <p class="text-[12px] text-muted">
                @foreach($trapDays->take(14) as $d)
                    <span class="inline-block me-3 whitespace-nowrap">@jdate(\Illuminate\Support\Carbon::parse($d->day), 'date'): {{ Fa::num($d->addresses) }} نشانی، {{ Fa::num($d->banned) }} بسته</span>
                @endforeach
            </p>
        @endif
        <x-admin.table :is-empty="$trapped->isEmpty()" empty="هنوز رباتی در تله نیفتاده است.">
            <x-slot:head>
                <x-admin.th>نشانی</x-admin.th>
                <x-admin.th>کشور</x-admin.th>
                <x-admin.th>بار</x-admin.th>
                <x-admin.th>بسته</x-admin.th>
                <x-admin.th>معرفی خود</x-admin.th>
                <x-admin.th>آخرین بار</x-admin.th>
            </x-slot:head>
            @foreach($trapped as $t)
                <x-admin.row>
                    <x-admin.cell main><span dir="ltr" class="font-mono text-[12px]">{{ $t->ip }}</span></x-admin.cell>
                    <x-admin.cell label="کشور">{{ $t->country ?? '—' }}</x-admin.cell>
                    <x-admin.cell label="بار" class="tabular-nums">{{ Fa::num($t->hits) }}</x-admin.cell>
                    <x-admin.cell label="بسته">{{ $t->banned ? 'بله' : 'نه' }}</x-admin.cell>
                    <x-admin.cell label="معرفی خود" class="text-[11px] text-muted"><span dir="ltr" class="break-all">{{ $t->user_agent }}</span></x-admin.cell>
                    <x-admin.cell label="آخرین بار" class="text-muted whitespace-nowrap">@jdate(\Illuminate\Support\Carbon::parse($t->last_at), 'datetime')</x-admin.cell>
                </x-admin.row>
            @endforeach
        </x-admin.table>
    </section>

    <section class="space-y-2" data-slow-routes>
        <h2 class="rubric text-base">کندترین مسیرها</h2>
        <p class="text-[11px] text-muted">
            میانگین زمان پاسخ هر مسیر در سرور، از رسیدن درخواست تا ساخته شدن پاسخ؛ فقط مسیرهایی با دست‌کم ۵ درخواست.
            در این بازه {{ Fa::num($requests) }} درخواست بود و {{ $pct($slow, $requests) }} آن بیش از یک ثانیه طول کشید.
        </p>
        <x-admin.table :is-empty="$routes->isEmpty()" empty="هنوز زمانی ثبت نشده است.">
            <x-slot:head>
                <x-admin.th>مسیر</x-admin.th>
                <x-admin.th>درخواست</x-admin.th>
                <x-admin.th>میانگین</x-admin.th>
                <x-admin.th>بیشترین</x-admin.th>
                <x-admin.th>بیش از ۱ ثانیه</x-admin.th>
                <x-admin.th>بیش از ۳ ثانیه</x-admin.th>
            </x-slot:head>
            @foreach($routes as $r)
                <x-admin.row>
                    <x-admin.cell main><span dir="ltr" class="font-mono text-[12px]">{{ $r->route }}</span></x-admin.cell>
                    <x-admin.cell label="درخواست" class="tabular-nums">{{ Fa::num($r->requests) }}</x-admin.cell>
                    <x-admin.cell label="میانگین" class="tabular-nums">{{ Fa::num((int) round($r->avg_ms)) }} ms</x-admin.cell>
                    <x-admin.cell label="بیشترین" class="tabular-nums">{{ Fa::num($r->max_ms) }} ms</x-admin.cell>
                    <x-admin.cell label="بیش از ۱ ثانیه" class="tabular-nums">{{ $pct($r->over_1s, $r->requests) }}</x-admin.cell>
                    <x-admin.cell label="بیش از ۳ ثانیه" class="tabular-nums">{{ Fa::num($r->over_3s) }}</x-admin.cell>
                </x-admin.row>
            @endforeach
        </x-admin.table>
    </section>
</div>
@endsection
