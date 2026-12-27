@extends('layouts.app')

@php
    use App\Support\Num;
    $source = $leaf->source;
    $sourceName = $source->shown_name;
    $volumeNumber = $leaf->volume->volume_number;
    $viewer = $leaf->viewer();
@endphp

@section('title', __(':title، :place | فهارس', ['title' => $source->shown_title, 'place' => $leaf->placeLabel()]))
@section('meta_description', $sourceName . '، ' . $leaf->placeLabel())
{{-- tens of thousands of pages with no text of their own: not for the index, nor for a crawler to turn through --}}
@section('robots', 'noindex, nofollow')

@section('content')
{{-- A printed page the site has as an image only (step 14.849), with the tools of the page's text: the desk, a note, the
     reading queue and the citation. The image opens the page viewer; the arrow keys turn the page. --}}
<div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6"
     x-data="{ go(url) { if (url && ! document.body.classList.contains('overflow-hidden')) window.location = url } }"
     @keydown.window.arrow-right="if (! ['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName)) go(@js($leaf->previous))"
     @keydown.window.arrow-left="if (! ['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName)) go(@js($leaf->next))"
     data-image-page>
    <nav class="flex flex-wrap items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.index') }}" class="hover:text-cinnabar">{{ __('منابع') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $source->code) }}" class="hover:text-cinnabar">{{ $sourceName }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $source->code) }}#v{{ $volumeNumber }}" class="hover:text-cinnabar">{{ Num::digits(__('ج') . ' ' . $volumeNumber) }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold">{{ Num::digits(__($source->unit === 'ستون' ? 'ستون' : 'ص') . ' ' . $leaf->page) }}</span>
    </nav>

    <h1 class="sr-only">{{ $source->shown_title }}، {{ $leaf->placeLabel() }}</h1>

    <div class="min-w-0 space-y-5">
        <div class="book-bar max-w-[46rem] mx-auto">
            <nav class="book-nav" aria-label="{{ __('صفحه‌های پیش و پس') }}" data-page-nav>
                @if($leaf->previous)
                    <a href="{{ $leaf->previous }}" class="book-turn" rel="prev"><span aria-hidden="true">→</span> {{ $leaf->previousLabel }}</a>
                @else<span class="book-turn invisible" aria-hidden="true">→</span>@endif
                <form class="book-nav__go" x-data="{ n: '' }"
                      @submit.prevent="const p = String(n).replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).trim(); if (/^\d+$/.test(p)) go(@js($leaf->volume->pageUrl(0)).replace(/\/page\/0(?=$|\?)/, '/page/' + p))">
                    <label for="go-to-page" class="text-xs text-muted whitespace-nowrap max-[420px]:sr-only">{{ $source->unit === 'ستون' ? __('ستون') : __('صفحه') }}</label>
                    <input id="go-to-page" x-model="n" inputmode="numeric" autocomplete="off" class="w-14 sm:w-16 px-2 py-1 text-sm text-center bg-paper border border-line-strong text-ink focus:border-cinnabar focus:outline-none" placeholder="{{ Num::digits($leaf->page) }}" aria-label="{{ __('رفتن به صفحه') }}">
                    <x-ui.btn size="sm" type="submit">{{ __('برو') }}</x-ui.btn>
                </form>
                @if($leaf->next)
                    <a href="{{ $leaf->next }}" class="book-turn" rel="next">{{ $leaf->nextLabel }} <span aria-hidden="true">←</span></a>
                @else<span class="book-turn invisible" aria-hidden="true">←</span>@endif
            </nav>
            <div class="book-tools" role="toolbar" aria-label="{{ __('ابزارهای این صفحه') }}" data-page-tools>
                <x-ui.btn size="sm" x-on:click="$dispatch('open-catalog-viewer', {{ \Illuminate\Support\Js::from($viewer) }})">{{ __('دیدن برگه') }}</x-ui.btn>
                <x-source.cite-link :catalog="$viewer['catalog']" :volume="$volumeNumber" :page="$leaf->page" />
                <x-bookmark :record="$leaf->volume" :page="$leaf->page" :text="false" />
            </div>
        </div>

        <p class="max-w-[46rem] mx-auto text-xs text-muted">{{ __('متن این صفحه هنوز در سایت نیست؛ تصویر برگۀ چاپی را می‌بینید.') }}</p>

        <button type="button" @click="$dispatch('open-catalog-viewer', @js($viewer))" class="block w-full max-w-[46rem] mx-auto border border-line bg-white shadow-sm cursor-zoom-in" title="{{ __('دیدن برگه در :source', ['source' => $sourceName]) }}" data-viewer-card>
            <img src="{{ $leaf->imageUrl() }}" alt="{{ __('برگۀ :place', ['place' => $leaf->placeLabel()]) }}" class="block w-full h-auto">
        </button>

        <nav class="flex justify-between gap-4 text-sm max-w-[46rem] mx-auto" aria-label="{{ __('صفحه‌های پیش و پس، زیر برگه') }}">
            @if($leaf->previous)
                <a href="{{ $leaf->previous }}" class="book-turn" rel="prev"><span aria-hidden="true">→</span> {{ $leaf->previousLabel }}</a>
            @else<span></span>@endif
            @if($leaf->next)
                <a href="{{ $leaf->next }}" class="book-turn" rel="next">{{ $leaf->nextLabel }} <span aria-hidden="true">←</span></a>
            @endif
        </nav>
    </div>
</div>
@endsection
