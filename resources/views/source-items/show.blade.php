@extends('layouts.app')

@php
    use App\Support\Num;
    $sourceName = $item->source->short_name ?: $item->source->title;
    $heading = $item->title !== '' ? $item->title : __('پیش از نخستین مدخل');
@endphp

@section('title', $heading . ' | ' . $sourceName . '، ' . $item->placeLabel())
@section('meta_description', $sourceName . '، ' . $item->placeLabel() . ': ' . mb_substr(preg_replace('/\s+/u', ' ', $item->text), 0, 150))

@section('content')
{{-- One printed entry of a source (plan docs/plans/dharia-text.md): its text with the page turns marked, the page images,
     the works of the site tied to it (ⓘ until reviewed), and the entries around it. --}}
<div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
    <nav class="flex flex-wrap items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.index') }}" class="hover:text-cinnabar">{{ __('منابع') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $item->source->code) }}" class="hover:text-cinnabar">{{ $sourceName }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $item->source->code) }}#v{{ $item->volume_number }}" class="hover:text-cinnabar">{{ Num::digits(__('ج') . ' ' . $item->volume_number) }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ $item->pageUrl() }}" class="hover:text-cinnabar">{{ Num::digits(($item->source->unit === 'ستون' ? __('ستون') : __('ص')) . ' ' . $item->page_start) }}</a>
    </nav>

    <header class="text-center grid justify-items-center gap-2 pb-6">
        <p class="text-xs font-bold text-cinnabar">{{ __('مدخل :source', ['source' => $item->source->title]) }}</p>
        <h1 class="font-naskh text-[26px] sm:text-[38px] font-bold leading-[1.6] text-ink text-balance">{{ $heading }}</h1>
        <p class="text-sm text-muted" data-item-place>{{ $item->placeLabel() }}</p>
        <x-source.cite-link :source="$item->source->code" :volume="$item->volume_number" :entry="$item->urlKey()" label="{{ __('ارجاع به این مدخل') }}" />
        <x-bookmark :record="$item" />
        @if($item->parent)
            <p class="text-xs text-muted">{!! __('ذیل :entry', ['entry' => '<a href="' . e($item->parent->url()) . '" class="text-cinnabar hover:underline">«' . e($item->parent->title) . '»' . e($item->parent->entry_number ? Num::digits(' (' . __('ش') . ' ' . $item->parent->entry_number . ')') : '') . '</a>']) !!}</p>
        @endif
    </header>

    <div class="grid gap-8 lg:grid-cols-[minmax(0,1fr)_280px] items-start">
        <div class="min-w-0 space-y-8">
            <x-source.cite-quote :cite="\App\Support\SourceReference::forItem($item)->inText()">
            <x-ui.source-text :title="$item->source->title" :address="$item->placeLabel()"
                :viewer="$item->viewer() ? '$dispatch(\'open-catalog-viewer\', ' . \Illuminate\Support\Js::from($item->viewer()) . ')' : null">
                @foreach($item->pageSegments() as $i => $segment)
                    @if($i > 0)
                        <div class="my-3 flex items-center gap-2 text-[11px] text-muted" data-page-turn>
                            <span class="flex-1 border-t border-dashed border-line"></span><a href="{{ $item->pageUrl($segment['page']) }}" class="hover:text-cinnabar" title="{{ __('متن کامل صفحه') }}">{{ Num::digits(($item->source->unit === 'ستون' ? __('ستون') : __('ص')) . ' ' . $segment['page']) }}</a><span class="flex-1 border-t border-dashed border-line"></span>
                        </div>
                    @endif
                    <div class="whitespace-pre-line font-lotus text-[1.15rem]" data-copy>{{ Num::digits($segment['text']) }}</div>
                @endforeach
                @if($item->footnotes)
                    <div class="mt-4 pt-3 border-t border-line text-xs text-muted whitespace-pre-line" data-footnotes>{{ Num::digits($item->footnotes) }}</div>
                @endif
            </x-ui.source-text>
            </x-source.cite-quote>

            @if($item->children->isNotEmpty())
                <x-ui.section title="{{ __('مدخل‌های بی‌شمارۀ ذیل آن') }}">
                    <ul class="space-y-1 text-sm">
                        @foreach($item->children as $child)
                            <li><a href="{{ $child->url() }}" class="text-cinnabar hover:underline">{{ $child->title }}</a></li>
                        @endforeach
                    </ul>
                </x-ui.section>
            @endif

            {{-- the entries whose text refers to this one, the reverse of their links to it (step 13.140) --}}
            <x-source.mentions :mentions="\App\Support\SourceMentions::of($item)" title="{{ __('ارجاع مدخل‌های دیگر به این مدخل') }}"
                note="{{ __('این ارجاع‌ها را ماشین از روی نام و صفحه‌ای که متن به آن ارجاع داده یافته است.') }}" />

            <nav class="flex justify-between gap-4 text-sm" aria-label="{{ __('مدخل‌های پیش و پس') }}">
                @if($previous)
                    <a href="{{ $previous->url() }}" class="text-cinnabar hover:underline" rel="prev">→ {{ $previous->title ?: __('پیش‌گفتار') }}{{ $previous->entry_number ? Num::digits(' (' . $previous->entry_number . ')') : '' }}</a>
                @else<span></span>@endif
                @if($next)
                    <a href="{{ $next->url() }}" class="text-cinnabar hover:underline" rel="next">{{ $next->title }}{{ $next->entry_number ? Num::digits(' (' . $next->entry_number . ')') : '' }} ←</a>
                @endif
            </nav>
        </div>

        <aside class="space-y-4 lg:order-last lg:sticky lg:top-24">
            <x-ui.card class="space-y-3">
                <div class="text-xs text-muted">{{ __('آثار فهارس') }}</div>
                @forelse($links as $link)
                    <div class="flex items-start gap-1 text-sm" data-machine-item="{{ $link->reviewKey() }}" data-item-link>
                        <div class="min-w-0">
                            <a href="{{ route('works.show', $link->citable) }}" class="font-bold text-ink hover:text-cinnabar">{{ $link->citable->primary_title }}</a>
                            @if($link->citable->author_label)<div class="text-xs text-muted">{{ $link->citable->author_label }}</div>@endif
                            @if($link->isMention())<div class="text-[11px] text-muted">{{ __('فقط در متن این مدخل یاد شده است') }}</div>@endif
                        </div>
                        @if($link->isAwaitingReview())
                            <x-ui.machine-badge class="shrink-0 mt-0.5" :text="$link->machineNote()" :review="$link->badgeReview()" />
                        @endif
                    </div>
                @empty
                    <p class="text-sm text-muted">{{ __('هنوز اثری از فهارس به این مدخل پیوند نخورده است.') }}</p>
                @endforelse
            </x-ui.card>

            @if($item->viewer())
                <x-ui.card class="space-y-4">
                    <div class="text-xs text-muted">{{ __('برگۀ چاپی') }}</div>
                    @foreach(range($item->page_start, $item->page_end) as $page)
                        @php $v = $item->viewer($page); $thumb = asset('storage/catalogs/' . $v['catalog'] . '/v' . str_pad($v['volume'], 2, '0', STR_PAD_LEFT) . '/p' . str_pad($page, 4, '0', STR_PAD_LEFT) . '.webp'); @endphp
                        <button type="button" @click="$dispatch('open-catalog-viewer', @js($v))" class="block w-full group cursor-pointer" title="{{ __('دیدن برگه در :source', ['source' => $sourceName]) }}" data-viewer-card>
                            <div class="aspect-[4/3] overflow-hidden border border-line bg-white">
                                <img src="{{ $thumb }}" alt="{{ Num::digits(__('برگۀ ص :page', ['page' => $page])) }}" loading="lazy" class="w-full h-full object-cover object-top group-hover:opacity-90 transition" onerror="this.closest('[data-viewer-card]').remove()">
                            </div>
                            <span class="block mt-1.5 text-xs font-semibold text-cinnabar">{{ Num::digits(__('دیدن برگۀ ص :page', ['page' => $page])) }}</span>
                        </button>
                        <a href="{{ $item->pageUrl($page) }}" class="block -mt-2 text-xs text-muted hover:text-cinnabar" data-text-page>{{ Num::digits(__('متن کامل ص :page', ['page' => $page])) }}</a>
                    @endforeach
                </x-ui.card>
            @else
                <x-ui.card class="space-y-2">
                    <div class="text-xs text-muted">{{ __('صفحۀ چاپی') }}</div>
                    @foreach(range($item->page_start, $item->page_end) as $page)
                        <a href="{{ $item->pageUrl($page) }}" class="block text-sm font-semibold text-cinnabar hover:underline" data-text-page>{{ Num::digits(__('متن کامل :place', ['place' => ($item->source->unit === 'ستون' ? __('ستون') : __('ص')) . ' ' . $page])) }} ←</a>
                    @endforeach
                </x-ui.card>
            @endif
        </aside>
    </div>
</div>
@endsection
