@extends('layouts.app')

@section('title', \App\Support\Seo::personTitle($person))
@section('meta_description', \App\Support\Seo::personDescription($person))
@section('og_type', 'profile')

@section('content')
@php
    // Show only tabs that have records; open on the one with data (or the one being paginated).
    $hasAuthored = $authoredWorks->total() > 0;
    $otherSaid ??= collect();
    $hasScribed = $scribedManuscripts->total() > 0 || $otherSaid->isNotEmpty();
    // Works this person translated, had dedicated to them, commissioned…: one tab per role that has any
    $workRoleGroups = $person->workRoles()->with('work')->orderBy('id')->limit(1000)->get()
        ->filter(fn ($r) => $r->work)
        ->sortBy(fn ($r) => array_search($r->role, array_keys(\App\Models\WorkPerson::ROLES), true))
        ->groupBy('role');
    $tabs = array_filter([
        'authored' => $hasAuthored ? __('آثار') : null,
        'scribed' => $hasScribed ? __('نسخه‌های کتابت‌شده') : null,
    ]) + $workRoleGroups->mapWithKeys(fn ($rows, $role) => ['role-' . $role => __(\App\Models\WorkPerson::PERSON_TABS[$role] ?? $role)])->all();
    $defaultTab = $hasScribed && (! $hasAuthored || request()->has('manuscripts_page')) ? 'scribed' : ($hasAuthored ? 'authored' : (array_key_first($tabs) ?? 'authored'));
    // A link may name the tab to open on («?tab=role-dedicatee», from the insights page, step 14.119)
    $defaultTab = isset($tabs[request('tab')]) ? request('tab') : $defaultTab;
@endphp
@php
    use App\Support\Num;
    $worksTotal = $person->works_count ?? $authoredWorks->total();
    $scribedTotal = $person->scribed_manuscripts_count ?? $person->manuscripts_count ?? $scribedManuscripts->total();
    $roleRows = $person->manuscriptRoles()->with(['manuscript.work', 'manuscript.libraryRecord'])->latest('id')->limit(100)->get();
@endphp
<div x-data="{ activeTab: '{{ $defaultTab }}' }" class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

    <!-- Breadcrumb -->
    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        {{-- The tab of the search the person is found in (step 14.154) --}}
        @if($person->is_scribe && ! $person->is_author)
            <a href="{{ route('search', ['type' => 'scribes']) }}" class="hover:text-cinnabar">{{ __('کاتبان') }}</a>
        @else
            <a href="{{ route('search', ['type' => 'authors']) }}" class="hover:text-cinnabar">{{ __('پدیدآوران') }}</a>
        @endif
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold">{{ $person->tr('name') }}</span>
    </nav>

    <!-- PERSON HEADER -->
    <header class="text-center grid justify-items-center gap-2 pb-6">
        <p class="text-xs font-bold text-cinnabar">{{ __('شناسنامۀ شخص') }}</p>
        <h1 class="font-naskh text-[26px] sm:text-[38px] font-bold leading-[1.6] text-ink text-balance">
            <x-suggest.centered name="name">{{ $person->tr('name') }}</x-suggest.centered>
        </h1>
        @if($person->life_span)
            <p class="text-base text-muted">{{ $person->life_span }}</p>
        @endif
        <p class="text-xs text-muted" dir="ltr" @unless($person->transliteration) x-show="$store.suggest.on" x-cloak @endunless>
            <x-suggest.centered name="transliteration">{{ $person->transliteration ?? __('آوانگاری نام: —') }}</x-suggest.centered>
        </p>
        <div class="flex flex-wrap justify-center items-center gap-1.5 mt-1 text-sm" @if(empty($person->aliases)) x-show="$store.suggest.on" x-cloak @endif>
            <span class="text-muted text-xs">{{ __('نام‌های دیگر:') }}</span>
            {{-- Each other name with its transliteration and its own edit button; the last button adds a name (step 14.299) --}}
            @foreach($person->aliasItems() as $alias)
                <span class="inline-flex items-center gap-1">
                    <x-ui.chip>{{ $person->trAlias($alias['name']) }}@if($alias['transliteration']) <span class="text-[11px] text-muted" dir="ltr">({{ $alias['transliteration'] }})</span>@endif</x-ui.chip>
                    <x-suggest.field :name="\App\Suggestions\SuggestionRegistry::aliasName($alias['name'])" />
                </span>
            @endforeach
            <x-suggest.field :name="\App\Suggestions\SuggestionRegistry::ALIAS_NEW" />
        </div>
        {{-- Misspelt forms (backlog item 90): searchable, named once here, not listed with the other names --}}
        @if(! empty($person->wrong_names))
            <p class="suggest-row text-xs text-muted mt-1">{{ __('در برخی منابع به صورت :names آمده است.', ['names' => collect($person->wrong_names)->map(fn ($n) => '«' . $n . '»')->implode('؛ ')]) }} <x-suggest.field name="wrong_names" /></p>
        @else
            {{-- none yet: the field shows in suggestion mode (step 14.689) --}}
            <p class="text-xs text-muted mt-1" x-show="$store.suggest.on" x-cloak>{{ __('صورت نادرستی از نام ثبت نشده') }} <x-suggest.field name="wrong_names" /></p>
        @endif
        <div class="flex flex-wrap justify-center gap-1.5 mt-1">
            @if($person->is_author)<x-ui.chip tone="accent">{{ __('پدیدآور') }}</x-ui.chip>@endif
            @if($person->is_scribe || $scribedTotal > 0)<x-ui.chip>{{ __('کاتب') }}</x-ui.chip>@endif
            @if($person->is_translator)<x-ui.chip>{{ __('مترجم') }}</x-ui.chip>@endif
            @if($person->is_donor)<x-ui.chip>{{ __('واقف') }}</x-ui.chip>@endif
        </div>
        <x-bookmark :record="$person" class="mt-2" />
    </header>

    <div class="jadval" aria-hidden="true"></div>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <x-permalink :path="'/p/' . $person->id" title="{{ __('پیوند پایدار شخص') }}" />
            <x-suggest.toggle type="person" />
        </div>
        <span class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted">
            {{-- The person's records in the world's authority files: VIAF from Fihrist (step 14.522, backlog item 184) --}}
            {{-- each id is a field (authority_viaf…, step 14.689); a file the person has no id in shows in suggestion mode --}}
            @php $authorityLinks = collect($person->authorityLinks())->keyBy('key'); @endphp
            @foreach(\App\Models\Person::AUTHORITIES as $authorityKey => $authorityFile)
                @if($authority = $authorityLinks->get($authorityKey))
                    <span class="suggest-row">{{ __('شناسۀ :label:', ['label' => $authority['label']]) }} <a href="{{ $authority['url'] }}" class="font-mono text-ink hover:text-cinnabar underline decoration-dotted underline-offset-4" dir="ltr" target="_blank" rel="noopener" data-authority="{{ $authority['key'] }}" @if($authority['title']) title="{{ $authority['title'] }}" @endif>{{ $authority['id'] }}</a> <x-suggest.field :name="'authority_' . $authorityKey" /></span>
                @else
                    <span x-show="$store.suggest.on" x-cloak>{{ __('شناسۀ :label: ثبت نشده', ['label' => $authorityFile['label']]) }} <x-suggest.field :name="'authority_' . $authorityKey" /></span>
                @endif
            @endforeach
            <span>{{ __('شناسۀ فهارس:') }} <span class="font-mono text-ink font-bold">#{{ $person->id }}</span></span>
        </span>
    </div>

    <div class="grid gap-8 lg:grid-cols-[minmax(0,1fr)_280px] items-start">

        <!-- Summary column: first on phones -->
        <aside class="space-y-4 lg:order-last lg:sticky lg:top-24">
            <x-ui.card :framed="true">
                <x-ui.meta-list class="!grid-cols-[max-content_minmax(0,1fr)] !gap-y-2">
                    <x-ui.meta label="{{ __('سده') }}" field="century_hijri">{{ $person->centuries_text ?? __('نامشخص') }}</x-ui.meta>
                    {{-- The first century of a life in two centuries, for a person of no birth year (step 14.247): the field
                         had no button until step 14.689 --}}
                    @unless($person->birth_year_hijri)
                        <div class="contents" x-show="$store.suggest.on" x-cloak>
                            <x-ui.meta label="{{ __('نخستین سدۀ زندگی') }}" field="century_from" :empty="! $person->century_from">{{ Num::digits((string) $person->century_from) }}</x-ui.meta>
                        </div>
                    @endunless
                    {{-- The catalogue's own wording of the life, which the years are read from: shown to be corrected (step 14.293) --}}
                    <div class="contents" x-show="$store.suggest.on" x-cloak>
                        <x-ui.meta label="{{ __('تاریخ زندگی در فهرست') }}" field="life_dates_raw" :empty="! $person->life_dates_raw">{{ Num::digits((string) $person->life_dates_raw) }}</x-ui.meta>
                    </div>
                    <x-ui.meta label="{{ __('تولد') }}" field="birth_year_hijri" :empty="! $person->birth_year_hijri">{{ Num::digits($person->birth_year_hijri) }} {{ __('ق') }}</x-ui.meta>
                    <x-date-conflict-note type="person" :id="$person->id" field="birth" />
                    {{-- With no death date, the latest year a dated work or copy shows the person alive (step 14.172) --}}
                    @php $alive = $person->death_year_hijri ? null : \App\Support\DateEstimates\EstimateText::aliveIn($person->id); @endphp
                    <x-ui.meta label="{{ __('وفات') }}" field="death_year_hijri">
                        @if($person->death_year_hijri){{ Num::digits($person->death_year_hijri) }} {{ __('ق') }} <x-certainty :level="$person->death_certainty" :hedge="$person->death_hedge_raw" />@elseif($alive)<x-date-estimate :estimate="$alive" name="alive" />@else<span class="text-muted">{{ __('نامشخص') }}</span>@endif
                    </x-ui.meta>
                    @if($alive)<x-date-estimate-why :estimate="$alive" name="alive" />@endif
                    <x-date-conflict-note type="person" :id="$person->id" field="death" />
                    <x-ui.meta label="{{ __('وفات (میلادی)') }}" field="death_year_gregorian" :empty="! $person->death_year_gregorian">{{ Num::digits($person->death_year_gregorian) }} {{ __('م') }}</x-ui.meta>
                </x-ui.meta-list>
                @if($worksTotal || $scribedTotal)
                    <div class="mt-4 pt-3 border-t border-line grid grid-cols-2 gap-2 text-center">
                        <div>
                            <div class="font-naskh text-2xl font-bold text-cinnabar tabular-nums">{{ Num::num($worksTotal) }}</div>
                            <div class="text-xs text-muted">{{ __('اثر') }}</div>
                        </div>
                        <div>
                            <div class="font-naskh text-2xl font-bold text-cinnabar tabular-nums">{{ Num::num($scribedTotal) }}</div>
                            <div class="text-xs text-muted">{{ __('نسخۀ کتابت‌شده') }}</div>
                        </div>
                    </div>
                @endif
            </x-ui.card>
        </aside>

        <div class="min-w-0 space-y-10">
            <div @unless($person->bio_notes) x-show="$store.suggest.on" x-cloak @endunless>
            <x-ui.section title="{{ __('زندگی‌نامۀ کوتاه') }}" field="bio_notes" :lang="$person->bio_notes ? config('locales.default') : null">
                @if($person->bio_notes)
                    <p class="text-sm sm:text-[15px] text-ink leading-loose whitespace-pre-line max-w-[72ch]"@datalang(config('locales.default'))>{{ $person->bio_notes }}</p>
                @else
                    <p class="text-sm text-muted">{{ __('زندگی‌نامه‌ای ثبت نشده است.') }}</p>
                @endif
            </x-ui.section>
            </div>

            {{-- The periods of the person's life a reviewer entered: residence, study, teaching, travel, office (item 139, step 14.218) --}}
            @php $periods = $person->periods->load('sourceEntry.sourceItem.source', 'sourceEntry.source', 'sourceEntry.sourceVolume'); @endphp
            {{-- Empty, and no reviewer: a row of the contribution box, where a member suggests one (step 14.219) --}}
            @if($periods->isEmpty() && ! auth()->user()?->can('people.edit'))
                <x-suggest.contribute-item title="{{ __('دوره‌های زندگی') }}" label="{{ __('افزودن اقامت، تحصیل، تدریس، سفر یا منصب…') }}" :payload="['general' => true, 'relation' => 'period']"
                    hint="{{ __('اگر در منبعی دیده‌اید که این شخص از چه سالی تا چه سالی در شهری اقامت، تحصیل یا تدریس داشته، سفری کرده یا منصبی داشته است، با ذکر مأخذ بنویسید.') }}" />
            @endif
            @if($periods->isNotEmpty() || auth()->user()?->can('people.edit'))
                <x-ui.section title="{{ __('دوره‌های زندگی') }}" :count="$periods->count() ?: null" id="periods">
                    <x-slot:actions>
                        <button type="button" @click="$dispatch('suggest-field', { general: true, relation: 'period' })"
                            class="font-bold text-cinnabar hover:underline cursor-pointer">{{ __('+ پیشنهاد دوره') }}</button>
                    </x-slot:actions>
                    @if($periods->isNotEmpty())
                        <ul class="divide-y divide-line border-y border-line text-sm">
                            @foreach($periods as $period)
                                <li class="py-2">
                                    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                        <span class="text-xs font-bold text-cinnabar">{{ __($period->kind_label) }}</span>
                                        @if($period->place_name)<span class="font-semibold text-ink">{{ \App\Support\Vocab::term($period->place_name) }}</span>@endif
                                        <span class="tabular-nums text-ink">{{ Num::digits($period->date_text) }}@if($period->period_certainty) <span class="text-xs text-muted">({{ isset(\App\Models\PersonPeriod::CERTAINTIES[$period->period_certainty]) ? __(\App\Models\PersonPeriod::CERTAINTIES[$period->period_certainty]) : '' }})</span>@endif</span>
                                        @if($period->place && $period->place !== $period->place_name)<span class="text-xs text-muted">«{{ $period->place }}»</span>@endif
                                        {{-- a period wrongly recorded: its correction or removal is suggested from the row (step 14.689) --}}
                                        <button type="button" x-show="$store.suggest.on" x-cloak data-period-wrong="{{ $period->id }}"
                                            @click="$dispatch('suggest-field', @js(['general' => true, 'relation' => 'period_wrong', 'roleRowId' => $period->id]))"
                                            class="text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('پیشنهاد اصلاح یا حذف') }}</button>
                                    </div>
                                    @if($period->note || $period->source_text)
                                        {{-- The source links to the entry it was read from (step 14.668) --}}
                                        <p class="text-[13px] text-muted mt-0.5">{{ $period->note }}@if($period->note && $period->source_text) · @endif
                                            @if($period->source_text){{ __('مأخذ:') }} @if($sourceUrl = $period->sourceUrl())<a href="{{ $sourceUrl }}" class="text-cinnabar border-b border-cinnabar/40 hover:border-cinnabar transition" data-period-source>{{ Num::digits($period->source_text) }}</a>@else{{ Num::digits($period->source_text) }}@endif @endif</p>
                                    @endif
                                    @can('people.edit')
                                        <details class="mt-1" @if(old('period_form') === 'p' . $period->id) open @endif>
                                            <summary class="text-xs text-muted cursor-pointer hover:text-cinnabar">{{ __('ویرایش') }}</summary>
                                            <div class="mt-2 space-y-2">
                                                @include('people.partials.period-form', ['action' => route('admin.people.periods.update', [$person->id, $period->id]), 'period' => $period])
                                                <form method="POST" action="{{ route('admin.people.periods.destroy', [$person->id, $period->id]) }}" onsubmit="return confirm('{{ __('این دوره حذف شود؟') }}')">
                                                    @csrf @method('DELETE')
                                                    <x-ui.btn type="submit" size="sm" variant="ghost">{{ __('حذف این دوره') }}</x-ui.btn>
                                                </form>
                                            </div>
                                        </details>
                                    @endcan
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="text-sm text-muted">{{ __('دوره‌ای ثبت نشده است.') }}</p>
                    @endif
                    {{-- What the machine read in the biographies of the sources, for a reviewer to approve or reject (step 14.220) --}}
                    @can('people.edit')
                        @php $proposed = $person->proposedPeriods->load('sourceEntry.sourceItem.source', 'sourceEntry.source', 'sourceEntry.sourceVolume'); @endphp
                        @if($proposed->isNotEmpty())
                            <div class="mt-4 border border-dashed border-line-strong p-3 space-y-3">
                                <p class="text-xs font-bold text-muted">{{ __('پیشنهادهای هوشواره از زندگی‌نامه‌های منابع (:count): خوانندگان این‌ها را نمی‌بینند. مکان و سال‌ها را با متن بسنجید، درست کنید و ذخیره کنید، یا رد کنید.', ['count' => Num::num($proposed->count())]) }}</p>
                                @foreach($proposed as $proposal)
                                    <div class="space-y-1.5 text-sm">
                                        <p><span class="text-xs font-bold text-cinnabar">{{ __($proposal->kind_label) }}</span> <span class="font-semibold">{{ \App\Support\Vocab::term($proposal->place_name) }}</span>
                                            @if($proposal->date_text)<span class="tabular-nums">{{ Num::digits($proposal->date_text) }}</span>@endif</p>
                                        <p class="text-[13px] text-muted leading-6">«{{ $proposal->note }}» <span class="text-xs">(@if($sourceUrl = $proposal->sourceUrl())<a href="{{ $sourceUrl }}" class="text-cinnabar hover:underline" target="_blank" data-period-source>{{ $proposal->source_text }}</a>@else{{ $proposal->source_text }}@endif)</span></p>
                                        <details @if(old('period_form') === 'p' . $proposal->id) open @endif>
                                            <summary class="text-xs font-bold text-cinnabar cursor-pointer">{{ __('بازبینی و تأیید') }}</summary>
                                            <div class="mt-2">@include('people.partials.period-form', ['action' => route('admin.people.periods.update', [$person->id, $proposal->id]), 'period' => $proposal, 'submitLabel' => __('تأیید و ثبت دوره')])</div>
                                        </details>
                                        <form method="POST" action="{{ route('admin.people.periods.reject', [$person->id, $proposal->id]) }}">
                                            @csrf
                                            <x-ui.btn type="submit" size="sm" variant="ghost">{{ __('نادرست است، رد شود') }}</x-ui.btn>
                                        </form>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    @endcan
                    @can('people.edit')
                        <details class="mt-3" @if(old('period_form') === 'new') open @endif>
                            <summary class="text-sm font-semibold text-cinnabar cursor-pointer">{{ __('افزودن دوره') }}</summary>
                            <div class="mt-2">@include('people.partials.period-form', ['action' => route('admin.people.periods.store', $person->id), 'period' => null])</div>
                        </details>
                    @endcan
                </x-ui.section>
            @endif

            {{-- The city a nisba of the name points to (PersonOrigins, backlog item 137, step 14.291): read by rule, shown as such --}}
            @php $nisbaCities = \App\Support\PersonOrigins::fromName($person->name); @endphp
            @if($nisbaCities)
                <p class="text-sm text-muted" data-person-nisba>
                    <span class="text-xs font-bold text-cinnabar">{{ __('نسبت نام') }}</span>
                    <span class="text-ink">{{ implode('، ', array_map(fn ($c) => \App\Support\Vocab::term($c), $nisbaCities)) }}</span>
                    <span class="text-xs">{{ __('خوانده‌شده از نام، بی بازبینی. نسبت خاستگاه شخص یا خاندان اوست و گاه از پدر یا استاد است؛ زادگاه یا محل زندگی را نمی‌گوید.') }}</span>
                </p>
            @endif

            {{-- A record whose copies surely lie more than a lifetime apart (backlog item 125, step 14.430): its card in «تصحیح جمعی» --}}
            @if($person->isMixedScribe())
                @php $mixedReview = \App\Models\PersonReview::where('type', 'mixed')->where('key', 'person:' . $person->id)->whereIn('status', ['open', 'deferred'])->value('id'); @endphp
                <p class="text-sm text-muted" data-person-mixed>
                    <span class="text-xs font-bold text-amber-800 dark:text-amber-300">{{ __('چند کاتب هم‌نام؟') }}</span>
                    <span>{{ __('تاریخ نسخه‌هایی که به نام این شخص ثبت شده‌اند دست‌کم :years سال از هم دور است؛ بیش از عمر یک نفر. شاید چند کاتب هم‌نام در این رکورد آمده‌اند.', ['years' => Num::num($person->scribed_gap)]) }}</span>
                    @if($mixedReview)<a href="{{ route('contribute.show', ['mixed', $mixedReview]) }}" class="text-cinnabar hover:underline">{{ __('بگویید کدام نسخه‌ها از کس دیگری است') }}</a>@endif
                </p>
            @endif

            {{-- Where the person was and when, read from their dated copies and works that name a place (item 139, step 14.207) --}}
            @php $places = \App\Support\PersonPlaces::for($person); @endphp
            @if($places)
                <x-ui.section title="{{ __('حضور در شهرها') }}" :count="count($places)">
                    <p class="text-xs text-muted mb-3">{{ __('از محل و سالِ کتابت نسخه‌ها و تألیف آثار این شخص. نوشتۀ خود فهرست، اگر با نام شهر فرق دارد، کنار هر شاهد آمده است.') }}</p>
                    <ul class="divide-y divide-line border-y border-line text-sm">
                        @foreach($places as $place)
                            <li>
                                <details class="group">
                                    <summary class="flex flex-wrap items-baseline gap-x-3 gap-y-1 py-2 cursor-pointer list-none">
                                        <span class="font-semibold text-ink">{{ \App\Support\Vocab::term($place['place']) }}@if($place['kind']) <span class="text-xs font-normal text-muted">({{ $place['kind'] }})</span>@endif</span>
                                        <span class="tabular-nums text-ink">{{ Num::digits($place['from'] === $place['to'] ? $place['from'] : $place['from'] . '–' . $place['to']) }} {{ __('ق') }}</span>
                                        <span class="text-xs text-muted ms-auto">{{ trans_choice(':count شاهد', $place['count'], ['count' => Num::num($place['count'])]) }} <span aria-hidden="true" class="inline-block transition group-open:rotate-180">▾</span></span>
                                    </summary>
                                    <ul class="pb-3 ps-3 space-y-1 text-[13px]">
                                        @foreach($place['items'] as $item)
                                            <li><span class="tabular-nums">{{ Num::digits($item['years']) }}</span> · <span class="text-muted">{{ $item['what'] }}:</span> <a href="{{ $item['url'] }}" class="text-cinnabar hover:underline">{{ $item['title'] }}</a>@if($item['text']) <span class="text-muted">(«{{ $item['text'] }}»)</span>@endif</li>
                                        @endforeach
                                        @if($place['count'] > count($place['items']))
                                            <li class="text-muted">{{ trans_choice('و :count شاهد دیگر', $place['count'] - count($place['items']), ['count' => Num::num($place['count'] - count($place['items']))]) }}</li>
                                        @endif
                                    </ul>
                                </details>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.section>
            @endif

            @if(! $tabs)
                <p class="text-sm text-muted">{{ __('اثر یا نسخۀ کتابت‌شده‌ای برای این شخص ثبت نشده است.') }}</p>
            @endif

            @if(count($tabs) > 1)
                <div class="inline-flex flex-wrap border border-line-strong rounded-sm overflow-hidden text-sm" role="tablist">
                    @foreach($tabs as $tabKey => $tabLabel)
                        @php $tabCount = match ($tabKey) { 'authored' => $worksTotal, 'scribed' => $scribedTotal, default => $workRoleGroups[substr($tabKey, 5)]->count() }; @endphp
                        <button type="button" role="tab" @click="activeTab = '{{ $tabKey }}'" :aria-selected="activeTab === '{{ $tabKey }}'"
                            :class="activeTab === '{{ $tabKey }}' ? 'bg-ink text-paper' : 'text-muted hover:text-ink'" class="px-4 py-1.5 transition cursor-pointer @unless($loop->first) border-s border-line-strong @endunless">
                            {{ $tabLabel }} <span class="tabular-nums">{{ Num::num($tabCount) }}</span>
                        </button>
                    @endforeach
                </div>
            @endif

            <!-- TAB 1: AUTHORED WORKS -->
            @if($hasAuthored)
                <x-ui.section title="{{ __('آثار') }}" :count="$authoredWorks->total()" x-show="activeTab === 'authored'" :style="$defaultTab !== 'authored' ? 'display: none' : null">
                    {{-- The copies of the person's works, apart from those they wrote (backlog item 106) --}}
                    <x-slot:actions><x-list-stats.button param="author" :id="$person->id" /></x-slot:actions>
                    <x-list-stats.summary param="author" :id="$person->id" />
                    @if($authoredWorks->total() > 1)
                        <x-search.list-tools :params="['type' => 'works', 'author_id' => $person->id]" :total="$authoredWorks->total()" placeholder="{{ __('عنوان در آثار این پدیدآور…') }}" plural="{{ __('آثار') }}" />
                    @endif
                    <ul class="divide-y divide-line border-y border-line">
                        @foreach($authoredWorks as $work)
                            <li class="py-3">
                                <a href="{{ route('works.show', $work) }}" class="flex items-baseline gap-2 group">
                                    <span class="font-naskh text-base sm:text-lg font-bold text-ink group-hover:text-cinnabar transition">{{ $work->shown_title }}</span>
                                    <span class="leader" aria-hidden="true"></span>
                                    <span class="text-xs text-muted tabular-nums whitespace-nowrap">{{ trans_choice(':count نسخه', $work->manuscripts_count, ['count' => Num::num($work->manuscripts_count)]) }}</span>
                                </a>
                                <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted">
                                    {{-- the catalogue gave the work to this person with doubt (backlog item 18) --}}
                                    @if($work->pivot?->certainty)<span>{{ __('انتساب با تردید') }} <x-certainty :level="$work->pivot->certainty" :hedge="$work->pivot->hedge_raw" :title="__('انتساب اثر به او در فهرست با تردید آمده است')" /></span>@endif
                                    @if($work->effective_composition_year)<span>{{ __('تألیف :year ق', ['year' => Num::digits($work->effective_composition_year)]) }}</span>@endif
                                    @if($work->work_form)<span>{{ $work->work_form_label }}</span>@endif
                                    @foreach($work->subjects->take(2) as $s)<span>{{ $s->title }}</span>@endforeach
                                </div>
                                {{-- The parts of the work recorded as works of their own, with no author of their own: under it, and
                                     not among the person's works nor in their count (step 14.308) --}}
                                @foreach(\App\Support\WorkParts::inheritors($work, 'author') as $part)
                                    <a href="{{ route('works.show', $part) }}" class="mt-1.5 ps-4 flex items-baseline gap-2 text-sm group" data-inherited-part>
                                        <span class="text-xs text-muted whitespace-nowrap">{{ __('↲ بخشی از این اثر:') }}</span>
                                        <span class="font-naskh font-bold text-ink group-hover:text-cinnabar transition">{{ $part->shown_title }}</span>
                                        <span class="leader" aria-hidden="true"></span>
                                        <span class="text-xs text-muted tabular-nums whitespace-nowrap">{{ trans_choice(':count نسخه', $part->manuscripts_count, ['count' => Num::num($part->manuscripts_count)]) }}</span>
                                    </a>
                                @endforeach
                            </li>
                        @endforeach
                    </ul>
                    @if($authoredWorks->hasPages())
                        <div class="pt-4">{{ $authoredWorks->links() }}</div>
                    @endif
                </x-ui.section>
            @endif

            <!-- TAB 2: SCRIBED MANUSCRIPTS -->
            @if($hasScribed)
                <x-ui.section title="{{ __('نسخه‌های کتابت‌شده') }}" :count="$scribedManuscripts->total()" x-show="activeTab === 'scribed'" :style="$defaultTab !== 'scribed' ? 'display: none' : null">
                    <x-slot:actions><x-list-stats.button param="scribe" :id="$person->id" /></x-slot:actions>
                    <x-list-stats.summary param="scribe" :id="$person->id" />
                    @if($scribedManuscripts->total() > 1)
                        <x-search.list-tools :params="['type' => 'manuscripts', 'scribe_id' => $person->id]" :total="$scribedManuscripts->total()" placeholder="{{ __('عنوان یا کتابخانه در نسخه‌های این کاتب…') }}" />
                    @endif
                    <ul class="divide-y divide-line border-y border-line">
                        @foreach($scribedManuscripts as $ms)
                            <li class="py-3">
                                <a href="{{ route('manuscripts.show', $ms) }}" class="flex flex-wrap items-baseline gap-x-2 group">
                                    <span class="font-naskh text-base font-bold text-ink group-hover:text-cinnabar transition">{{ $ms->work?->shown_title ?? __('نسخۀ بی‌عنوان') }}</span>
                                    @if($ms->is_autograph)<x-ui.chip tone="good" class="!text-[11px]">{{ $ms->autograph_label }}</x-ui.chip>@endif
                                </a>
                                <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted">
                                    {{-- the catalogue named this person the scribe with doubt (backlog item 18) --}}
                                    @if($ms->pivot?->certainty)<span>{{ __('کاتب بودن او با تردید') }} <x-certainty :level="$ms->pivot->certainty" :hedge="$ms->pivot->hedge_raw" /></span>@endif
                                    @if($ms->work && $ms->work->author_id !== $person->id && $ms->work->author_label)<span>{{ __('از :author', ['author' => $ms->work->author_label]) }} <x-ui.life :person="$ms->work->effective_author" /></span>@endif
                                    <span class="text-ink" title="{{ $ms->libraryRecord?->display_name }}">{{ $ms->libraryRecord?->short_name ?? \App\Support\Vocab::term($ms->library) }}@if($ms->city)، {{ \App\Support\Vocab::term($ms->city) }}@endif</span>
                                    <span>{{ __('شمارۀ') }} @if($ms->shelfmark)<span dir="ltr">{{ $ms->shownShelfmark() }}</span>@else — @endif</span>
                                    @if($ms->copy_date_raw)<span>{{ __('کتابت') }} {{ Num::digits($ms->shown_copy_date) }}</span>@endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    @if($scribedManuscripts->hasPages())
                        <div class="pt-4">{{ $scribedManuscripts->links() }}</div>
                    @endif
                    {{-- copies whose scribe this person is by a saying of a source that is not in effect (step 14.924) --}}
                    @if($otherSaid->isNotEmpty())
                        <h3 class="mt-6 mb-1 text-sm font-bold text-ink">{{ __('به قولی دیگر، کاتب این نسخه‌ها') }}</h3>
                        <p class="text-xs text-muted mb-2">{{ __('منبعی این شخص را کاتب این نسخه‌ها گفته، ولی مقدار منتخب صفحۀ نسخه چیز دیگری است.') }}</p>
                        <ul class="divide-y divide-line border-y border-line" data-other-said>
                            @foreach($otherSaid as $ms)
                                <li class="py-3">
                                    <a href="{{ route('manuscripts.show', $ms) }}" class="flex flex-wrap items-baseline gap-x-2 group">
                                        <span class="font-naskh text-base font-bold text-ink group-hover:text-cinnabar transition">{{ $ms->work?->shown_title ?? __('نسخۀ بی‌عنوان') }}</span>
                                        <x-ui.chip class="!text-[11px]">{{ __('قول دیگر') }}</x-ui.chip>
                                    </a>
                                    <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted">
                                        <span class="text-ink" title="{{ $ms->libraryRecord?->display_name }}">{{ $ms->libraryRecord?->short_name ?? \App\Support\Vocab::term($ms->library) }}@if($ms->city)، {{ \App\Support\Vocab::term($ms->city) }}@endif</span>
                                        <span>{{ __('شمارۀ') }} @if($ms->shelfmark)<span dir="ltr">{{ $ms->shownShelfmark() }}</span>@else — @endif</span>
                                        @if($ms->copy_date_raw)<span>{{ __('کتابت') }} {{ Num::digits($ms->shown_copy_date) }}</span>@endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.section>
            @endif

            <!-- WORK ROLES: works this person translated, had dedicated to them, commissioned… (one tab each) -->
            @foreach($workRoleGroups as $role => $rows)
                <x-ui.section :title="__(\App\Models\WorkPerson::PERSON_TABS[$role] ?? $role)" :count="$rows->count()" x-show="activeTab === 'role-{{ $role }}'" :style="$defaultTab !== 'role-' . $role ? 'display: none' : null">
                    <ul class="divide-y divide-line border-y border-line">
                        @foreach($rows as $row)
                            <li class="py-3">
                                <a href="{{ route('works.show', $row->work) }}" class="flex items-baseline gap-2 group">
                                    <span class="font-naskh text-base sm:text-lg font-bold text-ink group-hover:text-cinnabar transition">{{ $row->work->shown_title }}</span>
                                    <span class="leader" aria-hidden="true"></span>
                                    <span class="text-xs text-muted tabular-nums whitespace-nowrap">{{ trans_choice(':count نسخه', $row->work->manuscripts_count, ['count' => Num::num($row->work->manuscripts_count)]) }}</span>
                                </a>
                                <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted">
                                    @if($row->work->author_label && $row->work->author_id !== $person->id)<span>{{ __('از :author', ['author' => $row->work->author_label]) }}</span>@endif
                                    <x-certainty :level="$row->certainty" :hedge="$row->hedge_raw" />
                                    @if($row->note)<span>{{ $row->note }}</span>@endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.section>
            @endforeach

            <!-- OTHER ROLES: manuscripts this person owned, endowed, corrected… -->
            @if($roleRows->isNotEmpty())
                <x-ui.section title="{{ __('نقش‌های دیگر در نسخه‌ها') }}" :count="$roleRows->count()">
                    <ul class="divide-y divide-line border-y border-line text-sm">
                        @foreach($roleRows as $row)
                            @continue(! $row->manuscript)
                            <li class="py-2.5 flex flex-wrap items-baseline justify-between gap-2">
                                <a href="{{ route('manuscripts.show', $row->manuscript) }}" class="font-semibold text-ink hover:text-cinnabar transition">
                                    {{ $row->manuscript->work?->shown_title ?? __('نسخه') }}
                                    <span class="font-normal text-muted">· {{ $row->manuscript->libraryRecord?->short_name ?? \App\Support\Vocab::term($row->manuscript->library) }} <span dir="ltr">{{ $row->manuscript->shownShelfmark() }}</span></span>
                                </a>
                                <span class="text-xs text-muted">{{ $row->role_label }}@if($row->note) · {{ $row->note }}@endif</span>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.section>
            @endif

            <!-- LIVES: his own life in the books of lives, tied from his works (step 14.83) -->
            <x-source.lives :person="$person" />

            <!-- MENTIONS: where the sources' texts name this person, the reverse of their links to him (step 13.136) -->
            {{-- by source, a few of each and a link to all; the list of one source when asked (step 14.698) --}}
            @php
                $mentionsSource = request()->filled('mentions_source') ? \App\Models\Source::where('code', request('mentions_source'))->first() : null;
                if ($mentionsSource) {
                    [$personMentions, $mentionsPages] = \App\Support\SourceMentions::paginate($person, 30, 'mentions', 'mentions', $mentionsSource->id);
                    [$mentionsMore, $mentionsTotal] = [[], null];
                } else {
                    [$personMentions, $mentionsMore] = \App\Support\SourceMentions::bySource($person, 5,
                        fn ($code) => request()->fullUrlWithQuery(['mentions_source' => $code, 'mentions' => null]) . '#mentions');
                    $mentionsPages = null;
                    $mentionsTotal = $personMentions->map(fn ($rows, $label) => $mentionsMore[$label]['total'] ?? $rows->count())->sum();
                }
            @endphp
            <x-source.mentions id="mentions" :mentions="$personMentions" :paginator="$mentionsPages" :more="$mentionsMore" :total="$mentionsTotal"
                :back="$mentionsSource ? request()->fullUrlWithQuery(['mentions_source' => null, 'mentions' => null]) . '#mentions' : null"
                title="{{ __('یادکرد در منابع') }}"
                note="{{ __('این یادکردها را ماشین یافته است، از روی نام و سال درگذشت، یا سطر نویسندۀ اثرهایش و کاتب نسخه‌هایش در فهرست‌ها، و ممکن است خطا داشته باشد.') }}" />

            <x-source.reader-links :record="$person" />

            <!-- READINGS: adopted, alternative and superseded readings from researchers -->
            <x-suggest.readings />

            <!-- RESEARCH NOTES: published notes and the invitation to add one -->
            <x-suggest.notes type="person" />

            <!-- CONTRIBUTE: the empty sections above, as invitations in one box (step 14.132) -->
            <x-suggest.contribute type="person" />

            <!-- CORRECTION HISTORY: approved suggestions that changed this record (backlog item 39) -->
            <x-record-history :record="$person" />
        </div>
    </div>

    <!-- SUGGESTION DESK: per-field and general correction suggestions -->
    <x-suggest.desk type="person" :record="$person" />

</div>
@endsection

@push('structured_data')
<x-seo.json-ld :data="\App\Support\Seo::personSchema($person)" />
<x-seo.json-ld :data="\App\Support\Seo::breadcrumbs([[$person->tr('name'), null]])" />
@endpush
