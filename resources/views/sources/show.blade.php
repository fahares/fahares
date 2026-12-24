@extends('layouts.app')

@php
    use App\Support\Num;
    use App\Models\Source;
    use App\Support\SearchFilters;
    $name = $source->shown_name;
    $kind = isset(Source::KIND_LABELS[$source->kind]) ? __(Source::KIND_LABELS[$source->kind]) : __('منبع');
    $about = array_filter([$source->shown('compiler'), $source->shown('publisher'), $source->shown('edition_label')]);
    // «سید احمد حسینی اشکوری؛ زیر نظر سید محمود مرعشی», each name linking the cataloger
    $catalogers = function ($volume) {
        $link = fn ($c) => '<a href="' . e(route('catalogers.show', $c)) . '" class="text-ink hover:text-cinnabar">' . e($c->tr('name')) . '</a>';
        $by = $volume->catalogers->where('pivot.role', '!=', 'supervisor')->map($link)->implode('، ');
        $over = $volume->catalogers->where('pivot.role', 'supervisor')->map($link)->implode('، ');

        return new \Illuminate\Support\HtmlString(implode('؛ ', array_filter([$by, $over ? __('زیر نظر :names', ['names' => $over]) : null])));
    };
    // the people of a volume with parts, all its editors (step 13.150)
    $editors = fn ($volume) => new \Illuminate\Support\HtmlString($volume->catalogers->map(fn ($c) => '<a href="' . e(route('catalogers.show', $c)) . '" class="text-ink hover:text-cinnabar">' . e($c->tr('name')) . '</a>')->implode('، '));
@endphp

@section('title', __(':title | منابع و مراجع فهارس', ['title' => $source->shown_title]))
@section('meta_description', __(':kind: :title:about. جلدها، متن صفحه‌ها و برگۀ چاپی آن در فهارس.', ['kind' => $kind, 'title' => $source->shown_title, 'about' => $about ? '، ' . implode('، ', $about) : '']))

@section('content')
{{-- One source (step 13.80): what it is, what the site has of it, and each volume with where to start reading its text
     and turning its page images. --}}
<div x-data class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
    <nav class="flex flex-wrap items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.index') }}" class="hover:text-cinnabar">{{ __('منابع و مراجع') }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold">{{ $name }}</span>
    </nav>

    {{-- the book beside what it is: a large cover, then its title, makers, counts and where to read --}}
    <header class="grid gap-8 md:grid-cols-[minmax(0,15rem)_minmax(0,1fr)] lg:grid-cols-[17rem_minmax(0,1fr)] items-start pb-4">
        <x-source.cover :source="$source" size="large" class="w-44 sm:w-52 md:w-full mx-auto" />
        <div class="grid gap-2 justify-items-center md:justify-items-start text-center md:text-start md:pt-4">
            <p class="text-xs font-bold text-cinnabar">{{ $kind }}</p>
            <h1 class="font-naskh text-[26px] sm:text-[36px] font-bold leading-[1.6] text-ink text-balance"><x-suggest.centered name="title" class="md:ms-0">{{ $source->shown_title }}</x-suggest.centered></h1>
            <x-source.translation :source="$source" class="text-base sm:text-lg leading-relaxed" />
            {{-- the compiler, publisher and year, each correctable (step 14.52); an empty one shows only in suggestion mode --}}
            @php
                $makers = ['compiler' => [__('پدیدآورنده'), $source->shown('compiler')], 'publication_place' => [__('محل نشر'), \App\Support\Vocab::term($source->publication_place)], 'publisher' => [__('ناشر'), $source->shown('publisher')], 'publication_year' => [__('سال نشر'), \App\Support\SourceTerms::year($source->publication_year)]];
            @endphp
            <p class="flex flex-wrap justify-center md:justify-start items-center gap-x-3 gap-y-1 text-sm text-muted" @unless($about || $source->publication_year || $source->publication_place) x-show="$store.suggest.on" x-cloak @endunless data-source-makers>
                @foreach($makers as $field => [$label, $value])
                    <span class="inline-flex items-center gap-1" @unless($value) x-show="$store.suggest.on" x-cloak @endunless>
                        {{-- the maker a cataloger, their page (step 14.478, item 41) --}}
                        @if($value && $field === 'compiler' && $source->catalogers->isNotEmpty())
                            @if($source->catalogers->count() === 1)<a href="{{ route('catalogers.show', $source->catalogers->first()) }}" class="text-ink hover:text-cinnabar" data-source-cataloger>{{ trim((string) $source->compiler) === $source->catalogers->first()->name ? $source->catalogers->first()->tr('name') : Num::digits($value) }}</a>@else{!! $source->catalogers->map(fn ($c) => '<a href="' . e(route('catalogers.show', $c)) . '" class="text-ink hover:text-cinnabar" data-source-cataloger>' . e($c->tr('name')) . '</a>')->implode('، ') !!}@endif
                        @elseif($value){{ Num::digits($value) }}@else<span class="text-muted/70">{{ __(':label: ثبت نشده', ['label' => $label]) }}</span>@endif
                        <x-suggest.field :name="$field" />
                    </span>
                @endforeach
                {{-- the printing's label and the short name, each correctable (step 14.689); empty, in suggestion mode --}}
                <span class="inline-flex items-center gap-1" @unless($source->edition_label) x-show="$store.suggest.on" x-cloak @endunless>
                    @if($source->edition_label){{ Num::digits($source->shown('edition_label')) }}@else<span class="text-muted/70">{{ __(':label: ثبت نشده', ['label' => __('برچسب چاپ')]) }}</span>@endif
                    <x-suggest.field name="edition_label" />
                </span>
                <span class="inline-flex items-center gap-1" x-show="$store.suggest.on" x-cloak>
                    @if($source->short_name){{ __('نام کوتاه: :name', ['name' => $source->short_name]) }}@else<span class="text-muted/70">{{ __(':label: ثبت نشده', ['label' => __('نام کوتاه')]) }}</span>@endif
                    <x-suggest.field name="short_name" />
                </span>
            </p>
            {{-- its library and the source it is a printing of take a suggestion from their line (step 14.689) --}}
            @if($source->library)
                <p class="text-sm"><a href="{{ route('libraries.show', $source->library) }}" class="text-cinnabar hover:underline">{{ $source->library->display_name }}</a>
                    <button type="button" x-show="$store.suggest.on" x-cloak data-source-link="library_is"
                    @click="$dispatch('suggest-field', { general: true, relation: 'library_is' })"
                    class="ms-1 text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('پیشنهاد اصلاح کتابخانه') }}</button></p>
            @else
                <p class="text-sm text-muted" x-show="$store.suggest.on" x-cloak>{{ __(':label: ثبت نشده', ['label' => __('کتابخانه')]) }}
                    <button type="button" x-show="$store.suggest.on" x-cloak data-source-link="library_is"
                    @click="$dispatch('suggest-field', { general: true, relation: 'library_is' })"
                    class="ms-1 text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('پیشنهاد کتابخانه') }}</button></p>
            @endif
            {{-- its website, such as an online catalogue's (step 14.644) --}}
            <x-external-links :record="$source" suggest class="md:justify-start" />
            {{-- a printed catalogue tied to an unprinted one is another book, not a printing of it (step 14.240) --}}
            @if($source->editionOf?->isUnpublished())
                <p class="text-xs text-muted" data-source-unprinted>{{ __('فهرست چاپی این کتابخانه. شمارۀ جلد و صفحۀ آن با فهرست چاپ‌نشده یکی نیست:') }} <a href="{{ route('sources.show', $source->editionOf->code) }}" class="text-cinnabar hover:underline">{{ $source->editionOf->shown_title }}</a>
                    <button type="button" x-show="$store.suggest.on" x-cloak data-source-link="edition_of_is"
                    @click="$dispatch('suggest-field', { general: true, relation: 'edition_of_is' })"
                    class="ms-1 text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('پیشنهاد اصلاح') }}</button></p>
            @elseif($source->editionOf)
                <p class="text-xs text-muted">{!! __('چاپی از :source', ['source' => '<a href="' . e(route('sources.show', $source->editionOf->code)) . '" class="text-cinnabar hover:underline">' . e($source->editionOf->shown_title) . '</a>']) !!}
                    <button type="button" x-show="$store.suggest.on" x-cloak data-source-link="edition_of_is"
                    @click="$dispatch('suggest-field', { general: true, relation: 'edition_of_is' })"
                    class="ms-1 text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('پیشنهاد اصلاح') }}</button></p>
            @else
                <p class="text-xs text-muted" x-show="$store.suggest.on" x-cloak><button type="button" x-show="$store.suggest.on" x-cloak data-source-link="edition_of_is"
                    @click="$dispatch('suggest-field', { general: true, relation: 'edition_of_is' })"
                    class="ms-1 text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('این منبع یکی از چاپ‌های منبع دیگری است؟') }}</button></p>
            @endif
            <div class="flex flex-wrap justify-center md:justify-start gap-x-5 gap-y-1 mt-2 text-sm text-muted" data-source-counts>
                @if($counts['manuscripts'])<span><span class="font-bold text-ink tabular-nums">{{ Num::num($counts['manuscripts']) }}</span> {{ __('نسخه') }}</span>@endif
                @if($counts['works'])<span><span class="font-bold text-ink tabular-nums">{{ Num::num($counts['works']) }}</span> {{ __('اثر') }}</span>@endif
                @if($counts['items'])<span><span class="font-bold text-ink tabular-nums">{{ Num::num($counts['items']) }}</span> {{ __('مدخل چاپی') }}</span>@endif
                @if($counts['pages'])<span><span class="font-bold text-ink tabular-nums">{{ Num::num($counts['pages']) }}</span> {{ __('صفحۀ متن') }}</span>@endif
            </div>
            @if($annotations['notes'] + $annotations['corrections'])
                <p class="text-sm text-muted" data-source-annotations-line>
                    @include('sources.annotations-count', ['counts' => $annotations])
                    <a href="{{ route('sources.annotations', $source->code) }}" class="text-cinnabar hover:underline whitespace-nowrap">{{ __('دیدن فهرست') }} ←</a>
                </p>
            @endif
            @php $singleParts = $single && $single['volume']->relationLoaded('parts') ? $single['volume']->parts : collect(); @endphp
            @if($single && $singleParts->isNotEmpty() && $single['volume']->catalogers->isNotEmpty())
                <p class="text-sm text-muted" data-volume-catalogers>{!! __('زیر نظر :names', ['names' => $editors($single['volume'])]) !!} <x-suggest.cataloger :volume="$single['volume']->id" class="ms-1" /></p>
            @elseif($single && $single['volume']->catalogers->isNotEmpty())
                <p class="text-sm text-muted" data-volume-catalogers>{{ __('فهرست‌نگار:') }} {{ $catalogers($single['volume']) }} <x-suggest.cataloger :volume="$single['volume']->id" class="ms-1" /></p>
            @elseif($single)
                {{-- no cataloger recorded: the suggestion is offered in suggestion mode (step 14.58) --}}
                <p class="text-sm text-muted" x-show="$store.suggest.on" x-cloak>{{ __('فهرست‌نگار: ثبت نشده') }} <x-suggest.cataloger :volume="$single['volume']->id" class="ms-1" /></p>
            @endif
            <div class="flex flex-wrap justify-center md:justify-start gap-2 mt-2">
                @if($single && $single['front'])<x-ui.btn size="sm" :href="$single['front']" data-volume-front>{{ __('پیش‌صفحه‌ها') }}</x-ui.btn>@endif
                @if($single && $single['read'])<x-ui.btn size="sm" variant="primary" :href="$single['read']" data-read-volume>{{ __('خواندن متن') }}</x-ui.btn>@endif
                @if($single && $single['viewer'])<x-ui.btn size="sm" x-data x-on:click="$dispatch('open-catalog-viewer', {{ \Illuminate\Support\Js::from($single['viewer']) }})">{{ __('دیدن برگه‌ها') }}</x-ui.btn>@endif
                @if($counts['items'])
                    <x-ui.btn size="sm" :href="route('search', ['type' => 'sources', 'source_id' => $source->id])">{{ __('جست‌وجو در مدخل‌های این منبع') }}</x-ui.btn>
                @endif
                @if($counts['works'] && in_array($source->kind, SearchFilters::SOURCE_KINDS, true))
                    <x-ui.btn size="sm" :href="route('search', ['type' => 'works', 'source_id' => $source->id])">{{ __('آثار یادشده در آن') }}</x-ui.btn>
                @endif
                <x-source.cite-link :source="$source->code" label="{{ __('ارجاع به این کتاب') }}" />
            </div>
            @if($source->description)
                <p class="max-w-3xl mt-3 text-sm text-ink leading-loose text-justify">{{ Num::digits($source->shown('description')) }} <x-suggest.field name="description" class="ms-1" /></p>
            @else
                <p class="mt-3 text-sm text-muted" x-show="$store.suggest.on" x-cloak>{{ __('معرفی‌ای ثبت نشده است.') }} <x-suggest.field name="description" class="ms-1" /></p>
            @endif
            {{-- all the signs the source prints its entries with (step 14.159) --}}
            <x-source.legend :source="$source" class="mt-3 max-w-3xl" />
        </div>
    </header>

    <div class="jadval" aria-hidden="true"></div>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-suggest.toggle type="source" />
        <span class="text-xs text-muted">{{ __('شناسۀ فهارس:') }} <span class="font-mono text-ink font-bold">#{{ $source->id }}</span></span>
    </div>

    @if($source->editions->isNotEmpty())
        <x-ui.section :title="$source->isUnpublished() ? __('فهرست چاپی همین کتابخانه') : __('چاپ‌های دیگر')">
            @if($source->isUnpublished())
                <p class="text-xs text-muted mb-2" data-source-printed>{{ __('این فهرست چاپ نشده است. شمارۀ جلد و صفحۀ فهرست چاپی با آن یکی نیست.') }}</p>
            @endif
            <ul class="space-y-1 text-sm">
                @foreach($source->editions as $edition)
                    <li><a href="{{ route('sources.show', $edition->code) }}" class="text-cinnabar hover:underline">{{ $edition->shown_title }}</a>@if($edition->edition_label)<span class="text-muted"> ({{ Num::digits($edition->shown('edition_label')) }})</span>@endif</li>
                @endforeach
            </ul>
        </x-ui.section>
    @endif

    {{-- a book in one volume of several libraries' catalogues: its parts (step 13.168) --}}
    @if($singleParts->isNotEmpty())
        <x-ui.section title="{{ __('بخش‌ها') }}" :count="$singleParts->count()">
            <ul class="divide-y divide-line border-y border-line text-xs text-muted" data-volume-parts>
                @foreach($singleParts as $part)
                    <li class="py-2" data-volume-part>
                        <span class="text-ink">@if($part->library)<a href="{{ route('libraries.show', $part->library) }}" class="hover:text-cinnabar">{{ Num::digits($part->shown_title) }}</a>@else{{ Num::digits($part->shown_title) }}@endif</span>
                        <x-suggest.field :name="'part_' . $part->id . '_title'" />
                        @if($part->pages_text)· {{ Num::digits($part->pages_text) }}@endif <x-suggest.field :name="'part_' . $part->id . '_pages'" x-show="$store.suggest.on" x-cloak />
                        @if($part->catalogers->isNotEmpty())· {{ $catalogers($part) }} <x-suggest.cataloger :part="$part->id" class="ms-1" />@else<x-suggest.cataloger :part="$part->id" class="ms-1" x-show="$store.suggest.on" x-cloak />@endif
                        @if($part->manuscripts_count)· {{ Num::num($part->manuscripts_count) }} {{ __('نسخه') }}@endif
                    </li>
                @endforeach
            </ul>
        </x-ui.section>
    @endif

    @if($single && $single['toc'])
        <x-ui.section title="{{ __('فهرست مطالب') }}">
            <x-source.toc :toc="$single['toc']" open />
        </x-ui.section>
    @endif

    @unless($single)
    <x-ui.section title="{{ __('جلدها') }}" :count="$volumes->count()">
        <ul class="divide-y divide-line border-y border-line" data-source-volumes>
            @foreach($volumes as $row)
                @php
                    $v = $row['volume'];
                    // none until the deploy has migrated (CatalogVolumePart::ready)
                    $parts = $v->relationLoaded('parts') ? $v->parts : collect();
                @endphp
                <li id="v{{ $v->volume_number }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 scroll-mt-24 target:bg-paper" data-volume="{{ $v->volume_number }}">
                    <span class="w-12 shrink-0 font-naskh text-lg font-bold text-ink">{{ Num::digits(__('ج') . ' ' . $v->volume_number) }}</span>
                    <span class="flex-1 min-w-40 text-xs text-muted">
                        {{-- the volume's title and year, each with its field (step 14.689); a missing one in the suggestion mode --}}
                        @if($v->title && $v->title !== $source->title){{ Num::digits($v->shown_title) }} <x-suggest.field :name="'volume_' . $v->id . '_title'" /> · @else<x-suggest.field :name="'volume_' . $v->id . '_title'" x-show="$store.suggest.on" x-cloak />@endif
                        @if($row['manuscripts'])<a href="{{ route('search', ['type' => 'manuscripts', 'source_volume_id' => $v->id]) }}" class="text-ink border-b border-line-strong hover:text-cinnabar hover:border-cinnabar" data-volume-manuscripts>{{ Num::num($row['manuscripts']) }} {{ __('نسخه') }}</a> · @endif
                        @if($row['pages']){{ Num::num($row['pages']) }} {{ __('صفحۀ متن') }} @elseif($row['items']){{ Num::num($row['items']) }} {{ __('مدخل') }} @endif
                        @if($v->publication_year)@if($row['pages'] || $row['items'])· @endif{{ Num::digits(\App\Support\SourceTerms::year($v->publication_year)) }} <x-suggest.field :name="'volume_' . $v->id . '_year'" />@else<x-suggest.field :name="'volume_' . $v->id . '_year'" x-show="$store.suggest.on" x-cloak />@endif
                        @if($parts->isNotEmpty())
                            {{-- a volume of several libraries' catalogues: its own people are its editors, each part has its own (step 13.150) --}}
                            @if($v->catalogers->isNotEmpty())<span class="block mt-0.5" data-volume-catalogers>{!! __('زیر نظر :names', ['names' => $editors($v)]) !!} <x-suggest.cataloger :volume="$v->id" class="ms-1" /></span>@endif
                        @elseif($v->catalogers->isNotEmpty())<span class="block mt-0.5" data-volume-catalogers>{{ __('فهرست‌نگار:') }} {{ $catalogers($v) }} <x-suggest.cataloger :volume="$v->id" class="ms-1" /></span>
                        @else<span class="block mt-0.5" x-show="$store.suggest.on" x-cloak>{{ __('فهرست‌نگار: ثبت نشده') }} <x-suggest.cataloger :volume="$v->id" class="ms-1" /></span>@endif
                    </span>
                    <span class="flex flex-wrap gap-2">
                        @if($row['front'])<x-ui.btn size="sm" :href="$row['front']" data-volume-front>{{ __('پیش‌صفحه‌ها') }}</x-ui.btn>@endif
                        @if($row['read'])<x-ui.btn size="sm" :href="$row['read']" data-read-volume>{{ __('خواندن متن') }}</x-ui.btn>@endif
                        @if($row['viewer'])<x-ui.btn size="sm" x-data x-on:click="$dispatch('open-catalog-viewer', {{ \Illuminate\Support\Js::from($row['viewer']) }})">{{ __('دیدن برگه‌ها') }}</x-ui.btn>@endif
                    </span>
                    @if($parts->isNotEmpty())
                        <ul class="basis-full grid gap-1 ps-16 text-xs text-muted" data-volume-parts>
                            @foreach($parts as $part)
                                <li data-volume-part>
                                    <span class="text-ink">@if($part->library)<a href="{{ route('libraries.show', $part->library) }}" class="hover:text-cinnabar">{{ Num::digits($part->shown_title) }}</a>@else{{ Num::digits($part->shown_title) }}@endif</span>
                                    <x-suggest.field :name="'part_' . $part->id . '_title'" />
                                    @if($part->pages_text)· {{ Num::digits($part->pages_text) }}@endif <x-suggest.field :name="'part_' . $part->id . '_pages'" x-show="$store.suggest.on" x-cloak />
                                    @if($part->catalogers->isNotEmpty())· {{ $catalogers($part) }} <x-suggest.cataloger :part="$part->id" class="ms-1" />@else<x-suggest.cataloger :part="$part->id" class="ms-1" x-show="$store.suggest.on" x-cloak />@endif
                                    @if($part->manuscripts_count)· {{ Num::num($part->manuscripts_count) }} {{ __('نسخه') }}@endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if($row['toc'])
                        <x-source.toc :toc="$row['toc']" class="basis-full" />
                    @endif
                </li>
            @endforeach
        </ul>
    </x-ui.section>
    @endunless

    {{-- readers' links from the sources' text to this source (step 14.591) --}}
    <x-source.reader-links :record="$source" />

    @if($linked)
        @php
            $labels = ['manuscripts' => __('نسخه‌ها'), 'works' => __('آثار')];
            // the volumes whose page texts the site has, for each entry's «ج ۳، ص ۱۲» to open its page
            $read = $volumes->filter(fn ($r) => $r['pages'] > 0)->mapWithKeys(fn ($r) => [$r['volume']->volume_number => true]);
        @endphp
        {{-- The site's records this source is cited for (its entries in the book's order), searchable by title --}}
        <x-ui.section id="linked" :title="__(':type پیوسته به این منبع', ['type' => $labels[$linked['type']]])" :count="$linked['rows']->total()" data-source-linked="{{ $linked['type'] }}">
            <form action="{{ route('sources.show', $source->code) }}#linked" method="GET" role="search" class="flex flex-wrap items-center gap-2 mb-3 text-xs">
                @if(count($linked['types']) > 1)
                    <span class="flex rounded-sm border border-line-strong overflow-hidden" aria-label="{{ __('نوع') }}">
                        @foreach($linked['types'] as $t)
                            <a href="{{ route('sources.show', array_filter([$source->code, 'list' => $t, 'q' => $linked['q'], 'volume' => $linked['volume'], 'library' => $t === 'manuscripts' ? $linked['library'] : null])) }}#linked" @class(['px-3 py-1.5 font-bold', 'bg-cinnabar text-white' => $t === $linked['type'], 'bg-paper text-muted hover:text-ink' => $t !== $linked['type']]) @if($t === $linked['type']) aria-current="true" @endif>{{ $labels[$t] }} <span class="tabular-nums">{{ Num::num($counts[$t]) }}</span></a>
                        @endforeach
                    </span>
                @endif
                <input type="hidden" name="list" value="{{ $linked['type'] }}">
                <input type="search" name="q" value="{{ $linked['q'] }}" placeholder="{{ __('عنوان اثر…') }}" aria-label="{{ __('عنوان اثر') }}"
                       class="flex-1 min-w-[12rem] max-w-sm px-2.5 py-1.5 rounded-sm border border-line-strong bg-paper text-ink text-xs focus:border-cinnabar focus:ring-2 focus:ring-cinnabar/15 outline-none">
                @if($volumes->count() > 1)
                    <select name="volume" aria-label="{{ __('جلد') }}" class="px-2 py-1.5 rounded-sm border border-line-strong bg-paper text-ink text-xs" onchange="this.form.requestSubmit()">
                        <option value="">{{ __('همۀ جلدها') }}</option>
                        @foreach($volumes as $row)
                            <option value="{{ $row['volume']->volume_number }}" @selected($linked['volume'] === $row['volume']->volume_number)>{{ Num::digits(__('ج') . ' ' . $row['volume']->volume_number) }}</option>
                        @endforeach
                    </select>
                @endif
                {{-- a catalogue of several libraries with no volumes: its copies by library (step 14.512) --}}
                @if($linked['libraries'])
                    <select name="library" aria-label="{{ __('کتابخانه') }}" class="px-2 py-1.5 rounded-sm border border-line-strong bg-paper text-ink text-xs" onchange="this.form.requestSubmit()" data-linked-library>
                        <option value="">{{ __('همۀ کتابخانه‌ها') }}</option>
                        @foreach($linked['libraries'] as $id => $lib)
                            <option value="{{ $id }}" @selected($linked['library'] === $id)>{{ $lib['name'] }} ({{ Num::num($lib['count']) }})</option>
                        @endforeach
                    </select>
                @endif
                <x-ui.btn type="submit" size="sm">{{ __('جست‌وجو') }}</x-ui.btn>
                @if($linked['q'] !== '' || $linked['volume'] || $linked['library'])
                    <a href="{{ route('sources.show', [$source->code, 'list' => $linked['type']]) }}#linked" class="text-cinnabar hover:underline">{{ __('پاک کردن') }}</a>
                @endif
                {{-- this list, as narrowed, as a file with each entry's place in the source (backlog item 202) --}}
                @if($linked['total'] > 0)
                    <x-export-menu route="page-list.export" class="ms-auto" :total="$linked['total']"
                        :params="array_filter(['list' => 'source', 'source' => $source->code, 'type' => $linked['type'], 'volume' => $linked['volume'], 'library' => $linked['library'], 'q' => $linked['q']], fn ($v) => $v !== null && $v !== '')"
                        :note="trans_choice(':count مدخل نخست این فهرست، با جلد، صفحه و شماره در منبع.', min(auth()->check() ? \App\Support\SearchExport::MEMBER_LIMIT : \App\Support\SearchExport::GUEST_LIMIT, $linked['total']), ['count' => Num::num(min(auth()->check() ? \App\Support\SearchExport::MEMBER_LIMIT : \App\Support\SearchExport::GUEST_LIMIT, $linked['total']))])" />
                @endif
            </form>
            <div class="bg-surface border border-line overflow-x-auto">
                <table class="w-full text-start text-xs sm:text-[13px] min-w-[560px]">
                    <thead class="text-muted border-b border-gold">
                        <tr>
                            <th class="py-3 px-3 font-semibold">{{ $linked['type'] === 'works' ? __('اثر') : __('نسخه') }}</th>
                            <th class="py-3 px-3 font-semibold">{{ __('پدیدآور') }}</th>
                            @if($linked['type'] === 'manuscripts')<th class="py-3 px-3 font-semibold">{{ __('کتابخانه و شماره') }}</th>@endif
                            <th class="py-3 px-3 font-semibold">{{ __('جای آن در منبع') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line text-ink tabular-nums">
                        @forelse($linked['rows'] as $entry)
                            @php
                                $record = $entry->citable;
                                $work = $linked['type'] === 'works' ? $record : $record?->work;
                                $place = $entry->volume_number ? Num::digits(($volumes->count() > 1 ? __('ج') . ' ' . $entry->volume_number . '، ' : '') . __('ص') . ' ' . $entry->page_start) : null;
                            @endphp
                            @continue(! $record)
                            <tr class="hover:bg-paper" data-linked-entry="{{ $entry->id }}">
                                <td class="py-2.5 px-3">
                                    <a href="{{ $linked['type'] === 'works' ? route('works.show', $record) : route('manuscripts.show', $record) }}" class="font-semibold hover:text-cinnabar">{{ $work?->shown_title ?? __('بی‌عنوان') }}</a>
                                </td>
                                <td class="py-2.5 px-3">{{ $work?->effective_author?->tr('name') ?? $work?->effective_author_name ?? '—' }}</td>
                                @if($linked['type'] === 'manuscripts')
                                    <td class="py-2.5 px-3">{{ $record->libraryRecord?->display_name ?? \App\Support\Vocab::term($record->library) ?? '—' }}@if($record->shelfmark)<span class="text-muted"> · <span dir="ltr">{{ $record->shownShelfmark() }}</span></span>@endif</td>
                                @endif
                                <td class="py-2.5 px-3 whitespace-nowrap">
                                    @if($place && $read->has($entry->volume_number) && $entry->page_start)
                                        <a href="{{ route('source-pages.show', [$source->code, $entry->volume_number, $entry->page_start]) }}" class="text-cinnabar hover:underline">{{ $place }}</a>
                                    @else
                                        {{ $place ?? '—' }}
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-8 text-center text-muted">{{ __('چیزی با این عنوان پیدا نشد.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($linked['rows']->hasPages())<div class="pt-4">{{ $linked['rows']->links() }}</div>@endif
        </x-ui.section>
    @endif

    <!-- READINGS and RESEARCH NOTES of the source, and the suggestion desk (step 14.52) -->
    <x-suggest.readings />
    <x-suggest.notes type="source" />
    <x-suggest.contribute type="source" />
    <!-- CORRECTION HISTORY: approved suggestions that changed this source, as on the other record pages (step 14.689) -->
    <x-record-history :record="$source" />
    <x-suggest.desk type="source" :record="$source" />
</div>
@endsection
