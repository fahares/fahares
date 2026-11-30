@extends('layouts.admin')
@use('App\Support\Fa')

@section('title', 'پدیدآور بی‌شخص')
@section('page_title', 'پدیدآور بی‌شخص: نامی در فهرست، بی شخصی در سایت')

@section('content')
@php
    $tab = fn (string $v, string $label, int $n) => ['label' => $label, 'count' => $n, 'active' => $view === $v, 'url' => route('admin.author-names.index', array_filter(['view' => $v === 'open' ? null : $v, 'q' => $q ?: null]))];
@endphp
<div class="space-y-5 max-w-5xl text-[13px]">
    <p class="text-muted leading-7 max-w-3xl">
        فهرست برای این آثار فقط نام پدیدآور را آورده و شخصی با همین نام در سایت نیست، یا چند نفر با همین نام‌اند. آثار هر نام را که یک نفرند برگزینید و به شخصی از سایت پیوند دهید، یا از همین نام شخص تازه بسازید. «نام بماند» نام را همان‌طور که هست نگه می‌دارد. هر پیوند در لاگ ممیزی می‌ماند و بازگرداندنی است. نامی که فقط یک شخص هم‌نام دارد در «<a href="{{ route('admin.author-links.index') }}" class="text-cinnabar hover:underline">پیوند پدیدآور</a>» است.
    </p>

    <x-admin.tabs :options="[
        $tab('open', 'در انتظار', (int) ($counts['open'] ?? 0)),
        $tab('deferred', 'بعداً', (int) ($counts['deferred'] ?? 0)),
        $tab('done', 'تصمیم‌گرفته', (int) (($counts['linked'] ?? 0) + ($counts['kept'] ?? 0) + ($counts['gone'] ?? 0))),
    ]" />

    <form method="GET" class="flex flex-wrap items-center gap-2">
        @if($view !== 'open')<input type="hidden" name="view" value="{{ $view }}">@endif
        <input type="search" name="q" value="{{ $q }}" placeholder="جست‌وجوی نام…" class="admin-field w-64">
        <label class="flex items-center gap-1 text-xs text-muted"><input type="checkbox" name="candidates" value="1" @checked(request('candidates') === '1')> فقط نام‌هایی که شخص احتمالی دارند</label>
        <button class="px-3 py-1.5 border border-line text-xs">نمایش</button>
    </form>

    @if($errors->any())
        <x-admin.notice tone="error">{{ $errors->first() }}</x-admin.notice>
    @endif

    @forelse($reviews as $review)
        @php $c = $cards[$review->id]; $workIds = $c['works']->pluck('work.id')->all(); @endphp
        <article id="author-name-{{ $review->id }}" class="bg-surface border border-line p-4 sm:p-5 space-y-3 scroll-mt-20"
                 x-data="{ picked: @js($workIds) }">
            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                <h2 class="font-bold text-ink text-[15px]">{{ $c['name'] }}</h2>
                <span class="text-muted">{{ Fa::num($c['works']->count()) }} اثر بی‌پدیدآور @if($c['all'] > $c['works']->count()) · از {{ Fa::num($c['all']) }} @endif</span>
                @if(count((array) ($review->suggestion['spellings'] ?? [])) > 1)
                    <span class="text-xs text-muted">نگارش‌ها: {{ implode('، ', $review->suggestion['spellings']) }}</span>
                @endif
            </div>

            <ul class="divide-y divide-line border border-line">
                @foreach($c['works'] as $w)
                    <li class="px-3 py-2 space-y-1">
                        <label class="flex items-baseline gap-2">
                            @if($review->isOpen())<input type="checkbox" value="{{ $w['work']->id }}" x-model.number="picked">@endif
                            <a href="{{ route('works.show', $w['work']) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $w['work']->primary_title }}</a>
                            <span class="text-muted tabular-nums">#{{ Fa::digits((string) $w['work']->id) }}</span>
                            <span class="text-muted">{{ Fa::num($w['copies']) }} نسخه @if($w['earliest']) · کهن‌ترین کتابت {{ Fa::digits((string) $w['earliest']) }} ق @endif</span>
                        </label>
                        @if($w['context'])<div class="text-xs text-muted leading-6">{{ Fa::digits($w['context']) }}</div>@endif
                    </li>
                @endforeach
                @if($c['works']->isEmpty())<li class="px-3 py-2 text-muted">همۀ آثار این نام اکنون پدیدآور دارند.</li>@endif
            </ul>

            @if($c['profiles'])
                <div class="space-y-1">
                    <div class="text-[11px] text-muted">{{ $c['near'] ? 'نام‌های نزدیک در سایت' : 'اشخاص هم‌نام در سایت' }}</div>
                    @foreach($c['profiles'] as $id => $profile)
                        @php $p = $profile['person']; @endphp
                        <div class="flex flex-wrap items-baseline gap-2 px-3 py-2 bg-paper border border-line">
                            <a href="{{ route('people.show', $p) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $p->name }}</a>
                            <span class="text-muted tabular-nums">#{{ Fa::digits((string) $p->id) }}</span>
                            <span class="text-muted flex-1">{{ implode(' · ', array_filter([
                                $p->death_year_hijri ? 'درگذشت ' . Fa::digits((string) $p->death_year_hijri) . ' ق' : ($p->century_hijri ? 'سدۀ ' . Fa::digits((string) $p->century_hijri) : null),
                                $p->works_count ? Fa::num($p->works_count) . ' اثر' : null,
                                $p->manuscripts_count ? Fa::num($p->manuscripts_count) . ' نسخه' : null,
                            ])) }}</span>
                            @if($review->isOpen() && $c['works']->isNotEmpty())
                                <form method="POST" action="{{ route('admin.author-names.link', $review) }}">@csrf
                                    <input type="hidden" name="person_id" value="{{ $p->id }}">
                                    <template x-for="id in picked"><input type="hidden" name="work_ids[]" :value="id"></template>
                                    <button class="px-3 py-1 bg-ink text-paper text-xs font-bold" :disabled="!picked.length">پیوند آثار برگزیده به این شخص</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            @if($review->isOpen() && $c['works']->isNotEmpty())
                <div class="grid gap-3 sm:grid-cols-2">
                    <form method="POST" action="{{ route('admin.author-names.link', $review) }}" class="space-y-2 p-3 border border-line">@csrf
                        <div class="text-[11px] text-muted">پیوند به شخص دیگری از سایت</div>
                        <x-admin.record-picker name="person_id" :setup="['url' => route('suggestions.lookup'), 'type' => 'person', 'picked' => null]" placeholder="نام، نشانی یا شناسۀ شخص…" />
                        <template x-for="id in picked"><input type="hidden" name="work_ids[]" :value="id"></template>
                        <button class="px-3 py-1.5 bg-ink text-paper text-xs font-bold" :disabled="!picked.length">پیوند آثار برگزیده</button>
                    </form>
                    @can('people.edit')
                        <form method="POST" action="{{ route('admin.author-names.create', $review) }}" class="space-y-2 p-3 border border-line">@csrf
                            <div class="text-[11px] text-muted">ساختن شخص تازه از این نام</div>
                            <input type="text" name="name" value="{{ $c['name'] }}" class="admin-field w-full" required>
                            <div class="flex gap-2">
                                <input type="number" name="death_year_hijri" placeholder="سال درگذشت (ق)" class="admin-field w-1/2" min="1" max="1500">
                                <input type="number" name="century_hijri" placeholder="سده (ق)" class="admin-field w-1/2" min="1" max="15">
                            </div>
                            <template x-for="id in picked"><input type="hidden" name="work_ids[]" :value="id"></template>
                            <button class="px-3 py-1.5 border border-ink text-xs font-bold" :disabled="!picked.length">بساز و آثار برگزیده را پیوند بده</button>
                        </form>
                    @endcan
                </div>
            @endif

            @if($review->isOpen())
                <div class="flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('admin.author-names.status', $review) }}">@csrf
                        <input type="hidden" name="status" value="kept">
                        <button class="px-3 py-1.5 border border-line text-xs">نام بماند</button>
                    </form>
                    <form method="POST" action="{{ route('admin.author-names.status', $review) }}">@csrf
                        <input type="hidden" name="status" value="{{ $review->status === 'deferred' ? 'open' : 'deferred' }}">
                        <button class="px-3 py-1.5 border border-line text-xs">{{ $review->status === 'deferred' ? 'بازگشت به صف' : 'بعداً' }}</button>
                    </form>
                </div>
            @endif
            @if($c['decision']['links'] ?? null)
                <div class="text-xs text-muted">
                    @foreach($c['decision']['links'] as $link)
                        {{ $loop->first ? '' : '؛ ' }}{{ Fa::num(count($link['work_ids'])) }} اثر به <a href="{{ route('people.show', $link['person_id']) }}" class="hover:text-cinnabar">#{{ Fa::digits((string) $link['person_id']) }}</a>{{ $link['made'] ? ' (ساخته شد)' : '' }}
                    @endforeach
                </div>
            @endif
            @if(! $review->isOpen())
                <div class="text-xs text-muted">{{ \App\Models\PersonReview::STATUSES[$review->status] ?? $review->status }} @if($review->decider) · {{ $review->decider->name }} @endif</div>
            @endif
        </article>
    @empty
        <p class="text-muted">موردی نیست.</p>
    @endforelse

    {{ $reviews->links('admin.partials.pagination') }}
</div>
@endsection
