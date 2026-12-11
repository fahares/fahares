@extends('layouts.app')

@section('title', __('کاوش و جست‌وجوی پیشرفته | فهارس'))
{{-- Every mix of query and filters is its own address, without end: the results are not indexed, their records are (item 72) --}}
@if(request()->query())
    @section('robots', 'noindex, follow')
@endif

@section('content')
@php use App\Support\Num; @endphp
<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-8">

    <!-- Search Header & Mode Bar -->
    <div class="bg-surface p-6 rounded-sm border border-line space-y-4">
        
        <form action="{{ route('search') }}" method="GET" class="space-y-4">
            <input type="hidden" name="type" id="search-type-input" value="{{ $type }}">

            <!-- Search bar -->
            <div class="relative flex items-center">
                <input 
                    type="text" 
                    name="q" 
                    value="{{ $query }}" 
                    placeholder="{{ __('عبارت مورد نظر برای کاوش...') }}"
                    class="w-full pr-10 sm:pr-12 pl-14 sm:pl-28 py-3.5 bg-paper text-ink placeholder:text-muted rounded-sm border border-line-strong focus:border-cinnabar focus:ring-4 focus:ring-cinnabar/15 text-base transition">
                
                <div class="absolute right-3.5 sm:right-4 text-muted pointer-events-none" aria-hidden="true">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                </div>

                {{-- On a phone only the arrow, so the placeholder fits whole --}}
                <button 
                    type="submit" aria-label="{{ __('جست‌وجو') }}"
                    class="absolute left-2 px-3.5 sm:px-5 py-2 bg-cinnabar hover:opacity-90 text-on-cinnabar font-semibold rounded-sm text-sm transition shadow flex items-center">
                    <span class="hidden sm:inline">{{ __('جست‌وجو') }}</span>
                    <svg class="w-4 h-4 sm:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 12H5m6-6-6 6 6 6"/></svg>
                </button>
            </div>
            {{-- The first line of the help, where the eye is when typing (step 14.472) --}}
            <div class="relative -mt-2 text-xs text-muted">
                {{ __('جهت جست‌وجوی عبارت دقیق (بدون موارد مشابه) از گیومه استفاده کنید.') }}
                <x-search-help class="inline-block" />
            </div>

            <!-- Search Controls: Scope Radios & Type Tabs -->
            <div class="flex flex-wrap items-center justify-between gap-4 pt-3 border-t border-line text-xs">
                
                <!-- Where the words are looked for: the three general scopes, or one field of the tab (backlog item 83) -->
                <label class="flex flex-wrap items-center gap-2 text-ink/80">
                    <span class="font-bold text-muted">{{ __('جست‌وجوی عبارت در:') }}</span>
                    <select name="scope" onchange="this.form.submit()" class="py-1 ps-2 pe-7 rounded-sm border border-line-strong bg-paper text-ink text-xs">
                        <option value="titles" @selected($scope === 'titles')>{{ __('فقط عنوان‌ها') }}</option>
                        <option value="titles_names" @selected($scope === 'titles_names')>{{ $type === 'manuscripts' ? __('عنوان‌ها و نام‌ها، شماره و کتابخانه') : __('عنوان‌ها و نام‌ها') }}</option>
                        <option value="all" @selected($scope === 'all')>{{ __('همۀ اطلاعات') }}</option>
                        @if($fieldScopes = \App\Http\Controllers\SearchController::FIELD_SCOPES[$type] ?? [])
                            <optgroup label="{{ __('فقط در') }}">
                                @foreach($fieldScopes as $key => [$scopeLabel])
                                    <option value="{{ $key }}" @selected($scope === $key)>{{ __($scopeLabel) }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                    </select>
                </label>

                <!-- Type Tabs -->
                {{-- On a phone the tabs wrap under «دامنه:», each label on one line --}}
                <div class="flex flex-wrap items-center gap-x-1 gap-y-1.5 sm:gap-2">
                    <span class="w-full sm:w-auto text-xs text-muted font-medium">{{ __('دامنه:') }}</span>
                    <button type="submit" onclick="document.getElementById('search-type-input').value='works'" 
                        class="px-2.5 sm:px-3 py-1 rounded-sm font-medium whitespace-nowrap transition {{ $type === 'works' ? 'bg-ink text-paper' : 'text-muted hover:text-ink' }}">
                        {{ __('آثار و عناوین') }}@isset($tabCounts['works']) <span class="text-[10px] opacity-75">({{ Num::num($tabCounts['works']) }})</span>@endisset
                    </button>
                    <button type="submit" onclick="document.getElementById('search-type-input').value='manuscripts'" 
                        class="px-2.5 sm:px-3 py-1 rounded-sm font-medium whitespace-nowrap transition {{ $type === 'manuscripts' ? 'bg-ink text-paper' : 'text-muted hover:text-ink' }}">
                        {{ __('نسخه‌های خطی') }}@isset($tabCounts['manuscripts']) <span class="text-[10px] opacity-75">({{ Num::num($tabCounts['manuscripts']) }})</span>@endisset
                    </button>
                    {{-- The people in two tabs (step 14.154); someone who is both is in both --}}
                    @foreach(['authors' => __('پدیدآوران'), 'scribes' => __('کاتبان')] as $peopleTab => $peopleLabel)
                        <button type="submit" onclick="document.getElementById('search-type-input').value='{{ $peopleTab }}'"
                            class="px-2.5 sm:px-3 py-1 rounded-sm font-medium whitespace-nowrap transition {{ $type === $peopleTab ? 'bg-ink text-paper' : 'text-muted hover:text-ink' }}">
                            {{ $peopleLabel }}@isset($tabCounts[$peopleTab]) <span class="text-[10px] opacity-75">({{ Num::num($tabCounts[$peopleTab]) }})</span>@endisset
                        </button>
                    @endforeach
                    {{-- The printed entries of the sources: al-Dhari'a… (backlog item 83, phase 7) --}}
                    <button type="submit" onclick="document.getElementById('search-type-input').value='sources'"
                        class="px-2.5 sm:px-3 py-1 rounded-sm font-medium whitespace-nowrap transition {{ $type === 'sources' ? 'bg-ink text-paper' : 'text-muted hover:text-ink' }}">
                        {{ __('در منابع') }}@isset($tabCounts['sources']) <span class="text-[10px] opacity-75">({{ Num::num($tabCounts['sources']) }})</span>@endisset
                    </button>
                </div>

                @if($results)
                    <div class="text-xs text-muted font-medium">
                        {{ trans_choice(':count نتیجه', $results->total(), ['count' => Num::num($results->total())]) }}
                    </div>
                @endif
            </div>

            {{-- Words searched each in its own field, all together with the words above (backlog item 83, step 14.100) --}}
            @if($fieldScopes = \App\Http\Controllers\SearchController::FIELD_SCOPES[$type] ?? [])
                @php $fieldTerms = $filters->get('fields') ?? []; @endphp
                <details class="text-xs" @if($fieldTerms) open @endif>
                    <summary class="cursor-pointer text-cinnabar hover:underline w-fit">{{ __('جست‌وجو در چند فیلد با هم') }}</summary>
                    <div class="mt-3 space-y-3">
                        <p class="text-muted">{{ __('هر عبارت فقط در فیلد خودش جست‌وجو می‌شود و نتیجه‌ها باید همه را داشته باشند، با عبارت جعبۀ بالا (اگر باشد).') }}</p>
                        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
                            @foreach($fieldScopes as $fieldKey => [$fieldLabel])
                                <label class="flex flex-col gap-1">
                                    <span class="font-bold text-muted">{{ __($fieldLabel) }}</span>
                                    <input type="text" name="f[{{ $fieldKey }}]" value="{{ $fieldTerms[$fieldKey] ?? '' }}" maxlength="100"
                                        class="py-1.5 px-2 rounded-sm border border-line-strong bg-paper text-ink text-sm focus:border-cinnabar">
                                </label>
                            @endforeach
                        </div>
                        <button type="submit" class="px-4 py-1.5 bg-cinnabar hover:opacity-90 text-on-cinnabar font-semibold rounded-sm">{{ __('جست‌وجو') }}</button>
                    </div>
                </details>
                @foreach($filters->broadFields() as $broadLabel)
                    <p class="text-xs text-amber-700 dark:text-amber-300">{{ __('عبارت «:label» بیش از :cap نتیجه دارد و فقط :cap نتیجۀ نخستش به کار رفت؛ عبارت دقیق‌تری بنویسید.', ['label' => $broadLabel, 'cap' => Num::num(\App\Support\FieldTerms::CAP)]) }}</p>
                @endforeach
            @endif

            <!-- Active filters, each with a way to remove it (App\Support\SearchFilters::active) -->
            @if($chips = $filters->active())
                <div class="flex flex-wrap items-center gap-2 pt-2 text-xs">
                    <span class="text-muted">{{ __('فیلترهای فعال:') }}</span>
                    @foreach($chips as [$chipLabel, $drop])
                        <a href="{{ \App\Support\SearchFilters::removeUrl($drop) }}"
                           class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-sm bg-cinnabar/5 text-cinnabar border border-cinnabar/30 hover:bg-cinnabar/10 transition">
                            <span>{{ $chipLabel }}</span>
                            <span class="font-bold" aria-label="{{ __('برداشتن') }}">✕</span>
                        </a>
                    @endforeach
                    <a href="{{ route('search', array_filter(['q' => $query, 'type' => $type, 'scope' => $scope, 'sort' => $sortKey ?: null])) }}" class="px-2.5 py-1 rounded-sm bg-red-50 dark:bg-red-950/40 text-red-600 dark:text-red-300 hover:underline">
                        {{ __('پاکسازی همه فیلترها ✕') }}
                    </a>
                </div>
            @endif
        </form>

    </div>

    <!-- Main Grid: Sidebar Filters + Results List -->
    {{-- Above filters and results, so a phone sees it first --}}
    @if($direct ?? null)
        <div class="mb-6">@include('search.direct-answer')</div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-4 gap-8">
        
        <!-- SIDEBAR FILTERS -->
        <aside class="space-y-6">
            
            @include('search.filters')

        </aside>

        <!-- RESULTS CONTENT -->
        <div class="lg:col-span-3 space-y-4 min-w-0">

            @if($results && $results->count() > 0)

                <!-- Results bar with share button -->
                <div class="flex flex-wrap items-center justify-between gap-3 text-sm"
                     x-data="{
                         copied: false,
                         copyLink() {
                             const url = window.location.href;
                             if (navigator.clipboard && navigator.clipboard.writeText) {
                                 navigator.clipboard.writeText(url).then(() => { this.copied = true; setTimeout(() => this.copied = false, 2500); });
                             } else {
                                 const ta = document.createElement('textarea');
                                 ta.value = url; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); document.body.removeChild(ta);
                                 this.copied = true; setTimeout(() => this.copied = false, 2500);
                             }
                         }
                     }">
                    <h2 class="rubric text-lg">
                        <span>{!! (fn ($n, $count) => match ($type) {
                            'works' => trans_choice(':count اثر', $n, $count),
                            'manuscripts' => trans_choice(':count نسخه', $n, $count),
                            'authors' => trans_choice(':count پدیدآور', $n, $count),
                            'scribes' => trans_choice(':count کاتب', $n, $count),
                            'sources' => trans_choice(':count مدخل', $n, $count),
                            default => trans_choice(':count نتیجه', $n, $count),
                        })($results->total(), ['count' => '<span class="tabular-nums">' . Num::num($results->total()) . '</span>']) !!}</span>
                        @if($query)<span class="font-sans text-sm font-normal text-muted">{!! __('برای «:query»', ['query' => '<span class="text-ink font-semibold">' . e($query) . '</span>']) !!}</span>@endif
                    </h2>
                    {{-- Order and page size (backlog item 83, phase 3); the other parameters of the search are kept --}}
                    <form method="GET" action="{{ route('search') }}" class="flex items-center gap-2 text-xs ms-auto">
                        @foreach(request()->except(['sort', 'per_page', 'page']) as $key => $value)
                            @foreach((array) $value as $v)
                                <input type="hidden" name="{{ $key }}{{ is_array($value) ? '[]' : '' }}" value="{{ $v }}">
                            @endforeach
                        @endforeach
                        <select name="sort" aria-label="{{ __('ترتیب نتایج') }}" onchange="this.form.submit()" class="py-1 ps-2 pe-7 rounded-sm border border-line-strong bg-paper text-ink text-xs">
                            <option value="">{{ $query !== '' ? __('مرتبط‌ترین') : __('ترتیب پیش‌فرض') }}</option>
                            @foreach(\App\Http\Controllers\SearchController::SORTS[$type] ?? [] as $key => [$label])
                                <option value="{{ $key }}" @selected($sortKey === $key)>{{ __($label) }}</option>
                            @endforeach
                        </select>
                        <select name="per_page" aria-label="{{ __('شمار در هر صفحه') }}" onchange="this.form.submit()" class="py-1 ps-2 pe-7 rounded-sm border border-line-strong bg-paper text-ink text-xs">
                            @foreach(\App\Http\Controllers\SearchController::PER_PAGE as $n)
                                <option value="{{ $n }}" @selected($perPage === $n)>{{ __(':n در صفحه', ['n' => Num::num($n)]) }}</option>
                            @endforeach
                        </select>
                    </form>
                    <x-ui.btn size="sm" @click="copyLink()">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.684 13.342C8.886 12.938 9 12.482 9 12c0-.482-.114-.938-.316-1.342m0 2.684a3 3 0 110-2.684m0 2.684l6.632 3.316m-6.632-6l6.632-3.316m0 0a3 3 0 105.367-2.684 3 3 0 00-5.367 2.684zm0 9.316a3 3 0 105.368 2.684 3 3 0 00-5.368-2.684z"/></svg>
                        <span x-show="!copied">{{ __('پیوند این جست‌وجو') }}</span>
                        <span x-show="copied" x-cloak class="text-emerald-600">{{ __('رونوشت شد') }}</span>
                    </x-ui.btn>
                    {{-- Kept on the desk, run again each morning for new results (step 14.569) --}}
                    @auth
                        @php
                            $savedParams = collect(request()->except(\App\Models\SavedSearch::DROPPED))
                                ->filter(fn ($v) => $v !== null && $v !== '' && $v !== [])->put('type', $type)->sortKeys()->all();
                            $savedId = \App\Models\SavedSearch::where('user_id', auth()->id())->get(['id', 'params'])->first(fn ($s) => $s->params == $savedParams)?->id;
                        @endphp
                        <div x-data="{ saved: @js((bool) $savedId), busy: false,
                                async save() {
                                    if (this.saved) { location.href = @js(route('desk', ['tab' => 'follows'])); return; }
                                    const title = prompt('{{ __('نام این جست‌وجو در میز کار:') }}', @js(\App\Models\SavedSearch::defaultTitle($type, $savedParams)));
                                    if (title === null) return;
                                    this.busy = true;
                                    const res = await fetch(@js(route('desk.searches.store')), { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) }, body: JSON.stringify({ params: @js($savedParams), title }) });
                                    this.busy = false;
                                    if (res.ok) this.saved = true; else alert('{{ __('ذخیره نشد؛ دوباره بکوشید.') }}');
                                } }">
                            <x-ui.btn size="sm" @click="save()" ::disabled="busy" data-save-search
                                      ::title="saved ? '{{ __('در میز کار، زبانۀ دنبال‌شده‌ها') }}' : '{{ __('نگه داشتن در میز کار؛ هر صبح نتیجه‌های تازه‌اش را خبر می‌دهیم') }}'">
                                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 00-4-5.7V5a2 2 0 10-4 0v.3A6 6 0 006 11v3.2a2 2 0 01-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                                <span x-text="saved ? '{{ __('ذخیره شده') }}' : '{{ __('ذخیرۀ جست‌وجو') }}'">{{ $savedId ? __('ذخیره شده') : __('ذخیرۀ جست‌وجو') }}</span>
                            </x-ui.btn>
                        </div>
                    @endauth
                    {{-- The results as a file, with the same filters and order (backlog item 83, phase 4) --}}
                    @php
                        $exportLimit = auth()->check() ? \App\Support\SearchExport::MEMBER_LIMIT : \App\Support\SearchExport::GUEST_LIMIT;
                        $exportUrl = fn ($format) => route('search.export', array_merge(request()->except(['page', 'per_page']), ['format' => $format]));
                    @endphp
                    <div class="relative" x-data="{ open: false }" @click.outside="open = false">
                        <x-ui.btn size="sm" @click="open = !open" ::aria-expanded="open">{{ __('خروجی') }}</x-ui.btn>
                        <div x-show="open" x-cloak class="absolute end-0 z-20 mt-1 w-60 bg-surface border border-line shadow-lg p-2 text-xs space-y-1">
                            <a href="{{ $exportUrl('xlsx') }}" rel="nofollow" class="block px-2 py-1.5 hover:bg-paper hover:text-cinnabar">{{ __('اکسل (xlsx)') }}</a>
                            <a href="{{ $exportUrl('csv') }}" rel="nofollow" class="block px-2 py-1.5 hover:bg-paper hover:text-cinnabar">CSV</a>
                            <p class="px-2 pt-1 border-t border-line text-muted leading-5">
                                {{ trans_choice(':count نتیجۀ نخست، با همین فیلترها و ترتیب.', min($exportLimit, $results->total()), ['count' => Num::num(min($exportLimit, $results->total()))]) }}
                                @guest {!! trans_choice(':link تا :count نتیجه.', \App\Support\SearchExport::MEMBER_LIMIT, ['link' => '<a href="' . e(route('login')) . '" class="text-cinnabar hover:underline">' . e(__('با ورود')) . '</a>', 'count' => e(Num::num(\App\Support\SearchExport::MEMBER_LIMIT))]) !!} @endguest
                            </p>
                            {{-- More than a file built here can hold: the whole list, built in the queue (backlog item 83) --}}
                            @auth
                                @if($results->total() > \App\Support\SearchExport::MEMBER_LIMIT)
                                    <form method="POST" action="{{ route('search.export.queue', request()->except(['page', 'per_page'])) }}" class="px-2 pt-2 border-t border-line space-y-1.5">
                                        @csrf
                                        <input type="hidden" name="total" value="{{ $results->total() }}">
                                        <p class="text-muted leading-5">{{ trans_choice('همۀ :count نتیجه در پس‌زمینه ساخته و پیوندش برایتان فرستاده می‌شود:', min($results->total(), \App\Support\SearchExport::QUEUED_LIMIT), ['count' => Num::num(min($results->total(), \App\Support\SearchExport::QUEUED_LIMIT))]) }}</p>
                                        <div class="flex gap-1.5">
                                            <x-ui.btn type="submit" size="sm" name="format" value="xlsx">{{ __('اکسل کامل') }}</x-ui.btn>
                                            <x-ui.btn type="submit" size="sm" name="format" value="csv">{{ __('CSV کامل') }}</x-ui.btn>
                                        </div>
                                    </form>
                                @endif
                            @endauth
                        </div>
                    </div>
                </div>

                {{-- Nothing with every word as typed: the results of fewer demands, said plainly (step 14.534) --}}
                @if($relaxed ?? null)
                    @php
                        $tabNames = ['works' => __('اثر'), 'manuscripts' => __('نسخه'), 'authors' => __('پدیدآور'), 'scribes' => __('کاتب'), 'sources' => __('مدخل در منابع')];
                        $fullElsewhere = collect($tabCounts ?? [])->except($type)->filter()->sortBy(fn ($n, $tab) => $tab === 'sources');
                    @endphp
                    <div class="mb-4 border border-line bg-paper px-4 py-3 text-sm space-y-2" data-relaxed="{{ $relaxed['kind'] }}">
                        <p>
                            @if($relaxed['kind'] === 'quotes')
                                {{ __('عبارت دقیق «:query» پیدا نشد. نتیجه‌ها همین واژه‌ها را دارند، نه لزوماً پشت سر هم.', ['query' => $query]) }}
                            @elseif($relaxed['strategy'] === 'last')
                                {!! __('با همۀ واژه‌های «:query» چیزی پیدا نشد. نتیجه‌ها :part را دارند و آن‌ها که بیشتر دارند، نخست آمده‌اند.', ['query' => e($query), 'part' => '<b>' . e(__('بخشی از واژه‌ها')) . '</b>']) !!}
                            @else
                                {!! __('برای «:query» چیزی پیدا نشد. نتیجه‌ها برای «:relaxed» است.', ['query' => e($query), 'relaxed' => '<span class="font-semibold">' . e($relaxed['query']) . '</span>']) !!}
                            @endif
                        </p>
                        @if($fullElsewhere->isNotEmpty())
                            <p class="flex flex-wrap gap-x-3 gap-y-1 text-xs">
                                <span class="text-muted">{{ __('همۀ واژه‌ها در زبانه‌های دیگر:') }}</span>
                                @foreach($fullElsewhere as $tab => $count)
                                    <a href="{{ route('search', ['q' => $query, 'type' => $tab, 'scope' => $scope]) }}" class="text-cinnabar hover:underline">{{ Num::num($count) }} {{ $tabNames[$tab] }} ←</a>
                                @endforeach
                            </p>
                        @endif
                        @if(! empty($suggestion))
                            <p class="text-xs">{!! __('آیا منظور شما :suggestion بود؟', ['suggestion' => '<a href="' . e(route('search', array_merge(request()->except(['page', 'q']), ['q' => $suggestion]))) . '" class="font-bold text-cinnabar hover:underline">«' . e($suggestion) . '»</a>']) !!}</p>
                        @endif
                    </div>
                @endif

                <div @if($searchLogId) data-search-log="{{ $searchLogId }}" data-click-url="{{ route('search.click') }}" @endif>
                @if($type === 'works')
                    <ul class="divide-y divide-line border-y border-line">
                        @foreach($results as $work)
                            <li class="py-4 space-y-1.5" data-pos="{{ ($results->currentPage() - 1) * $results->perPage() + $loop->iteration }}">
                                <div class="flex items-baseline gap-2">
                                    <a href="{{ route('works.show', $work) }}" class="font-naskh text-lg sm:text-xl font-bold text-ink hover:text-cinnabar transition leading-relaxed">@highlight($work->primary_title, $query)</a>
                                    <span class="leader hidden sm:block" aria-hidden="true"></span>
                                    <a href="{{ route('works.show', $work) }}#manuscripts" class="ms-auto sm:ms-0 text-xs text-muted tabular-nums whitespace-nowrap hover:text-cinnabar">{{ trans_choice(':count نسخه', $work->manuscripts_count, ['count' => Num::num($work->manuscripts_count)]) }}</a>
                                </div>
                                @if(($work->clean_title && $work->clean_title !== $work->primary_title) || ($work->match_reason ?? null))
                                    <div class="flex flex-wrap items-center gap-2 text-xs text-muted">
                                        @if($work->clean_title && $work->clean_title !== $work->primary_title)<span>@highlight($work->clean_title, $query)</span>@endif
                                        @if($work->match_reason ?? null)<x-ui.chip class="!text-[11px] !py-0">{{ $work->match_reason }}</x-ui.chip>@endif
                                    </div>
                                @endif
                                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[13px] text-ink/80">
                                    @if($work->effective_author)
                                        <span>{!! __('از :author', ['author' => '<a href="' . e(route('people.show', $work->effective_author)) . '" class="font-semibold text-ink hover:text-cinnabar">' . \App\Helpers\SearchHelper::highlight($work->effective_author->tr('name'), $query) . '</a>']) !!} <x-ui.life :person="$work->author" /></span>
                                    @elseif($work->effective_author_name)
                                        <span>{!! __('از :author', ['author' => '<span class="font-semibold text-ink">' . \App\Helpers\SearchHelper::highlight($work->effective_author_name, $query) . '</span>']) !!}</span>
                                    @else
                                        <span class="text-muted">{{ __('پدیدآور ناشناخته') }}</span>
                                    @endif
                                    @if($work->effective_composition_year)<span>{{ __('تألیف :year ق', ['year' => Num::digits($work->effective_composition_year)]) }}</span>
                                    @elseif($filters->get('estimates') && ($estimate = \App\Support\DateEstimates\EstimateText::for('work', $work->id, 'composition')))<span class="text-muted">{{ __('تألیف :year (تخمینی)', ['year' => Num::digits($estimate['text'])]) }}</span>@endif
                                    @if($work->work_form)<span>{{ $work->work_form_label }}</span>@endif
                                    @if($work->composition_place)<span>{{ $work->composition_place }}</span>@endif
                                    @if(! empty($work->copy_century_text))<span class="text-muted">{{ __('نسخه‌ها') }} {{ Num::digits($work->copy_century_text) }}</span>@endif
                                    @if($work->has_autograph)<x-ui.chip tone="good" class="!text-[11px] !py-0">{{ __('دستخط مؤلف') }}</x-ui.chip>@endif
                                </div>
                                @if($work->subjects->isNotEmpty() || $work->languages->isNotEmpty())
                                    <div class="text-xs text-muted">
                                        {{ $work->subjects->toBase()->map->title->merge($work->languages->map(fn ($l) => $l->tr('name')))->implode(' · ') }}
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>

                @elseif($type === 'manuscripts')
                    <ul class="divide-y divide-line border-y border-line">
                        @foreach($results as $ms)
                            <li class="py-4 space-y-1.5" data-pos="{{ ($results->currentPage() - 1) * $results->perPage() + $loop->iteration }}">
                                <div class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                    <a href="{{ route('manuscripts.show', $ms) }}" class="font-naskh text-lg font-bold text-ink hover:text-cinnabar transition leading-relaxed">@highlight($ms->work?->primary_title ?? __('نسخۀ بی‌عنوان'), $query)</a>
                                    @if($ms->is_autograph)<x-ui.chip tone="good" class="!text-[11px] !py-0">{{ $ms->autograph_label }}</x-ui.chip>@endif
                                    @if($ms->century_text)<span class="ms-auto text-xs text-muted whitespace-nowrap">{{ Num::digits($ms->century_text) }}</span>@endif
                                </div>
                                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[13px] text-ink/80">
                                    @if($ms->work?->effective_author)
                                        <span>{!! __('از :author', ['author' => '<a href="' . e(route('people.show', $ms->work->effective_author)) . '" class="font-semibold text-ink hover:text-cinnabar">' . \App\Helpers\SearchHelper::highlight($ms->work->effective_author->tr('name'), $query) . '</a>']) !!} <x-ui.life :person="$ms->work->author" /></span>
                                    @elseif($ms->work?->effective_author_name)
                                        <span>{!! __('از :author', ['author' => '<span class="font-semibold text-ink">' . \App\Helpers\SearchHelper::highlight($ms->work->effective_author_name, $query) . '</span>']) !!}</span>
                                    @endif
                                    <span><span class="font-semibold text-ink" title="{{ $ms->libraryRecord?->display_name }}">{{ $ms->libraryRecord?->short_name ?? \App\Support\Vocab::term($ms->library) ?? __('نامشخص') }}</span>@if($ms->city)، {{ \App\Support\Vocab::term($ms->city) }}@endif</span>
                                    <span>{{ __('شمارۀ') }} <span dir="ltr" class="font-semibold text-cinnabar">@highlight($ms->shelfmark ?? __('بی‌شماره'), $query)</span></span>
                                    @if($ms->scribe_name)
                                        <span>{{ __('کاتب:') }} @highlight($ms->scribe_label, $query) <x-ui.life :person="$ms->scribe" /></span>
                                    @elseif($ms->is_autograph)
                                        <span>{{ __('کاتب:') }} <span class="text-emerald-700 dark:text-emerald-300">{{ __('مؤلف') }}{{ $ms->autograph_hedge ? " ({$ms->autograph_hedge})" : "" }}</span></span>
                                    @endif
                                    @if($ms->copy_date_raw)
                                        <span>{{ __('کتابت') }} {{ Num::digits($ms->copy_date_raw) }}</span>
                                    @endif
                                    @if($ms->commissioned_by)<span>{{ __('به سفارش') }} {{ $ms->commissioned_by }}</span>@endif
                                    @if($ms->catalog_citation)<span class="text-muted" title="{{ __('شماره و ارجاع در فهرست اصلی کتابخانه') }}">{{ $ms->catalog_citation }}</span>@endif
                                </div>
                                @if(! empty($ms->incipit))
                                    <p class="text-[13px] text-ink/80 line-clamp-1 border-s-2 border-gold ps-3 font-naskh">
                                        <span class="font-sans text-xs font-bold text-cinnabar">{{ $ms->incipit_matches_work ? __('آغاز (برابر با اثر):') : __('آغاز:') }}</span>
                                        @highlight(Str::limit(trim($ms->incipit, "«» \t\n\r\0\x0B"), 110), $query)
                                    </p>
                                @endif
                                @if(! empty($ms->explicit))
                                    <p class="text-[13px] text-ink/80 line-clamp-1 border-s-2 border-line-strong ps-3 font-naskh">
                                        <span class="font-sans text-xs font-bold text-muted">{{ $ms->explicit_matches_work ? __('انجام (برابر با اثر):') : __('انجام:') }}</span>
                                        @highlight(Str::limit(trim($ms->explicit, "«» \t\n\r\0\x0B"), 110), $query)
                                    </p>
                                @endif
                                @php
                                    $msTags = array_filter([
                                        $ms->script_names ? __('خط :name', ['name' => \App\Support\Vocab::terms($ms->script_names)]) : null,
                                        $ms->extentLabel(false),
                                        $ms->has_author_marginalia ? __('حواشی مؤلف') : null,
                                        $ms->corrected_by_author ? __('تصحیح مؤلف') : ($ms->collated_with_author_copy ? __('مقابله با نسخۀ مؤلف') : ($ms->copied_from_author_copy ? __('از روی نسخۀ مؤلف') : null)),
                                        $ms->provenanceCount() ? __('مهر و تملک (:n)', ['n' => Num::digits($ms->provenanceCount())]) : null,
                                        $ms->is_illuminated ? __('مذهّب') : null,
                                        $ms->is_illustrated ? __('مصوّر') : null,
                                        $ms->is_corrected ? __('مصحَّح') : null,
                                        $ms->has_marginal_notes ? __('محشّی') : null,
                                    ]);
                                @endphp
                                @if($msTags)
                                    <div class="text-xs text-muted">{{ implode(' · ', $msTags) }}</div>
                                @endif
                            </li>
                        @endforeach
                    </ul>

                @elseif(in_array($type, ['authors', 'scribes'], true))
                    <ul class="divide-y divide-line border-y border-line">
                        @foreach($results as $person)
                            <li data-pos="{{ ($results->currentPage() - 1) * $results->perPage() + $loop->iteration }}">
                                <a href="{{ route('people.show', $person) }}" class="flex items-baseline gap-2 py-3 group">
                                    <span class="min-w-0">
                                        <span class="font-naskh text-lg font-bold text-ink group-hover:text-cinnabar transition">@highlight($person->tr('name'), $query)</span>
                                        <x-ui.life :person="$person" />
                                        @if($type === 'authors' && $filters->get('estimates') && ! $person->death_year_hijri && ($alive = \App\Support\DateEstimates\EstimateText::aliveIn($person->id)))<span class="text-xs text-muted">{{ __(':year (تخمینی)', ['year' => Num::digits($alive['text'])]) }}</span>@endif
                                        @if($person->transliteration)<span class="block text-[11px] text-muted" dir="ltr">{{ $person->transliteration }}</span>@endif
                                    </span>
                                    <span class="leader" aria-hidden="true"></span>
                                    {{-- An author by the works; a scribe by the copies and when they were made (step 14.155) --}}
                                    @if($type === 'scribes')
                                        <span class="text-xs text-muted tabular-nums whitespace-nowrap">@if($person->isMixedScribe())<span class="text-amber-800 dark:text-amber-300" title="{{ __('تاریخ نسخه‌های این رکورد بیش از یک عمر از هم دور است؛ شاید چند کاتب هم‌نام در آن آمده‌اند.') }}">{{ __('چند کاتب هم‌نام؟') }}</span> · @elseif($person->scribed_span){{ $person->scribed_span }} · @endif{{ trans_choice(':count نسخه', $person->manuscripts_count, ['count' => Num::num($person->manuscripts_count)]) }}@if($person->is_author) · {{ trans_choice(':count اثر', $person->works_count, ['count' => Num::num($person->works_count)]) }}@endif</span>
                                    @elseif($person->works_count || ! $person->manuscripts_count)
                                        <span class="text-xs text-muted tabular-nums whitespace-nowrap">{{ trans_choice(':count اثر', $person->works_count, ['count' => Num::num($person->works_count)]) }}</span>
                                    @endif
                                </a>
                            </li>
                        @endforeach
                    </ul>

                @elseif($type === 'sources')
                    @php
                        // The engine's marks (\x01…\x02) around the words found in the text, kept through the escaping (the
                        // title is shown from the record: the index holds its search variants); the engine
                        // counts the article «ال» as a word of its own, and marking it in every word is noise
                        $marked = fn (?string $text) => \App\Helpers\SearchHelper::marked(str_replace("\x01ال\x02", 'ال', e($text)));
                    @endphp
                    <ul class="divide-y divide-line border-y border-line">
                        @foreach($results as $item)
                            <li class="py-4 space-y-1.5" data-pos="{{ ($results->currentPage() - 1) * $results->perPage() + $loop->iteration }}">
                                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                    <a href="{{ $item->url() }}" class="font-naskh text-lg font-bold text-ink hover:text-cinnabar transition leading-relaxed">{{ $item->title ?: __('مدخل بی‌عنوان') }}</a>
                                    <span class="text-xs text-muted whitespace-nowrap">{{ $item->source?->short_name ?: $item->source?->title }}، {{ $item->placeLabel() }}</span>
                                </div>
                                <p class="text-[13px] text-ink/85 leading-7 font-naskh border-s-2 border-gold ps-3">
                                    {!! $item->snippet['text'] ?? null ? $marked($item->snippet['text']) : e(Str::limit($item->text, 260)) !!}
                                </p>
                                @if(($item->linked_works ?? collect())->isNotEmpty())
                                    <div class="flex flex-wrap items-center gap-2 text-xs">
                                        <span class="text-muted">{{ __('در فهارس:') }}</span>
                                        @foreach($item->linked_works as $linked)
                                            <a href="{{ route('works.show', $linked) }}" class="text-cinnabar hover:underline">{{ $linked->primary_title }}</a>@if(! $loop->last)<span class="text-muted">·</span>@endif
                                        @endforeach
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                </div>
                @if($searchLogId)
                    {{-- The rank of the first result opened, for the admin's search stats (backlog item 83) --}}
                    <script>
                        (() => {
                            const box = document.querySelector('[data-search-log]');
                            let sent = false;
                            const send = (e) => {
                                const item = !sent && e.target.closest('a') && e.target.closest('[data-pos]');
                                if (!item || !box.contains(item)) return;
                                sent = true;
                                const body = new FormData();
                                body.append('log', box.dataset.searchLog);
                                body.append('position', item.dataset.pos);
                                navigator.sendBeacon(box.dataset.clickUrl, body);
                            };
                            box.addEventListener('click', send);
                            box.addEventListener('auxclick', send);
                        })();
                    </script>
                @endif

                <div class="pt-6">
                    {{ $results->links() }}
                </div>
                @if(auth()->user()?->search_history)
                    <p class="pt-4 text-[11px] text-muted">{{ __('جست‌وجوهای شما برای بهتر شدن جست‌وجوی فهارس با حسابتان نگه داشته می‌شود.') }} <a href="{{ route('profile') }}#search-history" class="underline hover:text-cinnabar">{{ __('تنظیم') }}</a></p>
                @endif

            @elseif($engineDown ?? false)
                <div class="py-12 text-center space-y-3">
                    <p class="font-naskh text-2xl font-bold text-ink">{{ __('جست‌وجو موقتاً در دسترس نیست') }}</p>
                    <p class="text-sm text-muted max-w-md mx-auto leading-relaxed">{{ __('موتور جست‌وجو پاسخ نداد یا نمایۀ آن در حال ساخت است. چند دقیقۀ دیگر دوباره امتحان کنید؛ مرور با فیلترها بی‌عبارت جست‌وجو کار می‌کند.') }}</p>
                </div>
            @elseif(($direct ?? null) && ! $direct->isEmpty())
                {{-- The direct answer above is the result --}}
            @else
                <!-- No Results State -->
                <div class="py-12 text-center space-y-5">
                    <p class="font-naskh text-2xl font-bold text-ink">{{ __('نتیجه‌ای پیدا نشد') }}</p>

                    @php
                        $tabLabels = ['works' => __('اثر'), 'manuscripts' => __('نسخه'), 'authors' => __('پدیدآور'), 'scribes' => __('کاتب'), 'sources' => __('مدخل در منابع')];
                        // the records first; a word somewhere in a printed text last (step 14.534)
                        $elsewhere = collect($tabCounts ?? [])->except($type)->filter()->sortBy(fn ($n, $tab) => $tab === 'sources');
                    @endphp
                    @if($elsewhere->isNotEmpty())
                        <div class="flex flex-wrap justify-center gap-2 text-sm">
                            @foreach($elsewhere as $tab => $count)
                                <x-ui.btn :href="route('search', ['q' => $query, 'type' => $tab, 'scope' => $scope])">{{ __(':n :tab با این عبارت پیدا شد ←', ['n' => Num::num($count), 'tab' => $tabLabels[$tab]]) }}</x-ui.btn>
                            @endforeach
                        </div>
                    @endif

                    @if(! empty($suggestion))
                        <p class="text-sm text-ink/80">
                            {!! __('آیا منظور شما :suggestion بود؟', ['suggestion' => '<a href="' . e(route('search', array_merge(request()->except(['page', 'q']), ['q' => $suggestion]))) . '" class="font-bold text-cinnabar underline decoration-cinnabar/40 hover:decoration-cinnabar text-base">«' . e($suggestion) . '»</a>']) !!}
                        </p>
                    @endif

                    <p class="text-sm text-muted max-w-md mx-auto leading-relaxed">{{ __('املای واژه‌ها را بازبینی کنید، یا دامنۀ جست‌وجو و پالایه‌ها را تغییر دهید.') }}</p>
                    <x-ui.btn :href="route('search', ['type' => $type])">{{ __('همۀ موارد این بخش') }}</x-ui.btn>
                </div>
            @endif

        </div>

    </div>

</div>
@endsection
