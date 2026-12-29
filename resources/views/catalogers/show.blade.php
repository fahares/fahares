@extends('layouts.app')

@section('title', __(':name | کارنامه فهرست‌نگاری نسخ خطی', ['name' => $cataloger->tr('name')]))
@section('meta_description', __('شناسنامه، بیوگرافی و کارنامه فهرست‌نگاری :name مشتمل بر مجلدات فهارس و :count نسخه خطی توصیف‌شده در پایگاه فهارس', ['name' => $cataloger->tr('name'), 'count' => \App\Support\Num::num($cataloger->manuscripts_count)]))

@section('content')
@php
    // Volumes first; manuscripts when there are no volumes or the reader is paging through manuscripts
    $defaultTab = (($volumes->isEmpty() && $references->isEmpty()) || request()->filled('manuscripts_page')) ? 'manuscripts' : 'volumes';
@endphp
@php use App\Support\Num; @endphp
<div x-data="{ activeTab: '{{ $defaultTab }}' }" class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('catalogers.index') }}" class="hover:text-cinnabar">{{ __('فهرست‌نگاران') }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold">{{ $cataloger->tr('name') }}</span>
    </nav>

    <header class="text-center grid justify-items-center gap-2 pb-6">
        <div class="w-64 sm:w-80 aspect-[4/5] rounded-t-full rounded-b-sm border border-gold p-1 bg-surface mb-2">
            <div class="w-full h-full rounded-t-full rounded-b-[2px] overflow-hidden bg-paper grid place-items-center">
                @if($cataloger->avatar_url)
                    <img src="{{ $cataloger->avatar_url }}" alt="{{ $cataloger->tr('name') }}" class="w-full h-full object-cover sepia-[.85] contrast-[1.05]">
                @else
                    <x-ui.no-picture />
                @endif
            </div>
        </div>
        <p class="text-xs font-bold text-cinnabar">{{ __('فهرست‌نگار و نسخه‌شناس') }}</p>
        {{-- the edit mode's ✎ of the name and of the biography (backlog item 67, phase 3), and the suggestion's (step 14.689) --}}
        <h1 class="font-naskh text-[28px] sm:text-[38px] font-bold leading-[1.6] text-ink text-balance">
            <x-suggest.centered name="name">{{ $cataloger->tr('name') }} <x-edit.pencil :editor="\App\Support\EditMode::editor('cataloger', $cataloger, ['name'])" /></x-suggest.centered>
        </h1>
        {{-- the rest of the panel's form in the edit mode (step 14.462): an empty line shows only there --}}
        @php
            $edit = fn (array $columns, ?string $label = null) => \App\Support\EditMode::editor('cataloger', $cataloger, $columns, $label);
        @endphp
        <p class="text-base text-muted" @unless($cataloger->life_years_text) x-show="$store.edit.on" x-cloak @endunless data-cataloger-years>
            {{ $cataloger->life_years_text ? Num::digits($cataloger->life_years_text) : __('سال‌های زندگی: ثبت نشده') }}
            <x-edit.pencil :editor="$edit(['birth_year_solar', 'death_year_solar', 'birth_year_hijri', 'death_year_hijri'], __('سال‌های زندگی'))" />
        </p>
        <div class="flex flex-wrap justify-center gap-1.5 mt-1">
            @if(! empty($cataloger->metadata['specialty']))
                <span class="suggest-row inline-flex items-center gap-1"><x-ui.chip>{{ $cataloger->metadata['specialty'] }}</x-ui.chip> <x-edit.pencil :editor="$edit(['meta__specialty'])" /> <x-suggest.field name="specialty" /></span>
            @else
                <span class="inline-flex items-center gap-1 text-xs text-muted" x-show="$store.edit.on || $store.suggest.on" x-cloak>{{ __('تخصص: ثبت نشده') }} <x-edit.pencil :editor="$edit(['meta__specialty'])" /> <x-suggest.field name="specialty" /></span>
            @endif
            @if($cataloger->person)<x-ui.chip :href="route('people.show', $cataloger->person)" tone="accent">{{ __('مدخل در اشخاص فهارس') }}</x-ui.chip>@endif
        </div>
        {{-- a personal website and other links (step 14.482, backlog item 180) --}}
        <x-external-links :record="$cataloger" :editor="$edit(['links'], __('پیوندهای فهرست‌نگار'))" suggest />
    </header>

    <div class="jadval" aria-hidden="true"></div>

    {{-- the way into contributing on this page (step 14.689, backlog item 193) --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-suggest.toggle type="cataloger" />
        <span class="text-xs text-muted">{{ __('شناسۀ فهارس:') }} <span class="font-mono text-ink font-bold">#{{ $cataloger->id }}</span></span>
    </div>

    <div class="grid gap-8 lg:grid-cols-[minmax(0,1fr)_280px] items-start">
        <aside class="space-y-4 lg:order-last lg:sticky lg:top-24">
            <x-ui.card :framed="true">
                <div class="grid {{ $cataloger->supervised_count ? 'grid-cols-3' : 'grid-cols-2' }} gap-2 text-center">
                    <div>
                        <div class="font-naskh text-2xl font-bold text-cinnabar tabular-nums">{{ Num::num($cataloger->manuscripts_count) }}</div>
                        <div class="text-xs text-muted">{{ __('نسخۀ فهرست‌شده') }}</div>
                    </div>
                    <div>
                        <div class="font-naskh text-2xl font-bold text-cinnabar tabular-nums">{{ Num::num($cataloger->volumes_count) }}</div>
                        <div class="text-xs text-muted">{{ __('مجلد فهرست') }}</div>
                    </div>
                    {{-- the copies of the volumes with parts they edited, apart from those they catalogued (step 13.150) --}}
                    @if($cataloger->supervised_count)
                        <div data-cataloger-supervised>
                            <div class="font-naskh text-2xl font-bold text-cinnabar tabular-nums">{{ Num::num($cataloger->supervised_count) }}</div>
                            <div class="text-xs text-muted">{{ __('نسخه زیر نظر') }}</div>
                        </div>
                    @endif
                </div>
                @php
                    $hasPlaces = ! empty($cataloger->metadata['birth_place']) || ! empty($cataloger->metadata['resting_place']) || ! empty($cataloger->metadata['death_place']);
                    $placesEditor = $edit(['meta__birth_place', 'meta__death_place', 'meta__resting_place'], __('زادگاه، محل درگذشت و آرامگاه'));
                @endphp
                {{-- the places, with the edit mode's ✎ and each row's suggestion ✎ (step 14.689); with none the block shows in
                     the edit and the suggestion mode, and there the years of the life, which the header sums up, row by row --}}
                <div class="mt-4 pt-3 border-t border-line" data-edit-block @unless($hasPlaces) x-show="$store.edit.on || $store.suggest.on" x-cloak @endunless data-cataloger-places>
                    @if($placesEditor)<div class="flex justify-end mb-1"><x-edit.pencil :editor="$placesEditor" /></div>@endif
                    <x-ui.meta-list class="!grid-cols-[max-content_minmax(0,1fr)] !gap-y-2">
                        <x-ui.meta label="{{ __('زادگاه') }}" field="birth_place" :empty="empty($cataloger->metadata['birth_place'])">{{ \App\Support\CopyTerms::place($cataloger->metadata['birth_place'] ?? '') }}</x-ui.meta>
                        <x-ui.meta label="{{ __('درگذشت در') }}" field="death_place" :empty="empty($cataloger->metadata['death_place'])">{{ \App\Support\CopyTerms::place($cataloger->metadata['death_place'] ?? '') }}</x-ui.meta>
                        <x-ui.meta label="{{ __('آرامگاه') }}" field="resting_place" :empty="empty($cataloger->metadata['resting_place'])">{{ \App\Support\CopyTerms::place($cataloger->metadata['resting_place'] ?? '') }}</x-ui.meta>
                        <div class="contents" x-show="$store.suggest.on" x-cloak data-cataloger-year-rows>
                            <x-ui.meta label="{{ __('سال تولد (شمسی)') }}" field="birth_year_solar" :empty="! $cataloger->birth_year_solar">{{ Num::digits((string) $cataloger->birth_year_solar) }}</x-ui.meta>
                            <x-ui.meta label="{{ __('سال وفات (شمسی)') }}" field="death_year_solar" :empty="! $cataloger->death_year_solar">{{ Num::digits((string) $cataloger->death_year_solar) }}</x-ui.meta>
                            <x-ui.meta label="{{ __('سال تولد (قمری)') }}" field="birth_year_hijri" :empty="! $cataloger->birth_year_hijri">{{ Num::digits((string) $cataloger->birth_year_hijri) }}</x-ui.meta>
                            <x-ui.meta label="{{ __('سال وفات (قمری)') }}" field="death_year_hijri" :empty="! $cataloger->death_year_hijri">{{ Num::digits((string) $cataloger->death_year_hijri) }}</x-ui.meta>
                        </div>
                    </x-ui.meta-list>
                </div>
            </x-ui.card>
        </aside>

        <div class="min-w-0 space-y-10">
            @php
                $bioEditor = \App\Support\EditMode::editor('cataloger', $cataloger, ['bio']);
            @endphp
            @if($cataloger->bio)
                @php
                    // the biography in the page's language, where it has a translation of its present wording (step 14.883)
                    $bioTranslation = \App\Support\MachineTranslations::of($cataloger, 'bio');
                @endphp
                <x-ui.section title="{{ __('زندگی‌نامه و کارنامه') }}" field="bio"
                    :note="$bioTranslation ? ($bioTranslation->isReviewed() ? __('ترجمه از فارسی') : __('ترجمۀ ماشینی')) : null"
                    :note-title="$bioTranslation && ! $bioTranslation->isReviewed() ? __('این متن را ماشین از فارسی ترجمه کرده و کسی آن را بازبینی نکرده است؛ مرجع، متن اصلی است.') : null"
                    :lang="$bioTranslation ? null : config('locales.default')">
                    @if($bioTranslation)
                        <p class="text-sm sm:text-[15px] text-ink leading-loose whitespace-pre-line text-justify max-w-[72ch]" data-translation="{{ $bioTranslation->origin }}">{{ $bioTranslation->value }}</p>
                        <details class="mt-3 max-w-[72ch]" data-translation-source>
                            <summary class="cursor-pointer text-xs text-muted hover:text-ink">{{ __('متن اصلی به فارسی') }}</summary>
                            <p class="mt-2 text-sm text-ink leading-loose whitespace-pre-line text-justify"@datalang(config('locales.default'))>{{ $cataloger->bio }} <x-edit.pencil :editor="$bioEditor" class="ms-1" /></p>
                        </details>
                    @else
                        <p class="text-sm sm:text-[15px] text-ink leading-loose whitespace-pre-line text-justify max-w-[72ch]"@datalang(config('locales.default'))>{{ $cataloger->bio }} <x-edit.pencil :editor="$bioEditor" class="ms-1" /></p>
                    @endif
                    {{-- the sources of the biography, with their ✎ (step 14.689); with none the line shows in the suggestion mode --}}
                    <p class="suggest-row mt-3 text-xs text-muted leading-loose" @if(empty($cataloger->metadata['sources'])) x-show="$store.suggest.on" x-cloak @endif data-cataloger-sources>{{ __('منابع:') }}
                        @forelse($cataloger->metadata['sources'] ?? [] as $source)
                            {{-- a source without a link is its text alone («رکورد MTIF مجموعه: …») --}}
                            @if(is_string($source)){{ $source }}@else<a href="{{ $source['url'] }}" target="_blank" rel="noopener" class="underline decoration-line-strong underline-offset-4 hover:text-ink">{{ $source['title'] }}</a>@endif{{ $loop->last ? '' : '، ' }}
                        @empty
                            {{ __('ثبت نشده') }}
                        @endforelse
                        <x-suggest.field name="sources" />
                    </p>
                </x-ui.section>
            @else
                {{-- no biography yet: the edit mode can write one, and a suggestion can bring one --}}
                <div x-show="$store.edit.on || $store.suggest.on" x-cloak data-edit-block>
                    <x-ui.section title="{{ __('زندگی‌نامه و کارنامه') }}" field="bio">
                        <p class="text-sm text-muted">{{ __('ثبت نشده') }} <x-edit.pencil :editor="$bioEditor" /></p>
                    </x-ui.section>
                </div>
            @endif

            {{-- with neither list the two show in the suggestion mode, each with its ✎ (step 14.689) --}}
            @php
                $institutions = $cataloger->metadata['institutions'] ?? [];
                $majorCatalogs = $cataloger->metadata['major_catalogs'] ?? [];
            @endphp
            <div class="grid md:grid-cols-2 gap-8" @if(empty($institutions) && empty($majorCatalogs)) x-show="$store.suggest.on" x-cloak @endif>
                <div @if(empty($institutions)) x-show="$store.suggest.on" x-cloak @endif>
                    <x-ui.section title="{{ __('نهادهای محل خدمت') }}" field="institutions">
                        <ul class="space-y-1 text-sm">
                            @forelse($institutions as $inst)
                                <li class="flex gap-2.5"><span class="mt-2 w-1.5 h-1.5 shrink-0 rotate-45 bg-gold" aria-hidden="true"></span><span class="text-ink">{{ \App\Support\Vocab::term($inst) }}</span></li>
                            @empty
                                <li class="text-muted">{{ __('ثبت نشده') }}</li>
                            @endforelse
                        </ul>
                    </x-ui.section>
                </div>
                <div @if(empty($majorCatalogs)) x-show="$store.suggest.on" x-cloak @endif>
                    <x-ui.section title="{{ __('فهرست‌های شاخص') }}" field="major_catalogs">
                        <ul class="space-y-1 text-sm">
                            @forelse($majorCatalogs as $catName)
                                <li class="flex gap-2.5"><span class="mt-2 w-1.5 h-1.5 shrink-0 rotate-45 bg-gold" aria-hidden="true"></span><span class="text-ink">{{ \App\Support\Vocab::term($catName) }}</span></li>
                            @empty
                                <li class="text-muted">{{ __('ثبت نشده') }}</li>
                            @endforelse
                        </ul>
                    </x-ui.section>
                </div>
            </div>

            <div class="inline-flex border border-line-strong rounded-sm overflow-hidden text-sm" role="tablist">
                <button type="button" role="tab" @click="activeTab = 'volumes'" :aria-selected="activeTab === 'volumes'"
                    :class="activeTab === 'volumes' ? 'bg-ink text-paper' : 'text-muted hover:text-ink'" class="px-4 py-1.5 transition cursor-pointer">
                    {{ __('فهرست‌ها') }} <span class="tabular-nums">{{ Num::num($catalogues->count() + $references->count()) }}</span>
                </button>
                <button type="button" role="tab" @click="activeTab = 'manuscripts'" :aria-selected="activeTab === 'manuscripts'"
                    :class="activeTab === 'manuscripts' ? 'bg-ink text-paper' : 'text-muted hover:text-ink'" class="px-4 py-1.5 transition cursor-pointer border-s border-line-strong">
                    {{ __('نسخه‌های فهرست‌شده') }} <span class="tabular-nums">{{ Num::num($manuscripts->total()) }}</span>
                </button>
            </div>

            <!-- TAB: VOLUMES -->
            <div x-show="activeTab === 'volumes'" @if($defaultTab !== 'volumes') style="display: none;" @endif>
                @if($volumes->isEmpty() && $references->isEmpty())
                    <p class="text-sm text-muted">{{ __('مجلدی برای این فهرست‌نگار ثبت نشده است.') }}</p>
                @elseif($volumes->isNotEmpty())
                    {{-- each printed catalogue once, with its cover, its page and the cataloger's volumes of it (step 13.109) --}}
                    <ul class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-x-6 gap-y-10" data-cataloger-catalogues>
                        @foreach($catalogues as $cat)
                            @php
                                $source = $cat['source'];
                                $first = $cat['volumes']->first();
                                $numbers = $cat['labels'];
                                $title = preg_replace('/\s*-\s*(?:جلد\s.*|[0-9۰-۹]+)$/u', '', $source->shown_title);
                                $years = $cat['volumes']->pluck('publication_year')->filter()->unique()->values();
                            @endphp
                            <li data-cataloger-catalogue>
                                @if($cat['linked'])<a href="{{ route('sources.show', $source->code) }}" class="group grid gap-2 content-start">@else<div class="grid gap-2 content-start">@endif
                                    <x-source.cover :source="$source" :title="$title" class="w-full {{ $cat['linked'] ? 'group-hover:-translate-y-1 transition duration-300 motion-reduce:transition-none' : '' }}" />
                                    <span class="text-sm font-bold text-ink leading-6 {{ $cat['linked'] ? 'group-hover:text-cinnabar transition' : '' }}">{{ $title }}</span>
                                    <x-source.translation :source="$source" class="text-xs leading-5" />
                                    <span class="text-[11px] text-muted leading-5">
                                        @if($first->library){{ $first->library->display_name }}@endif
                                        {{-- a book in one volume says none --}}
                                @if($numbers->isNotEmpty() && ! ($numbers->count() === 1 && in_array($numbers[0], ['1', 'اول'], true) && ($source->volumes_count ?? 1) <= 1))· {{ __($numbers->count() > 1 ? 'جلدهای :numbers' : 'جلد :numbers', ['numbers' => Num::digits($numbers->implode('، '))]) }}@endif
                                        @if($years->isNotEmpty())· {{ Num::digits($years->implode('، ')) }}@endif
                                    </span>
                                @if($cat['linked'])</a>@else</div>@endif
                            </li>
                        @endforeach
                    </ul>
                    {{-- the parts of volumes they wrote: one library's catalogue in a volume of several (step 13.150) --}}
                    @if($parts->isNotEmpty())
                        <x-ui.section title="{{ __('بخش‌ها') }}" :count="$parts->count()" class="mt-10">
                            <ul class="divide-y divide-line border-y border-line" data-cataloger-parts>
                                @foreach($parts as $part)
                                    <li class="py-2.5 text-sm" data-cataloger-part>
                                        <span class="font-bold text-ink">{{ Num::digits($part->shown_title) }}</span>
                                        <span class="text-xs text-muted">· {{ Num::digits($part->volume->shown_title) }}@if($part->pages_text) · {{ Num::digits($part->pages_text) }}@endif @if($part->manuscripts_count) · {{ Num::num($part->manuscripts_count) }} {{ __('نسخه') }} @endif</span>
                                    </li>
                                @endforeach
                            </ul>
                        </x-ui.section>
                    @endif
                @endif
                {{-- the bibliographies and books of lives they wrote, each with its cover and page (step 14.478, item 41) --}}
                @if($references->isNotEmpty())
                    <x-ui.section title="{{ __('کتاب‌شناسی‌ها و مآخذ') }}" :count="$references->count()" :class="$volumes->isNotEmpty() ? 'mt-10' : ''" data-cataloger-references>
                        <ul class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-x-6 gap-y-10">
                            @foreach($references as $source)
                                <li data-cataloger-reference>
                                    <a href="{{ route('sources.show', $source->code) }}" class="group grid gap-2 content-start">
                                        <x-source.cover :source="$source" :title="$source->shown_title" class="w-full group-hover:-translate-y-1 transition duration-300 motion-reduce:transition-none" />
                                        <span class="text-sm font-bold text-ink leading-6 group-hover:text-cinnabar transition">{{ $source->shown_title }}</span>
                                        <x-source.translation :source="$source" class="text-xs leading-5" />
                                        <span class="text-[11px] text-muted leading-5">
                                            {{ isset(\App\Models\Source::KIND_LABELS[$source->kind]) ? __(\App\Models\Source::KIND_LABELS[$source->kind]) : __('منبع') }}
                                            @if(($source->volumes_count ?? 1) > 1)· {{ Num::num($source->volumes_count) }} {{ __('جلد') }}@endif
                                        </span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </x-ui.section>
                @endif
            </div>

            <!-- TAB: MANUSCRIPTS -->
            <div x-show="activeTab === 'manuscripts'" @if($defaultTab !== 'manuscripts') style="display: none;" @endif>
                @if($manuscripts->isEmpty())
                    <p class="text-sm text-muted">{{ __('نسخه‌ای ثبت نشده است.') }}</p>
                @else
                    {{-- the copies they catalogued, in Fankha's order, as a file (backlog item 202) --}}
                    <div class="flex justify-end mb-3">
                        <x-export-menu route="page-list.export" :params="['list' => 'cataloger', 'cataloger' => $cataloger->id]" :total="$manuscripts->total()"
                            :note="trans_choice(':count نسخۀ نخست، به ترتیب همین فهرست.', min(auth()->check() ? \App\Support\SearchExport::MEMBER_LIMIT : \App\Support\SearchExport::GUEST_LIMIT, $manuscripts->total()), ['count' => Num::num(min(auth()->check() ? \App\Support\SearchExport::MEMBER_LIMIT : \App\Support\SearchExport::GUEST_LIMIT, $manuscripts->total()))])" />
                    </div>
                    <ul class="divide-y divide-line border-y border-line">
                        @foreach($manuscripts as $m)
                            @php $place = (new \App\Support\RecordSources($m->sourceEntries))->cards()->first(); @endphp
                            <li class="py-3 flex items-start gap-3">
                                <div class="min-w-0 flex-1">
                                    <a href="{{ route('manuscripts.show', $m) }}" class="font-naskh text-base font-bold text-ink hover:text-cinnabar transition">{{ $m->work?->shown_clean_title ?: ($m->work?->shown_title ?: __('نسخۀ خطی')) }}</a>
                                    <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted mt-0.5">
                                        <span>{{ __('از :author', ['author' => $m->work?->effective_author?->name ?? __('ناشناخته')]) }}</span>
                                        <span class="text-ink" title="{{ $m->libraryRecord?->display_name }}">{{ $m->libraryRecord?->short_name ?? \App\Support\Vocab::term($m->library) }}</span>
                                        @if($m->shelfmark)<span>{{ __('شمارۀ') }} <span dir="ltr">{{ $m->shownShelfmark() }}</span></span>@endif
                                        @if($place)<span>{{ $place->cardLabel($m) }}</span>@endif
                                    </div>
                                </div>
                                @if($viewer = $place?->viewer())
                                    <x-ui.btn size="sm" variant="ghost" @click="$dispatch('open-catalog-viewer', {{ \Illuminate\Support\Js::from($viewer) }})" title="{{ __('دیدن برگه در فهرست چاپی') }}">{{ __('برگه') }}</x-ui.btn>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if($manuscripts->hasPages())
                        <div class="pt-4">{{ $manuscripts->appends(request()->query())->links() }}</div>
                    @endif
                @endif
            </div>

            <!-- READINGS, RESEARCH NOTES, CONTRIBUTE and CORRECTION HISTORY, as on the other record pages (step 14.689) -->
            <x-suggest.readings />
            <x-suggest.notes type="cataloger" />
            <x-suggest.contribute type="cataloger" />
            <x-record-history :record="$cataloger" />
        </div>
    </div>

</div>

<!-- SUGGESTION DESK: per-field and general correction suggestions -->
<x-suggest.desk type="cataloger" :record="$cataloger" />
@endsection
