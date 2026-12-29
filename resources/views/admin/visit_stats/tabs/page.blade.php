@php use App\Support\PageViews; @endphp
<div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
    <span class="text-xs text-muted">گزارش یک صفحه از {{ PageViews::TYPE_LABELS[$subject->type] }}:</span>
    <h2 class="font-naskh text-xl font-bold text-ink">{{ $subject->label }}</h2>
    @if($subject->url)<a href="{{ $subject->url }}" target="_blank" class="text-xs text-cinnabar hover:underline">دیدن صفحه</a>@endif
    <a href="{{ $link(['tab' => 'content', 'page' => null]) }}" class="text-xs text-cinnabar hover:underline ms-auto">بازگشت به محتوا</a>
</div>

<div class="grid grid-cols-2 lg:grid-cols-4 gap-3"><x-admin.visits.tiles :tiles="$tiles" /></div>

<x-admin.visits.chart title="بازدید در هر روز" :chart="$trend" />

@if($downloads)<x-admin.visits.downloads :downloads="$downloads" />@endif

<div class="grid gap-4 lg:grid-cols-2 items-start">
    <x-admin.visits.pages title="پیش از این صفحه" :pages="$pagesBefore" :report="$link" note="در همان نشست؛ ثبت از ۵ دی ۱۴۰۵" />
    <x-admin.visits.pages title="پس از این صفحه" :pages="$pagesAfter" :report="$link" note="در همان نشست؛ ثبت از ۵ دی ۱۴۰۵" />
    <x-admin.visits.bars title="از کجا به این صفحه آمده‌اند" :bars="$fromBars" />
    <x-admin.visits.bars title="کشور بازدیدکننده" :bars="$countryBars" />
    <x-admin.visits.bars title="سایت‌ها و برنامه‌های ارجاع‌دهنده" :bars="$siteBars" />
    <div class="space-y-4">
        <x-admin.visits.bars title="دستگاه" :bars="$deviceBars" />
        <x-admin.visits.bars title="عضو و مهمان" :bars="$memberBars" />
    </div>
</div>
