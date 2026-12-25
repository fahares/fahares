@extends('layouts.app')

@php
    use App\Support\Num;
    $source = $front->source;
    $sourceName = $source->shown_name;
    $volumeNumber = $front->volume->volume_number;
    $label = $front->page->label();
    // the page before or after: another front page (`front`, `label`) or a printed page of the body
    $pageUrl = fn (?array $p) => $p ? (isset($p['front']) ? route('source-front-pages.show', [$source->code, $p['volume'], $p['front']])
        : route('source-pages.show', [$source->code, $p['volume'], $p['page']])) : null;
    $pageLabel = fn (array $p) => ($p['volume'] !== $volumeNumber ? Num::digits(__('ج') . " {$p['volume']}") . '، ' : '')
        . ($p['label'] ?? Num::digits(__($source->unit === 'ستون' ? 'ستون' : 'ص') . ' ' . $p['page']));
    $image = $front->imageUrl();
    $odd = $front->page->position % 2 === 1;
@endphp

@section('title', __(':title، :place | فهارس', ['title' => $source->shown_title, 'place' => $front->placeLabel()]))
@section('meta_description', $sourceName . '، ' . $front->placeLabel())
@section('robots', 'noindex, follow')

@section('content')
{{-- One page of a volume's front matter (step 14.759): the title page, the imprint, a preface, an introduction
     numbered apart, set as a book's page like the printed pages, and read on into the volume's page 1. --}}
<div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6"
     x-data="{ go(url) { if (url) window.location = url }, copied: false }"
     @keydown.window.arrow-right="if (! ['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName)) go(@js($pageUrl($front->previous)))"
     @keydown.window.arrow-left="if (! ['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName)) go(@js($pageUrl($front->next)))"
     data-front-page>
    <nav class="flex flex-wrap items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.index') }}" class="hover:text-cinnabar">{{ __('منابع') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $source->code) }}" class="hover:text-cinnabar">{{ $sourceName }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $source->code) }}#v{{ $volumeNumber }}" class="hover:text-cinnabar">{{ Num::digits(__('ج') . ' ' . $volumeNumber) }}</a>
        <span aria-hidden="true">/</span>
        <span>{{ __('پیش‌صفحه‌ها') }}</span>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold">{{ $label }}</span>
    </nav>

    <h1 class="sr-only">{{ $source->shown_title }}، {{ $front->placeLabel() }}</h1>

    <div class="min-w-0 space-y-5">
        <div class="book-bar max-w-[46rem] mx-auto">
            <nav class="book-nav" aria-label="{{ __('صفحه‌های پیش و پس') }}" data-page-nav>
                @if($front->previous)
                    <a href="{{ $pageUrl($front->previous) }}" class="book-turn" rel="prev"><span aria-hidden="true">→</span> {{ $pageLabel($front->previous) }}</a>
                @else<span class="book-turn invisible" aria-hidden="true">→</span>@endif
                <span class="text-xs text-muted">{{ Num::digits(__(':n از :count پیش‌صفحه', ['n' => $front->page->position, 'count' => $front->count])) }}</span>
                @if($front->next)
                    <a href="{{ $pageUrl($front->next) }}" class="book-turn" rel="next">{{ $pageLabel($front->next) }} <span aria-hidden="true">←</span></a>
                @else<span class="book-turn invisible" aria-hidden="true">←</span>@endif
            </nav>
            <div class="book-tools" role="toolbar" aria-label="{{ __('ابزارهای این صفحه') }}" data-page-tools>
                @if($image)
                    <x-ui.btn size="sm" x-on:click="$refs.leaf.showModal()">{{ __('دیدن برگه') }}</x-ui.btn>
                @endif
                <x-ui.btn size="sm" x-on:click="navigator.clipboard.writeText($refs.sheet.innerText.trim()); copied = true; setTimeout(() => copied = false, 2500)">
                    <span x-show="!copied">{{ __('رونوشت متن') }}</span>
                    <span x-show="copied" x-cloak class="text-emerald-600">{{ __('رونوشت شد') }}</span>
                </x-ui.btn>
            </div>
        </div>

        @if($image)
            {{-- the printed leaf, beside the text: a card that opens it whole --}}
            <div class="max-w-[46rem] mx-auto flex items-start gap-4 border border-line bg-surface p-3" data-page-head>
                <button type="button" x-on:click="$refs.leaf.showModal()" class="shrink-0 w-20 group cursor-pointer text-center" title="{{ __('دیدن برگه در :source', ['source' => $sourceName]) }}" data-viewer-card>
                    <span class="block aspect-[3/4] overflow-hidden border border-line bg-white">
                        <img src="{{ $image }}" alt="{{ __('برگۀ :place', ['place' => $front->placeLabel()]) }}" loading="lazy" class="w-full h-full object-cover object-top group-hover:opacity-90 transition" onerror="this.closest('[data-page-head]').remove()">
                    </span>
                    <span class="block mt-1 text-[11px] font-semibold text-cinnabar">{{ __('دیدن برگه') }}</span>
                </button>
                <p class="min-w-0 flex-1 text-sm text-muted">{{ __(':label، از پیش‌صفحه‌های جلد :n، پیش از نخستین صفحۀ کتاب.', ['label' => $label, 'n' => Num::digits($volumeNumber)]) }}</p>
            </div>
            <dialog x-ref="leaf" class="m-auto max-w-[min(56rem,95vw)] max-h-[95vh] p-0 bg-paper backdrop:bg-black/70" x-on:click.self="$refs.leaf.close()" data-front-leaf>
                <div class="sticky top-0 flex items-center justify-between gap-4 px-3 py-2 bg-surface border-b border-line text-sm">
                    <span class="text-ink">{{ $front->placeLabel() }}</span>
                    <x-ui.btn size="sm" x-on:click="$refs.leaf.close()" autofocus>{{ __('بستن') }}</x-ui.btn>
                </div>
                <img src="{{ $image }}" alt="{{ __('برگۀ :place', ['place' => $front->placeLabel()]) }}" loading="lazy" class="block w-full h-auto">
            </dialog>
        @endif

        <article @class(['book-sheet mx-auto max-w-[46rem]', 'book-sheet--odd' => $odd]) data-printed-page>
            <header class="book-sheet__head">
                <span @class(['book-sheet__folio', 'order-last' => $odd])>@if($front->page->printed_page){{ Num::digits($front->page->printed_page) }}@endif</span>
                <span class="book-sheet__title">{{ $source->shown_title }}</span>
                <span @class(['book-sheet__volume', 'order-first' => $odd])>{{ Num::digits(__('ج') . ' ' . $volumeNumber) }}</span>
            </header>

            <p class="book-sheet__label">{{ $label }}</p>

            {{-- the printed text, in the source's language on a page of another --}}
            <div class="book-sheet__body" x-ref="sheet"@datalang($source->language){!! \App\Support\DataLang::ltr($source->language) ? ' dir="ltr"' : '' !!}>
                @if(trim($front->page->text) !== '')
                    <div class="whitespace-pre-line">{{ $front->page->text }}</div>
                @else
                    <p class="text-center text-sm text-muted font-sans py-16">{{ __('این صفحه در چاپ متنی ندارد.') }}</p>
                @endif
            </div>
        </article>

        <nav class="flex justify-between gap-4 text-sm max-w-[46rem] mx-auto" aria-label="{{ __('صفحه‌های پیش و پس، زیر برگه') }}">
            @if($front->previous)
                <a href="{{ $pageUrl($front->previous) }}" class="book-turn" rel="prev"><span aria-hidden="true">→</span> {{ $pageLabel($front->previous) }}</a>
            @else<span></span>@endif
            @if($front->next)
                <a href="{{ $pageUrl($front->next) }}" class="book-turn" rel="next">{{ $pageLabel($front->next) }} <span aria-hidden="true">←</span></a>
            @endif
        </nav>
    </div>
</div>
@endsection
