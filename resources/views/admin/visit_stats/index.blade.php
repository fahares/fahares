@extends('layouts.admin')

@section('title', 'آمار بازدید')
@section('page_title', 'آمار بازدید')

@push('styles')
<style>
    /* The five slots of the charts, the same as PALETTE in resources/js/visit-charts.js */
    :root { --visit-0: #A23A26; --visit-1: #2F7FB8; --visit-2: #B8862B; --visit-3: #5B4FA0; --visit-4: #2E8B6B; }
    .dark { --visit-0: #D9674C; --visit-1: #3F8FCB; --visit-2: #B58A2E; --visit-3: #8A7BD0; --visit-4: #2F9C78; }
</style>
@endpush

@section('content')
@php
    use App\Http\Controllers\Admin\VisitStatsController as Stats;
    use App\Support\Fa;
    use App\Support\Jalali;
    use App\Support\VisitPeriod;

    $link = fn (array $with = []) => route('admin.visit-stats.index', array_filter($with + ['tab' => in_array($tab, ['overview', 'page'], true) ? null : $tab] + $query, fn ($v) => $v !== null));
    $rawOff = array_diff_key($query, ['raw' => 1]);
    // The links of the tabs leave the report of one page
    $tabQuery = array_diff_key($query, ['page' => 1]);
    $keep = array_filter(['tab' => in_array($tab, ['overview', 'page'], true) ? null : $tab, 'raw' => $raw ? 1 : null]) + $filter->query();
    $selects = [
        'country' => ['کشور', $countries],
        'source' => ['راه ورود', \App\Support\Referrers::GROUPS],
        'device' => ['دستگاه', \App\Support\VisitFilter::DEVICES],
        'member' => ['کاربر', \App\Support\VisitFilter::MEMBERS],
        'locale' => ['زبان', array_map(fn ($l) => $l['name'], array_filter(config('locales.supported'), fn ($l) => ($l['status'] ?? '') !== 'off'))],
    ];
    $span = fn (VisitPeriod $p) => $p->length() === 1 ? Jalali::format($p->from, 'd MMMM') : Jalali::format($p->from, 'd MMMM') . ' تا ' . Jalali::format($p->to, 'd MMMM y');
@endphp

<div class="md:sticky top-0 z-20 bg-paper/95 backdrop-blur py-3 space-y-3 border-b border-line mb-5 text-xs">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <nav class="flex flex-wrap items-center gap-1.5" aria-label="بازۀ گزارش">
            @foreach(VisitPeriod::PRESETS as $d => $label)
                <a href="{{ route('admin.visit-stats.index', $keep + ['days' => $d]) }}" @if($period->preset === $d) aria-current="true" @endif
                   class="px-3 py-1 rounded-sm border transition {{ $period->preset === $d ? 'border-cinnabar bg-cinnabar/5 text-cinnabar font-bold' : 'border-line bg-surface text-ink hover:border-cinnabar hover:text-cinnabar' }}">{{ $label }}</a>
            @endforeach
        </nav>
        <form method="GET" action="{{ route('admin.visit-stats.index') }}" class="flex items-center gap-1.5">
            @foreach($keep as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
            <label class="text-muted" for="visits-from">از</label>
            <input id="visits-from" name="from" value="{{ Jalali::format($period->from, 'y/M/d') }}" dir="ltr" inputmode="numeric" class="w-24 px-2 py-1 bg-surface border border-line text-ink tabular-nums text-center">
            <label class="text-muted" for="visits-to">تا</label>
            <input id="visits-to" name="to" value="{{ Jalali::format($period->to, 'y/M/d') }}" dir="ltr" inputmode="numeric" class="w-24 px-2 py-1 bg-surface border border-line text-ink tabular-nums text-center">
            <button class="px-3 py-1 border border-line bg-surface text-ink hover:border-cinnabar hover:text-cinnabar cursor-pointer">نمایش</button>
        </form>
        <span class="text-muted">
            @if($tab === 'live')
            @elseif($before) درصدها در برابر {{ $span($before) }} است؛ امروز در مقایسه نیست.
            @elseif($period->preset !== 1) با این بازه و فیلتر دورۀ پیش آمار کامل ندارد، پس مقایسه نمی‌شود. @endif
        </span>
    </div>
    <form method="GET" action="{{ route('admin.visit-stats.index') }}" class="flex flex-wrap items-center gap-1.5" data-visit-filters>
        @foreach(array_diff_key($period->query() + $keep, $selects) as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
        @foreach($selects as $key => [$label, $values])
            <select name="{{ $key }}" aria-label="{{ $label }}" onchange="this.form.requestSubmit()"
                    class="px-2 py-1 border bg-surface text-ink {{ $filter->{$key} ? 'border-cinnabar text-cinnabar font-bold' : 'border-line' }}">
                <option value="">{{ $label }}: همه</option>
                @foreach($values as $value => $name)<option value="{{ $value }}" @selected($filter->{$key} === (string) $value)>{{ $name }}</option>@endforeach
            </select>
        @endforeach
        <noscript><button class="px-3 py-1 border border-line bg-surface text-ink">اعمال</button></noscript>
        @if($filter->general()->isActive())
            <a href="{{ $link(['country' => null, 'device' => null, 'source' => null, 'locale' => null, 'member' => null]) }}" class="px-2 text-cinnabar hover:underline">حذف فیلترها</a>
        @endif
        @if($tab !== 'live')
            <a href="{{ route('admin.visit-stats.export', $query) }}" class="ms-auto px-3 py-1 border border-line bg-surface text-ink hover:border-cinnabar hover:text-cinnabar">خروجی اکسل</a>
        @endif
    </form>
    <nav class="flex flex-wrap gap-x-5 gap-y-1 text-[13px]" aria-label="گزارش‌ها">
        @foreach(Stats::TABS as $key => $label)
            <a href="{{ route('admin.visit-stats.index', ($key === 'overview' ? [] : ['tab' => $key]) + $tabQuery) }}" @if($tab === $key) aria-current="page" @endif
               class="pb-1 border-b-2 {{ $tab === $key ? 'border-cinnabar text-cinnabar font-bold' : 'border-transparent text-muted hover:text-ink' }}">{{ $label }}</a>
        @endforeach
        <a href="{{ route('admin.search-stats.index', ['days' => in_array($period->preset, [7, 30, 90, 365], true) ? $period->preset : 30]) }}" class="pb-1 text-muted hover:text-cinnabar ms-auto">آمار جست‌وجو</a>
    </nav>
</div>

<div class="space-y-5 text-[13px]">
    @if($crawledDays && ! in_array($tab, ['live', 'paths'], true))
        <x-admin.notice tone="warn">
            @if($raw)
                این‌ها عددهای خام‌اند. در {{ Fa::num(count($crawledDays)) }} روز این بازه بیشترِ بازدیدها از ربات‌ها بوده است.
                <a href="{{ route('admin.visit-stats.index', ['tab' => $tab] + $rawOff) }}" class="font-bold text-cinnabar hover:underline">نمایش بی ربات‌ها</a>
            @elseif($filter->isActive())
                {{ Fa::num(count($crawledDays)) }} روز این بازه که بیشترِ بازدیدشان از ربات‌ها بوده، با این فیلتر کنار گذاشته شده است.
                <a href="{{ $link(['raw' => 1]) }}" class="font-bold text-cinnabar hover:underline">نمایش عددهای خام</a>
            @else
                در {{ Fa::num(count($crawledDays)) }} روز این بازه ربات‌ها شمار بازدید را چند برابر کرده‌اند. شمار کل این روزها <strong>برآورد</strong> است، از روی بازدید موبایل که ربات‌ها در آن نبودند؛ سهم‌ها و فهرست صفحه‌ها فقط از روزهای دیگر حساب شده است.
                <a href="{{ $link(['raw' => 1]) }}" class="font-bold text-cinnabar hover:underline">نمایش عددهای خام</a>
            @endif
        </x-admin.notice>
    @endif

    @if($filter->source)
        <p class="text-xs text-muted">فیلتر «راه ورود» همۀ بازدیدهای کسانی را می‌شمارد که در همان روز دست‌کم یک بار از این راه آمده‌اند.</p>
    @endif

    @include('admin.visit_stats.tabs.' . $tab)

    <details class="text-[11px] text-muted leading-6">
        <summary class="cursor-pointer w-fit hover:text-cinnabar">این عددها چگونه شمرده می‌شوند؟</summary>
        <p>صفحه‌ای شمرده می‌شود که در مرورگر باز و اجرا شده باشد. ربات‌های شناخته، پیش‌بارگذاری مرورگر، پنل مدیریت و درخواست‌های داخلی شمرده نمی‌شوند. روزها به وقت تهران‌اند و بازدیدها با چند دقیقه تأخیر می‌رسند.</p>
        <p>بازدیدکننده در هر روز جدا شمرده می‌شود، پس جمع چند روز آدم‌های یکتا نیست. نشانی IP هر بازدید و شناسه‌ای تصادفی که در مرورگر خواننده می‌ماند نگه داشته می‌شود؛ شناسۀ کاربر ذخیره نمی‌شود.</p>
        <p>@if($lastAggregated) آخرین روز جمع‌شده: @jdate(\Illuminate\Support\Carbon::parse($lastAggregated), 'date'). @else هنوز روزی جمع نشده است. @endif</p>
    </details>
</div>
@endsection
