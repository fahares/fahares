@php use App\Support\Fa; @endphp
{{-- Loaded anew every minute while it is looked at --}}
<div x-data x-init="setInterval(() => document.visibilityState === 'visible' && location.reload(), 60000)"></div>
<div class="flex flex-wrap items-baseline gap-x-3">
    <span class="text-4xl font-bold text-ink tabular-nums">{{ Fa::num($liveVisitors) }}</span>
    <span class="text-ink">بازدیدکننده در ۳۰ دقیقۀ اخیر، با {{ Fa::num($liveViews) }} بازدید</span>
    <span class="text-xs text-muted">بازدیدها حدود سه دقیقه دیر می‌رسند؛ صفحه هر دقیقه تازه می‌شود. بازۀ بالا در این زبانه اثری ندارد.</span>
</div>
<x-admin.visits.chart title="بازدید در هر دقیقه" :chart="$liveChart" head="دقیقه" />
<div class="grid gap-4 lg:grid-cols-2 items-start">
    <x-admin.visits.pages title="صفحه‌های بازشده" :pages="$livePages" :report="$link" />
    <div class="space-y-4">
        <x-admin.visits.bars title="ورود به سایت" :bars="$liveWays" />
        <x-admin.visits.bars title="کشور بازدیدکننده" :bars="$liveCountries" />
    </div>
</div>
