@extends('layouts.admin')
@use('App\Support\Fa')

@section('title', 'شکسته پیش از قرن ۱۱')
@section('page_title', 'شکسته پیش از قرن ۱۱: خط یا تاریخ نادرست؟')

@section('content')
@php
    $tab = fn (string $v, string $label, int $n) => ['label' => $label, 'count' => $n, 'active' => $view === $v, 'url' => route('admin.copy-reviews.index', $v === 'open' ? [] : ['view' => $v])];
@endphp
<div class="space-y-5 max-w-5xl text-[13px]">
    <p class="text-muted leading-7 max-w-3xl">
        خط این نسخه‌ها در فهرست «شکسته» آمده و تاریخ کتابتشان پیش از ۱۰۰۱ق است، که شکسته نستعلیق هنوز رواج نداشت. سایت «شکسته» را شکسته نستعلیق خوانده است. هر نسخه را با برگۀ فنخا بسنجید: اگر خط یا تاریخ نادرست است، اصلاح کنید؛ وگرنه «درست است». اصلاح در لاگ ممیزی می‌ماند و بازگرداندنی است.
    </p>

    <x-admin.tabs :options="[
        $tab('open', 'در انتظار', (int) ($counts['open'] ?? 0)),
        $tab('deferred', 'بعداً', (int) ($counts['deferred'] ?? 0)),
        $tab('done', 'تصمیم‌گرفته', (int) (($counts['fixed'] ?? 0) + ($counts['kept'] ?? 0) + ($counts['gone'] ?? 0))),
    ]" />

    @if($errors->any())
        <x-admin.notice tone="error">{{ $errors->first() }}</x-admin.notice>
    @endif

    @forelse($reviews as $review)
        @php
            $m = $review->manuscript;
            $entry = $m?->fankhaEntry;
            // the pages the copy's line runs over: its first, and those its text marks («<!-- page: 583 -->»)
            preg_match_all('/<!--\s*page:\s*(\d+)\s*-->/u', (string) $entry?->copy_text, $marks);
            $pages = $entry && $entry->source && $entry->volume_number && $entry->page_start
                ? array_values(array_unique([(int) $entry->page_start, ...array_map('intval', $marks[1])])) : [];
            $copyText = trim(preg_replace(['/<!--.*?-->/us', '/\s+/u'], [' ', ' '], (string) $entry?->copy_text));
        @endphp
        <article id="copy-review-{{ $review->id }}" class="bg-surface border border-line p-4 sm:p-5 space-y-3 scroll-mt-20" x-data="{ script: @js($m?->script_names ?? '') }">
            @if($m)
                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                    <a href="{{ route('manuscripts.show', $m->id) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $m->work?->primary_title ?? 'نسخۀ #' . $m->id }}</a>
                    <span class="text-muted tabular-nums">#{{ Fa::digits((string) $m->id) }}</span>
                    <span class="text-muted">{{ implode(' · ', array_filter([$m->libraryRecord?->name ?? $m->library, $m->shelfmark ? 'ش ' . Fa::digits(\App\Support\ShownShelfmark::text($m->shelfmark, $m->library, $m->city)) : null])) }}</span>
                    @if($pages)
                        <span class="text-xs font-bold">برگۀ فنخا: ج {{ Fa::digits((string) $entry->volume_number) }}، ص
                            @foreach($pages as $page)<a href="{{ route('source-pages.show', [$entry->source->code, $entry->volume_number, $page]) }}" target="_blank" class="text-cinnabar hover:underline">{{ Fa::digits((string) $page) }}</a>{{ $loop->last ? '' : '–' }}@endforeach
                        </span>
                    @endif
                </div>
                <dl class="grid gap-x-4 gap-y-1 sm:grid-cols-[8rem_1fr]">
                    <dt class="text-muted">نوع خط</dt>
                    <dd><b>{{ $m->script_names ?: '—' }}</b> @if($scripts[$review->id])<span class="text-muted">(پیوند به: {{ implode('، ', $scripts[$review->id]) }})</span>@endif</dd>
                    <dt class="text-muted">تاریخ کتابت</dt>
                    <dd><b>{{ Fa::digits((string) ($m->copy_date_raw ?: '—')) }}</b> @if($m->copy_date_hijri_year)<span class="text-muted">(سال {{ Fa::digits((string) $m->copy_date_hijri_year) }} ق)</span>@endif</dd>
                    @if($copyText !== '')
                        <dt class="text-muted">متن فنخا</dt>
                        <dd class="leading-7">{{ Fa::digits(\Illuminate\Support\Str::limit($copyText, 400)) }}</dd>
                    @endif
                </dl>

                @if($review->isOpen())
                    <form method="POST" action="{{ route('admin.copy-reviews.fix', $review) }}" class="space-y-2 p-3 border border-line">@csrf
                        <div class="grid gap-2 sm:grid-cols-[8rem_1fr] items-center">
                            <label class="text-muted" for="script-{{ $review->id }}">نوع خط درست</label>
                            <div class="space-y-1">
                                <input id="script-{{ $review->id }}" type="text" name="script_names" x-model="script" class="admin-field w-full">
                                <div class="flex flex-wrap gap-1">
                                    @foreach($choices[$review->id] as $choice)
                                        <button type="button" @click="script = @js($choice)" class="px-2 py-0.5 border border-line text-xs hover:border-ink">{{ $choice }}</button>
                                    @endforeach
                                </div>
                            </div>
                            <label class="text-muted" for="date-{{ $review->id }}">تاریخ کتابت درست</label>
                            <div class="flex flex-wrap gap-2">
                                <input id="date-{{ $review->id }}" type="text" name="copy_date_raw" value="{{ $m->copy_date_raw }}" class="admin-field flex-1 min-w-40">
                                <input type="text" name="hijri_year" value="{{ $m->copy_date_hijri_year }}" placeholder="سال (ق)" class="admin-field w-24" inputmode="numeric">
                            </div>
                        </div>
                        <button class="px-3 py-1.5 bg-ink text-paper text-xs font-bold">اصلاح</button>
                    </form>
                    <div class="flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('admin.copy-reviews.status', $review) }}">@csrf
                            <input type="hidden" name="status" value="kept">
                            <button class="px-3 py-1.5 border border-line text-xs">درست است</button>
                        </form>
                        <form method="POST" action="{{ route('admin.copy-reviews.status', $review) }}">@csrf
                            <input type="hidden" name="status" value="{{ $review->status === 'deferred' ? 'open' : 'deferred' }}">
                            <button class="px-3 py-1.5 border border-line text-xs">{{ $review->status === 'deferred' ? 'بازگشت به صف' : 'بعداً' }}</button>
                        </form>
                    </div>
                @endif
            @else
                <div class="text-muted">نسخۀ این مورد دیگر وجود ندارد.</div>
            @endif
            @if(! $review->isOpen())
                <div class="text-xs text-muted">
                    {{ \App\Models\ManuscriptReview::STATUSES[$review->status] ?? $review->status }} @if($review->decider) · {{ $review->decider->name }} @endif
                    @if($was = $review->decision['script_names'] ?? null) · خط: «{{ $was[0] }}» ← «{{ $was[1] }}» @endif
                    @if($was = $review->decision['copy_date_raw'] ?? null) · تاریخ: «{{ Fa::digits((string) $was[0]) }}» ← «{{ Fa::digits((string) $was[1]) }}» @endif
                </div>
            @endif
        </article>
    @empty
        <p class="text-muted">موردی نیست.</p>
    @endforelse

    {{ $reviews->links('admin.partials.pagination') }}
</div>
@endsection
