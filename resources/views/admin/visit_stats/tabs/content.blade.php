@php use App\Support\Fa; use App\Support\PageViews; @endphp
<x-admin.tabs :options="collect(['' => 'همه'] + PageViews::TYPE_LABELS)->map(fn ($label, $key) => ['label' => $label,
    'url' => $link(['kind' => $key ?: null]), 'active' => (string) $kind === (string) $key] + ($key ? ['count' => $kinds[$key] ?? 0] : []))->values()->all()" />

@if(! $kind)
    <x-admin.visits.bars title="سهم هر گونه صفحه" :bars="$kindBars" />
    @if($movers)
        <div class="grid gap-4 lg:grid-cols-2 items-start">
            @foreach($movers as $title => $pages)
                <x-admin.visits.pages :title="'صفحه‌های ' . $title" :pages="$pages" :report="$link" note="بازدید در دورۀ پیش و در این دوره." />
            @endforeach
        </div>
    @endif
@endif

<div class="grid gap-5 {{ $kind ? '' : 'xl:grid-cols-2' }} items-start">
    @foreach($top as $type => $items)
        <section class="space-y-2" x-data="{ find: '' }">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="rubric text-base">{{ $type === 'source_page' ? 'صفحه‌های منبع پربازدید' : 'پربازدیدترین ' . PageViews::TYPE_LABELS[$type] }}</h2>
                @if($kind)
                    <input type="search" x-model="find" placeholder="جست‌وجو در این فهرست" aria-label="جست‌وجو در این فهرست" class="w-56 px-3 py-1 text-xs bg-surface border border-line text-ink">
                @else
                    <a href="{{ $link(['kind' => $type]) }}" class="text-xs text-cinnabar hover:underline">بیشتر</a>
                @endif
            </div>
            <x-admin.visits.items :items="$items" :head="PageViews::TYPE_LABELS[$type]" :search="(bool) $kind" :type="$type" :report="$link" />
        </section>
    @endforeach
    @foreach($details as $heading => $items)
        <section class="space-y-2" data-visit-details>
            <h2 class="rubric text-base">{{ $heading }}</h2>
            <x-admin.visits.items :items="$items" head="محتوا" />
        </section>
    @endforeach
</div>
@if($downloads && $downloads['itemBars'])<x-admin.visits.downloads :downloads="$downloads" />@endif
@if(! $top)<p class="py-10 text-center text-muted">در این بازه بازدیدی ثبت نشده است.</p>@endif
