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
{{-- the notes on the text stand in a margin beside it on a wide screen (step 14.687), as on a source page --}}
<div @class(['note-page max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6', 'note-margin-on' => \App\Models\NoteLink::shownOn($item, 0, auth()->user())]) data-note-page>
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
        {{-- the entry's title and text are the source's, in its language on a page of another (step 14.691) --}}
        <h1 class="font-naskh text-[26px] sm:text-[38px] font-bold leading-[1.6] text-ink text-balance"{!! $item->title !== '' ? \App\Support\DataLang::attr($item->source->language) : '' !!}>{{ $heading }}</h1>
        <p class="text-sm text-muted" data-item-place>{{ $item->placeLabel() }}</p>
        <x-source.cite-link :source="$item->source->code" :volume="$item->volume_number" :entry="$item->urlKey()" label="{{ __('ارجاع به این مدخل') }}" />
        <x-bookmark :record="$item" />
        @if($item->parent)
            <p class="text-xs text-muted">{!! __('ذیل :entry', ['entry' => '<a href="' . e($item->parent->url()) . '" class="text-cinnabar hover:underline">«' . e($item->parent->title) . '»' . e($item->parent->entry_number ? Num::digits(' (' . __('ش') . ' ' . $item->parent->entry_number . ')') : '') . '</a>']) !!}</p>
        @endif
    </header>

    {{-- the entry's head above its text, in place of a column beside it, as on a source page (step 14.687): the
         printed leaves' pictures, the works of Fahares tied to the entry, and the whole pages' text; the notes on the
         text then stand in a margin beside it on a wide screen --}}
    <div class="min-w-0 space-y-6" data-note-column>
        <div class="page-head flex items-start gap-4 border border-line bg-surface p-3" data-page-head>
            @if($item->viewer())
                @foreach(array_slice(range($item->page_start, max($item->page_start, $item->page_end)), 0, 3) as $page)
                    @php $v = $item->viewer($page); $thumb = asset('storage/catalogs/' . $v['catalog'] . '/v' . str_pad($v['volume'], 2, '0', STR_PAD_LEFT) . '/p' . str_pad($page, 4, '0', STR_PAD_LEFT) . '.webp'); @endphp
                    <button type="button" @click="$dispatch('open-catalog-viewer', @js($v))" @class(['shrink-0 w-20 group cursor-pointer text-center', 'hidden sm:block' => ! $loop->first]) title="{{ __('دیدن برگه در :source', ['source' => $sourceName]) }}" data-viewer-card>
                        <span class="block aspect-[3/4] overflow-hidden border border-line bg-white">
                            <img src="{{ $thumb }}" alt="{{ Num::digits(__('برگۀ ص :page', ['page' => $page])) }}" loading="lazy" class="w-full h-full object-cover object-top group-hover:opacity-90 transition" onerror="this.closest('[data-viewer-card]').remove()">
                        </span>
                        <span class="block mt-1 text-[11px] font-semibold text-cinnabar">{{ Num::digits(__('دیدن برگۀ ص :page', ['page' => $page])) }}</span>
                    </button>
                @endforeach
            @endif
            <div class="min-w-0 flex-1 space-y-2 text-sm">
                <div>
                    <span class="text-xs text-muted">{{ __('آثار فهارس') }}</span>
                    @if($links->isEmpty())
                        <p class="text-muted">{{ __('هنوز اثری از فهارس به این مدخل پیوند نخورده است.') }}</p>
                    @else
                        <ul class="mt-1 flex flex-wrap gap-x-5 gap-y-1">
                            @foreach($links as $link)
                                <li class="flex items-start gap-1" data-machine-item="{{ $link->reviewKey() }}" data-item-link>
                                    <span class="min-w-0">
                                        <a href="{{ route('works.show', $link->citable) }}" class="font-bold text-ink hover:text-cinnabar">{{ $link->citable->primary_title }}</a>
                                        @if($link->citable->author_label)<span class="text-xs text-muted">، {{ $link->citable->author_label }}</span>@endif
                                        @if($link->isMention())<span class="block text-[11px] text-muted">{{ __('فقط در متن این مدخل یاد شده است') }}</span>@endif
                                    </span>
                                    @if($link->isAwaitingReview())
                                        <x-ui.machine-badge class="shrink-0 mt-0.5" :text="$link->machineNote()" :review="$link->badgeReview()" />
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                <div class="pt-2 border-t border-line flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                    @foreach(range($item->page_start, max($item->page_start, $item->page_end)) as $page)
                        <a href="{{ $item->pageUrl($page) }}" class="font-semibold text-cinnabar hover:underline" data-text-page>{{ Num::digits(__('متن کامل :place', ['place' => ($item->source->unit === 'ستون' ? __('ستون') : __('ص')) . ' ' . $page])) }} ←</a>
                    @endforeach
                    {{-- «یادداشت‌ها در حاشیه», when the text has notes (text-notes) --}}
                    <span class="ms-auto flex gap-2" data-page-tools></span>
                </div>
            </div>
        </div>

        <div class="relative" data-note-sheet>
            <x-source.cite-quote :cite="\App\Support\SourceReference::forItem($item)->inText()">
            <x-ui.source-text :title="$item->source->title" :address="$item->placeLabel()" :lang="$item->source->language"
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
            <div class="note-rail" data-note-rail data-anchor-skip></div>
        </div>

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
</div>
@endsection
