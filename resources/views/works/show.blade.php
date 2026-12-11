@extends('layouts.app')

@section('title', \App\Support\Seo::workTitle($work))
@section('og_type', 'book')

@section('content')
<div x-data="{ 
    qrModalOpen: false,
    copiedKey: null,
    copyText(text, key) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(() => {
                this.copiedKey = key;
                setTimeout(() => { if (this.copiedKey === key) this.copiedKey = null; }, 2500);
            });
        } else {
            const ta = document.createElement('textarea');
            ta.value = text;
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            this.copiedKey = key;
            setTimeout(() => { if (this.copiedKey === key) this.copiedKey = null; }, 2500);
        }
    },
    openQrModal() {
        this.qrModalOpen = true;
        this.$nextTick(() => {
            const canvas = document.getElementById('work-qr-canvas');
            if (canvas && window.QRCode) {
                window.QRCode.toCanvas(canvas, '{{ url('/w/' . $work->id) }}', {
                    width: 220,
                    margin: 1,
                    color: {
                        dark: '#241F1A',
                        light: '#FFFFFF'
                    }
                }, function (error) {
                    if (error) console.error(error);
                });
            }
        });
    },
    downloadQr() {
        const canvas = document.getElementById('work-qr-canvas');
        if (canvas) {
            const link = document.createElement('a');
            link.download = 'qrcode-work-{{ $work->id }}.png';
            link.href = canvas.toDataURL('image/png');
            link.click();
        }
    }
}" class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

    @php
        use App\Support\Num;
        // the record's sources (steps 13.2 and 13.4), all alike in the order of their rank; its Fankha entry gives the
        // addendum chip
        $sources = $work->sources();
        // the language of the cataloguer's words, for a page of another language (step 14.604)
        $dataLang = $sources->language();
        $fankha = $sources->primary();
        $bibliography = $sources->bibliography()->pluck('citation_text');
        $hasAltTitles = collect($work->alternative_titles ?? [])->contains(fn ($alt) => is_array($alt) && ! empty($alt['title']));
        // A part of another work reads the author, subject and language it lacks from that work (step 14.308)
        $wholes = \App\Models\Work::whereIn('id', \App\Support\WorkParts::wholeIds($work->id))->get();
        $authorFrom = $work->traitSource('author');
        $subjectFrom = $work->traitSource('subject');
        $languageFrom = $work->traitSource('language');
        $partCount = count(\App\Support\WorkParts::partIds($work->id));
        // The date of composition too (step 14.315); a part with a date of its own that differs from its whole's
        // shows the whole's beside it
        $dateFrom = $work->traitSource('composition');
        $datedWhole = $work->inherits('composition') ? null : $work->wholes()->first(fn ($w) => $w->hasOwn('composition'));
        $datedWhole = $datedWhole && $work->hasOwn('composition')
            && ($datedWhole->composition_date_raw ?: $datedWhole->composition_year_hijri) == ($work->composition_date_raw ?: $work->composition_year_hijri) ? null : $datedWhole;
    @endphp

    <!-- Breadcrumb -->
    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('search', ['type' => 'works']) }}" class="hover:text-cinnabar">{{ __('آثار') }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold truncate">{{ $work->primary_title }}</span>
    </nav>

    <!-- WORK HEADER -->
    <header class="text-center grid justify-items-center gap-2 pb-6">
        <p class="text-xs font-bold text-cinnabar">{{ __('شناسنامۀ اثر') }}</p>
        @if($wholes->isNotEmpty())
            <p class="text-sm text-muted" data-part-of>{{ __('بخشی از:') }}
                @foreach($wholes as $whole)<a href="{{ route('works.show', $whole) }}" class="font-bold text-ink border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ $whole->primary_title }}</a>@unless($loop->last)، @endunless @endforeach
            </p>
        @endif
        <h1 class="font-naskh text-[26px] sm:text-[38px] font-bold leading-[1.6] text-ink text-balance">
            <x-suggest.centered name="primary_title">{{ $work->primary_title }}</x-suggest.centered>
        </h1>

        @if($work->clean_title && $work->clean_title !== $work->primary_title)
            <p class="text-sm text-muted">{{ __('عنوان پیراسته:') }} <span class="text-ink">{{ $work->clean_title }}</span></p>
        @endif

        <p class="text-xs text-muted" dir="ltr" @unless($work->transliteration) x-show="$store.suggest.on" x-cloak @endunless>
            <x-suggest.centered name="transliteration">{{ $work->transliteration ?? __('آوانگاری عنوان: —') }}</x-suggest.centered>
        </p>

        <p class="text-base text-ink mt-1">
            <x-suggest.centered name="author_name">
            @if($authorFrom->authorEntries->count() > 1 || $authorFrom->authorEntries->contains(fn($e) => ! $e->person_id || $e->certainty) || ($authorFrom->has_other_authors && $authorFrom->authorEntries->isNotEmpty()))
                <x-contributors :entries="$authorFrom->authorEntries" :others="$authorFrom->has_other_authors" :life="true"
                    link-class="font-bold text-ink border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition" />
            @elseif($authorFrom->author)
                <a href="{{ route('people.show', $authorFrom->author) }}" class="font-bold text-ink border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ $authorFrom->author->tr('name') }}</a>
                <x-ui.life :person="$authorFrom->author" />
            @elseif($authorFrom->author_name)
                <span class="font-bold">{{ $authorFrom->author_name }}</span>
            @else
                <span class="text-muted">{{ __('پدیدآور ناشناخته') }}</span>
            @endif
            @if($work->inherits('author'))<x-work-inherited :from="$authorFrom" />@endif
            </x-suggest.centered>
        </p>
        {{-- A name the work was wrongly given, beside its author rather than only among the related people (step 14.506) --}}
        @php
            $falselyAttributed = $work->workPeople()->where('role', \App\Models\WorkPerson::FALSELY_ATTRIBUTED)->with('person')->get();
        @endphp
        @if($falselyAttributed->isNotEmpty())
            <p class="text-sm text-muted" data-falsely-attributed>{{ __('به نادرستی منسوب به') }}
                @foreach($falselyAttributed as $p)
                    @if($p->person)
                        <a href="{{ route('people.show', $p->person) }}" class="text-ink border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ $p->person->tr('name') }}</a>
                    @else
                        <span class="text-ink">{{ $p->name }}</span>
                    @endif
                    @unless($loop->last)، @endunless
                @endforeach
            </p>
        @endif

        <div class="flex flex-wrap justify-center gap-1.5 mt-2">
            @if($languageFrom->language_summary)<x-ui.chip>{{ \App\Support\Vocab::terms($languageFrom->language_summary) }}</x-ui.chip>@endif
            @if($work->work_form)<x-ui.chip>{{ $work->work_form_label }}</x-ui.chip>@endif
            @if($dateFrom->composition_year_hijri)
                <x-ui.chip>{{ __('تألیف :year ق', ['year' => Num::digits($dateFrom->composition_year_hijri)]) }}</x-ui.chip>
            @endif
            @foreach($subjectFrom->subjects ?? [] as $subj)
                <x-ui.chip :href="route('subjects.show', $subj)">{{ $subj->title }}</x-ui.chip>
            @endforeach
            @if($partCount)<x-ui.chip href="#relations" data-part-count>{{ trans_choice(':count بخش جدا', $partCount, ['count' => Num::num($partCount)]) }}</x-ui.chip>@endif
            @if($status = \App\Models\Work::ENTRY_STATUSES[$work->entry_status] ?? null)<x-ui.chip tone="accent" :title="__($status[1])">{{ __($status[0]) }}</x-ui.chip>@endif
            @if($work->has_autograph)<x-ui.chip tone="good">{{ __('نسخۀ اصل (دستخط مؤلف)') }}</x-ui.chip>@endif
            @if($fankha?->role === \App\Models\SourceEntry::ROLE_ADDENDUM)<x-ui.chip tone="accent" title="{{ __('این اثر در بخش استدراک مأخذ معرفی شده است') }}">{{ __('استدراک') }}</x-ui.chip>@endif
        </div>
        <x-bookmark :record="$work" class="mt-2" />
    </header>

    <div class="jadval" aria-hidden="true"></div>

    <!-- Quick actions: permalink, QR, suggestion mode; citing is on the source pages (step 14.390) -->
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <div class="inline-flex items-center gap-1 p-1 ps-2.5 rounded-sm bg-surface border border-line text-xs">
                <span class="text-muted select-none hidden sm:inline">{{ __('پیوند کوتاه:') }}</span>
                <a href="{{ url('/w/' . $work->id) }}" class="font-mono text-[11px] font-bold text-ink px-1.5 hover:text-cinnabar transition" dir="ltr" title="{{ __('پیوند پایدار اثر') }}">/w/{{ $work->id }}</a>
                <button type="button" @click="copyText('{{ url('/w/' . $work->id) }}', 'permalink')"
                    class="relative p-1.5 rounded-sm text-muted hover:text-cinnabar transition cursor-pointer" title="{{ __('رونوشت پیوند کوتاه') }}">
                    <svg x-show="copiedKey !== 'permalink'" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" /></svg>
                    <svg x-show="copiedKey === 'permalink'" x-cloak class="w-3.5 h-3.5 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" /></svg>
                    <span x-show="copiedKey === 'permalink'" x-cloak x-transition class="absolute -bottom-8 left-1/2 -translate-x-1/2 whitespace-nowrap px-2 py-0.5 rounded-sm bg-ink text-paper text-[10px] font-bold z-30 pointer-events-none">{{ __('رونوشت شد') }}</span>
                </button>
                <button type="button" @click="openQrModal()" class="p-1.5 rounded-sm text-muted hover:text-cinnabar transition cursor-pointer" title="{{ __('رمزینۀ QR اثر') }}">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z" /></svg>
                </button>
            </div>
            <x-suggest.toggle type="work" />
        </div>
        <span class="text-xs text-muted"><x-visit-count type="work" :id="$work->id" />{{ __('شناسۀ فهارس:') }} <span class="font-mono text-ink font-bold">#{{ $work->id }}</span></span>
    </div>

    <div class="grid gap-8 lg:grid-cols-[minmax(0,1fr)_280px] items-start">

        <!-- Summary column: first on phones, beside the details on wide screens -->
        <aside class="space-y-4 lg:order-last">
            <x-ui.card :framed="true" class="text-center sm:text-start">
                <div class="font-naskh text-4xl font-bold text-cinnabar leading-tight tabular-nums">{{ Num::num($work->manuscripts_count) }}</div>
                <div class="text-sm text-ink">{{ __('نسخۀ ثبت‌شده') }}</div>
                @if(! empty($work->copy_century_text))
                    <div class="text-xs text-muted mt-0.5">{{ Num::digits($work->copy_century_text) }}</div>
                @endif
                @if($earliest)
                    <a href="{{ route('manuscripts.show', $earliest) }}" class="block mt-3 pt-3 border-t border-line text-xs text-start group">
                        <span class="block text-muted">{{ __('کهن‌ترین نسخۀ تاریخ‌دار') }}</span>
                        <span class="block font-bold text-ink group-hover:text-cinnabar transition" title="{{ $earliest->libraryRecord?->display_name }}">
                            {{ $earliest->libraryRecord?->short_name ?? \App\Support\Vocab::term($earliest->library) ?? __('کتابخانۀ نامشخص') }}@if($earliest->shelfmark)، <span dir="ltr">{{ Num::digits($earliest->shelfmark) }}</span>@endif
                        </span>
                        <span class="block text-muted">{{ Num::digits($earliest->copy_date_raw ?: $earliest->copy_date_hijri_year . ' ' . __('ق')) }}</span>
                    </a>
                @endif
                <x-ui.btn href="#manuscripts" variant="primary" class="w-full mt-4">{{ __('فهرست نسخه‌ها') }}</x-ui.btn>
            </x-ui.card>

            <!-- Cited sources: bibliographies with a scanned page first, the union catalogue last -->
            <x-ui.card class="space-y-4">
                <div class="text-xs text-muted">{{ __('در مآخذ کتاب‌شناسی') }}</div>
                @php
                    // a cited page whose printed entry is on the card below needs no card of its own
                    $entryCards = $sources->cards()->reject(fn ($e) => $e->isMention());
                    $coveredPages = $entryCards->filter(fn ($e) => $e->sourceItem)->map(fn ($e) => [$e->sourceVolume?->facsimile_code, $e->volumeNumber(), $e->sourceItem->page_start, $e->sourceItem->page_end]);
                    $covered = fn ($vp) => $coveredPages->contains(fn ($c) => $c[0] === $vp['catalog'] && $c[1] === (int) $vp['volume'] && $vp['page'] >= $c[2] && $vp['page'] <= $c[3]);
                    $viewerPages = collect(\App\Support\BibliographyLinks::viewerPages($bibliography))->reject($covered);
                    // the printed catalogues of its copies that introduce the work (step 14.378)
                    $workCatalogues = \App\Support\WorkCatalogues::for($work);
                    // Fankha's card and text left out, but for its audience, when the reader sees the work in a bibliography
                    // or a catalogue (steps 14.376, 14.378 and 14.426)
                    $seesFirstHand = $viewerPages->isNotEmpty() || $workCatalogues->isNotEmpty() || $sources->seesFirstHand();
                    $visibility = \App\Support\SourceVisibility::forViewer();
                @endphp
                @foreach($viewerPages as $vp)
                    @php
                        // a page a page map placed (Sezgin's German pages, step 14.527): the cited page, and the image's beside it
                        $vpRef = Num::digits(__('ج :volume، :unit :page', ['volume' => $vp['volume'], 'unit' => __(config("bibliography.sources.{$vp['catalog']}.unit", 'ص')), 'page' => ($vp['cited'] ?? $vp['page'])])
                            . (isset($vp['printed']) ? " ({$vp['printed']})" : ''));
                        $vpField = \App\Suggestions\SuggestionRegistry::bibliographyPageName($vp);
                        $vpThumb = asset('storage/catalogs/' . $vp['catalog'] . '/v' . str_pad($vp['volume'], 2, '0', STR_PAD_LEFT) . '/p' . str_pad($vp['page'], 4, '0', STR_PAD_LEFT) . '.webp');
                    @endphp
                    <div class="space-y-2 pb-4 border-b border-line" data-viewer-card>
                        <div class="text-sm font-bold text-ink">{{ $vp['catalogName'] }}، {{ $vpRef }} @if(\App\Suggestions\SuggestionRegistry::bibliographyPageField($vpField))<x-suggest.field :name="$vpField" class="ms-1" />@endif</div>
                        <button type="button" @click="$dispatch('open-catalog-viewer', @js($vp))" class="block w-full group cursor-pointer" title="{{ __('دیدن برگه در :source', ['source' => $vp['catalogName']]) }}">
                            <div class="aspect-[16/9] lg:aspect-[4/3] overflow-hidden border border-line bg-white">
                                <img src="{{ $vpThumb }}" alt="{{ __('برگۀ :ref در :source', ['ref' => $vpRef, 'source' => $vp['catalogName']]) }}" loading="lazy" class="w-full h-full object-cover object-top group-hover:opacity-90 transition" onerror="this.closest('[data-viewer-card]').remove()">
                            </div>
                            <span class="block mt-1.5 text-xs font-semibold text-cinnabar">{{ __('دیدن برگه در :source', ['source' => $vp['catalogName']]) }}</span>
                        </button>
                        @if($vpText = \App\Support\PrintedPage::urlForViewer($vp))
                            <a href="{{ $vpText }}" class="inline-block text-xs text-muted hover:text-cinnabar" data-page-text>{{ __('متن صفحه ←') }}</a>
                        @endif
                    </div>
                @endforeach
                @php [$secondHandCards, $firstHandCards] = $visibility->filter($entryCards, $seesFirstHand)->partition(fn ($e) => $e->isSecondHand()); @endphp
                @foreach($firstHandCards as $entry)
                    <x-source.page-card :entry="$entry" :record="$work" />
                @endforeach
                @foreach($workCatalogues->take(3) as $group)
                    <x-source.work-catalogue :group="$group" />
                @endforeach
                @if($workCatalogues->count() > 3)
                    {{-- the rest of a much-copied work's catalogues folded, so the column stays short (step 14.379) --}}
                    <details class="group pb-4 border-b border-line" data-more-catalogues>
                        <summary class="flex items-center gap-1 cursor-pointer select-none text-xs text-muted hover:text-cinnabar transition list-none [&::-webkit-details-marker]:hidden">
                            <svg class="w-3 h-3 transition-transform group-open:rotate-90 rtl:-scale-x-100" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                            <span class="font-semibold">{{ __('فهرست‌های دیگر') }}</span>
                            <span class="text-[11px]">({{ trans_choice(':count فهرست', $workCatalogues->count() - 3, ['count' => Num::num($workCatalogues->count() - 3)]) }})</span>
                        </summary>
                        <div class="mt-3 space-y-4">
                            @foreach($workCatalogues->slice(3) as $group)
                                <x-source.work-catalogue :group="$group" />
                            @endforeach
                        </div>
                    </details>
                @endif
                @if($secondHandCards->isNotEmpty())
                    {{-- Fankha's own card folded under the others (backlog item 147) --}}
                    <x-source.secondary>
                        @foreach($secondHandCards as $entry)
                            <x-source.page-card :entry="$entry" :record="$work" />
                        @endforeach
                    </x-source.secondary>
                @endif
            </x-ui.card>
        </aside>

        <!-- Details -->
        <div class="min-w-0 space-y-10">
            <x-ui.section title="{{ __('مشخصات') }}">
                <x-ui.meta-list>
                    {{-- A work with no date shows its estimate, where there is one (step 14.170) --}}
                    @php
                        $composed = $dateFrom->composition_year_hijri || $dateFrom->composition_date_raw;
                        $compositionEstimate = $composed ? null : \App\Support\DateEstimates\EstimateText::for('work', $work->id, 'composition');
                    @endphp
                    <x-ui.meta label="{{ __('تاریخ تألیف') }}" field="composition_date_raw" :empty="! $composed && ! $compositionEstimate">
                        @if($composed)
                            {{ Num::digits($dateFrom->composition_date_raw ?: $dateFrom->composition_year_hijri . ' ' . __('ق')) }}
                            @if($work->inherits('composition'))<x-work-inherited :from="$dateFrom" />@endif
                        @elseif($compositionEstimate)
                            <x-date-estimate :estimate="$compositionEstimate" name="composition" />
                        @endif
                    </x-ui.meta>
                    @if($compositionEstimate)<x-date-estimate-why :estimate="$compositionEstimate" name="composition" />@endif
                    <x-date-conflict-note type="work" :id="$work->id" field="composition" />
                    @if($datedWhole)
                        <x-ui.meta label="{{ __('تاریخ تألیف اصل') }}">
                            {{ Num::digits($datedWhole->composition_date_raw ?: $datedWhole->composition_year_hijri . ' ' . __('ق')) }}
                            <x-work-inherited :from="$datedWhole" label="{{ __('اثر اصل') }}" />
                        </x-ui.meta>
                    @endif
                    <x-ui.meta label="{{ __('زبان') }}" field="language_summary" :empty="! $languageFrom->language_summary">{{ \App\Support\Vocab::terms($languageFrom->language_summary) }}@if($work->inherits('language')) <x-work-inherited :from="$languageFrom" />@endif</x-ui.meta>
                    <x-ui.meta label="{{ __('قالب') }}" field="work_form" :empty="! $work->work_form">{{ $work->work_form_label }}</x-ui.meta>
                    {{-- The subject is corrected like any field, its links with its wording (step 14.415); a wording the
                         site has no subject for is shown as it stands --}}
                    @php $linkedSubjects = $subjectFrom->subjects && $subjectFrom->subjects->count(); @endphp
                    <x-ui.meta label="{{ __('رده‌های موضوعی') }}" field="subject_summary" :empty="! $linkedSubjects && ! $subjectFrom->subject_summary">
                        @if($linkedSubjects)
                            @foreach($subjectFrom->subjects as $subj)
                                <a href="{{ route('subjects.show', $subj) }}" class="border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ $subj->title }}</a>@unless($loop->last)، @endunless
                            @endforeach
                        @else
                            {{ $subjectFrom->subject_summary }}
                        @endif
                        @if($work->inherits('subject')) <x-work-inherited :from="$subjectFrom" />@endif
                    </x-ui.meta>
                    {{-- Each other title has its own edit button; the row's own button adds a title (step 14.286) --}}
                    <x-ui.meta label="{{ __('عناوین دیگر') }}" :field="\App\Suggestions\SuggestionRegistry::ALT_TITLE_NEW" :empty="! $hasAltTitles">
                        @foreach($work->alternative_titles ?? [] as $alt)
                            @if(is_array($alt) && ! empty($alt['title']))
                                <span class="block">{{ $alt['title'] }}@if(! empty($alt['transliteration'])) <span class="text-xs text-muted" dir="ltr">({{ $alt['transliteration'] }})</span>@endif
                                    <x-suggest.field :name="\App\Suggestions\SuggestionRegistry::altTitleName($alt['title'])" class="ms-1" /></span>
                            @endif
                        @endforeach
                    </x-ui.meta>
                    <x-ui.meta label="{{ __('اهدا / به درخواست') }}" field="dedication" :empty="empty($work->dedication)">{{ $work->dedication }}</x-ui.meta>
                    <x-ui.meta label="{{ __('محل تألیف') }}" field="composition_place" :empty="empty($work->composition_place)">{{ $work->composition_place }}</x-ui.meta>
                </x-ui.meta-list>
            </x-ui.section>

            <!-- People connected with the work other than its authors: translators, dedicatees… -->
            <x-work-people :work="$work" />

            @if(! empty($work->description))
                @php
                    // the description in the page's language, where it has a translation of its present wording (step 14.664)
                    $translation = \App\Support\MachineTranslations::of($work, 'description', $dataLang);
                @endphp
                @if($translation)
                    <x-ui.section title="{{ __('معرفی اثر') }}" field="description"
                        :note="$translation->isReviewed() ? __('ترجمه از فارسی') : __('ترجمۀ ماشینی')"
                        :note-title="$translation->isReviewed() ? null : __('این متن را ماشین از فارسی ترجمه کرده و کسی آن را بازبینی نکرده است؛ مرجع، متن اصلی است.')">
                        <div class="text-ink text-sm sm:text-[15px] leading-loose text-justify whitespace-pre-line max-w-[72ch]" data-translation="{{ $translation->origin }}">{{ \App\Support\Verses::html($translation->value) }}</div>
                        <details class="mt-3 max-w-[72ch]" data-translation-source>
                            <summary class="cursor-pointer text-xs text-muted hover:text-ink">{{ __('متن اصلی به فارسی') }}</summary>
                            <div class="mt-2 text-ink text-sm leading-loose text-justify whitespace-pre-line"@datalang($dataLang)>{{ \App\Support\Verses::html($work->description) }}</div>
                        </details>
                    </x-ui.section>
                @else
                    <x-ui.section title="{{ __('معرفی اثر') }}" field="description" :lang="$dataLang">
                        <div class="text-ink text-sm sm:text-[15px] leading-loose text-justify whitespace-pre-line max-w-[72ch]"@datalang($dataLang)>{{ \App\Support\Verses::html($work->description) }}</div>
                    </x-ui.section>
                @endif
            @endif

            @php
                // Numbered incipits and explicits («آغاز ۱»، «آغاز ۲») stand for the main one; those of the parts («جلد دوم») follow it (backlog item 98)
                $excerpts = $work->excerpts()->whereNotNull('text')->get()->groupBy(fn ($e) => $e->kind . ($e->is_part ? '_part' : '_numbered'));
            @endphp
            @if(! empty($work->incipit_text) || ! empty($work->explicit_text) || $excerpts->isNotEmpty())
                <x-ui.section title="{{ __('آغاز و انجام') }}">
                    <div class="space-y-5">
                        @foreach(['incipit' => [__('آغاز'), 'incipit_text'], 'explicit' => [__('انجام'), 'explicit_text']] as $kind => [$kindLabel, $field])
                            @if($excerpts->has("{$kind}_numbered"))
                                @foreach($excerpts["{$kind}_numbered"] as $excerpt)
                                    <x-ui.quote :label="$excerpt->heading" :field="$loop->first ? $field : null" id="excerpt-{{ $excerpt->id }}">{{ trim($excerpt->text, "«» \t\n\r\0\x0B") }}</x-ui.quote>
                                @endforeach
                            @elseif(! empty($work->{$field}))
                                <x-ui.quote :label="$kindLabel" :field="$field">{{ trim($work->{$field}, "«» \t\n\r\0\x0B") }}</x-ui.quote>
                            @endif
                            @foreach($excerpts["{$kind}_part"] ?? [] as $excerpt)
                                <x-ui.quote :label="$excerpt->heading" id="excerpt-{{ $excerpt->id }}">{{ trim($excerpt->text, "«» \t\n\r\0\x0B") }}</x-ui.quote>
                            @endforeach
                        @endforeach
                    </div>
                </x-ui.section>
            @endif

            <!-- Sections hidden while empty: reachable in suggestion mode -->
            @php
                $emptySections = array_filter([
                    'description' => empty($work->description) ? __('معرفی اثر') : null,
                    'incipit_text' => empty($work->incipit_text) ? __('آغاز اثر') : null,
                    'explicit_text' => empty($work->explicit_text) ? __('انجام اثر') : null,
                    'print_info' => empty($work->print_info) ? __('چاپ‌ها و سوابق') : null,
                ]);
            @endphp
            @if($emptySections)
                <div x-show="$store.suggest.on" x-cloak class="p-4 border border-dashed border-cinnabar/40 bg-cinnabar/5 flex flex-wrap items-center gap-x-5 gap-y-2 text-xs">
                    <span class="text-muted font-semibold">{{ __('بخش‌های خالیِ این اثر:') }}</span>
                    @foreach($emptySections as $name => $label)
                        <span class="inline-flex items-center gap-1.5 font-bold text-ink">{{ $label }} <x-suggest.field :name="$name" /></span>
                    @endforeach
                </div>
            @endif

            @if(! empty($work->print_info))
                <x-ui.section title="{{ __('چاپ‌ها و سوابق') }}" field="print_info" :lang="$dataLang">
                    <div class="text-sm leading-loose text-ink whitespace-pre-line max-w-[72ch]"@datalang($dataLang)>{{ Num::digits($work->print_info) }}</div>
                </x-ui.section>
            @endif

            <!-- Fankha's bibliography of the work, then the work's places in the sources, Fankha last (step 13.4); a line
                 whose every place is on a card below shows only in suggestion mode (step 13.90), its note under that card -->
            <x-ui.section title="{{ __('مآخذ کتاب‌شناسی') }}" field="bibliography">
                <ul class="space-y-1 text-sm">
                    @foreach($sources->bibliography() as $bib)
                        @php $bibCovered = $sources->isCovered($bib); @endphp
                        <li class="flex gap-2.5 leading-relaxed" @if($bibCovered) x-show="$store.suggest.on" x-cloak data-covered-citation title="{{ __('نشانی‌های این سطر در سطرهای زیر آمده است') }}" @endif>
                            <span class="mt-2.5 w-1.5 h-1.5 shrink-0 rotate-45 bg-gold" aria-hidden="true"></span>
                            <span class="{{ $bibCovered ? 'text-muted' : 'text-ink' }}">{{ \App\Support\BibliographyLinks::html($bib->citation_text) }}</span>
                        </li>
                    @endforeach
                    @foreach($visibility->filter($sources->cards(), $seesFirstHand) as $entry)
                        {{-- Fankha's own place is on its folded card above, not in this list (backlog item 147) --}}
                        @continue($entry->isSecondHand())
                        @if($entry->isMention() && $entry->sourceItem)
                            {{-- named inside another work's entry: one line, never that entry's text (plan dharia-text) --}}
                            <li class="flex gap-2.5 leading-relaxed" data-machine-item="{{ $entry->reviewKey() }}" data-source-mention>
                                <span class="mt-2.5 w-1.5 h-1.5 shrink-0 rotate-45 bg-gold" aria-hidden="true"></span>
                                <span class="text-ink">{{ __('یاد شده در :source، :ref، ذیل', ['source' => $entry->sourceName(), 'ref' => \App\Support\Num::digits(__('ج :volume، :unit :page', ['volume' => $entry->volumeNumber(), 'unit' => __($entry->source?->unit === 'ستون' ? 'ستون' : 'ص'), 'page' => $entry->sourceItem->page_start]))]) }}
                                    <a href="{{ $entry->sourceItem->url() }}" class="text-cinnabar border-b border-cinnabar/40 hover:border-cinnabar transition">«{{ $entry->sourceItem->title }}»</a>@if($entry->sourceItem->entry_number) ({{ $entry->itemLabel() }})@endif
                                    @if($entry->isAwaitingReview())<x-ui.machine-badge class="ms-0.5" :text="$entry->machineNote()" :review="$entry->badgeReview()" />@endif
                                    @foreach($sources->notesFor($entry) as $note)<span class="block text-xs text-muted mt-0.5" data-citation-note>{{ __('یادداشت:') }} {{ \App\Support\Num::digits($note) }}</span>@endforeach
                                </span>
                            </li>
                            @continue
                        @endif
                        @php
                            $place = $entry->placeLabel(true);
                            $viewer = $entry->viewer();
                            $named = $entry->source?->title . ($entry->role !== \App\Models\SourceEntry::ROLE_ENTRY ? ' (' . $entry->roleLabel() . ')' : '');
                        @endphp
                        <li class="flex gap-2.5 leading-relaxed">
                            <span class="mt-2.5 w-1.5 h-1.5 shrink-0 rotate-45 bg-gold" aria-hidden="true"></span>
                            <span class="text-ink">{{ $named }}@if($place)، @if($viewer)<a href="#" @click.prevent="$dispatch('open-catalog-viewer', {{ \Illuminate\Support\Js::from($viewer) }})" title="{{ __('دیدن برگه در :source', ['source' => $entry->sourceName()]) }}" class="text-cinnabar border-b border-cinnabar/40 hover:border-cinnabar transition">{{ $place }}</a>@elseif($textPage = $entry->textPageUrl())<a href="{{ $textPage }}" title="{{ __('متن صفحه در :source', ['source' => $entry->sourceName()]) }}" class="text-cinnabar border-b border-cinnabar/40 hover:border-cinnabar transition" data-text-page>{{ $place }}</a>@else{{ $place }}@endif @endif
                                @if($entry->sourceItem)، <a href="{{ $entry->sourceItem->url() }}" class="text-cinnabar border-b border-cinnabar/40 hover:border-cinnabar transition">{{ $entry->itemLabel() }}</a>
                                    @if($entry->isAwaitingReview())<x-ui.machine-badge class="ms-0.5" :text="$entry->machineNote()" :review="$entry->badgeReview()" />@endif
                                @endif
                                @foreach($sources->notesFor($entry) as $note)<span class="block text-xs text-muted mt-0.5" data-citation-note>{{ __('یادداشت:') }} {{ \App\Support\Num::digits($note) }}</span>@endforeach</span>
                        </li>
                    @endforeach
                </ul>
            </x-ui.section>

            <!-- The text printed at each of those places, under one heading and in the same order -->
            @php
                // what the reader may not see is left out, and the heading with it when nothing is left (steps 14.376 and 14.426)
                $texts = $visibility->filter($sources->texts(), $seesFirstHand);
                [$secondHandTexts, $firstHandTexts] = $texts->partition(fn ($e) => $e->isSecondHand());
            @endphp
            @if($texts->isNotEmpty())
                <x-ui.section title="{{ __('متن مأخذ') }}">
                    <div class="space-y-6">
                        @foreach($firstHandTexts as $entry)
                            <x-source.text :entry="$entry" :record="$work" />
                        @endforeach
                        @if($secondHandTexts->isNotEmpty())
                            <x-source.secondary>
                                @foreach($secondHandTexts as $entry)
                                    <x-source.text :entry="$entry" :record="$work" />
                                @endforeach
                            </x-source.secondary>
                        @endif
                    </div>
                </x-ui.section>
            @endif

            <!-- Relations with other works (commentary on, translation of…) -->
            <x-record-relations :record="$work" />

            <!-- readers' links from the sources' text to this work (step 14.591) -->
            <x-source.reader-links :record="$work" />

            <x-suggest.readings />

            <!-- RESEARCH NOTES: published notes and the invitation to add one -->
            <x-suggest.notes type="work" />

            <!-- CONTRIBUTE: the empty sections above, as invitations in one box (step 14.132) -->
            <x-suggest.contribute type="work" />

            <!-- CORRECTION HISTORY: approved suggestions that changed this record (backlog item 39) -->
            <x-record-history :record="$work" />
        </div>
    </div>

    <!-- MANUSCRIPTS TABLE SECTION -->
    <x-ui.section id="manuscripts" title="{{ __('نسخه‌ها') }}" :count="$work->manuscripts_count">
        @if($work->manuscripts_count > 1)
            <x-search.list-tools :params="['type' => 'manuscripts', 'work_id' => $work->id]" placeholder="{{ __('کتابخانه، کاتب یا شماره در نسخه‌های این اثر…') }}" />
        @endif
        <x-slot:actions>
            <x-list-stats.button param="work" :id="$work->id" />
        @if(isset($sort) && $sort !== 'sequence')
                <span class="text-muted">{{ __('مرتب‌شده بر اساس:') }}</span>
                <span class="font-bold text-cinnabar">
                    @switch($sort)
                        @case('library') {{ __('کتابخانه') }} @break
                        @case('shelfmark') {{ __('شماره نسخه') }} @break
                        @case('scribe') {{ __('کاتب') }} @break
                        @case('date') {{ __('تاریخ کتابت') }} @break
                        @case('script') {{ __('نوع خط') }} @break
                        @case('folios') {{ __('تعداد برگ') }} @break
                        @default {{ $sort }}
                    @endswitch
                    ({{ $direction === 'asc' ? __('صعودی') : __('نزولی') }})
                </span>
                <a href="{{ route('works.show', array_merge(request()->except(['sort', 'direction', 'page']), ['id' => $work->getRouteKey()])) }}#manuscripts" class="text-muted hover:text-cinnabar underline">{{ __('بازنشانی ترتیب') }}</a>
        @endif
        </x-slot:actions>
        {{-- The summary of the work's copies (backlog item 106); a century or the autographs filter the list below --}}
        <x-list-stats.summary param="work" :id="$work->id" />

        {{-- The handwritten copies apart from the photographs and the descriptions possibly of a copy already listed (step 14.16) --}}
        @if(($copyCounts['photos_linked'] ?? 0) + ($copyCounts['photos_other'] ?? 0) + ($copyCounts['possibly_same'] ?? 0) > 0)
            <p class="mb-2 text-[13px] text-muted" data-copy-counts>
                {!! trans_choice(':count نسخۀ خطی', $copyCounts['copies'], ['count' => '<span class="font-bold text-ink">' . Num::num($copyCounts['copies']) . '</span>']) !!}
                @if($copyCounts['photos_linked']) · {!! trans_choice(':count عکسی از همین نسخه‌ها', $copyCounts['photos_linked'], ['count' => '<span class="font-bold text-ink">' . Num::num($copyCounts['photos_linked']) . '</span>']) !!}@endif
                @if($copyCounts['photos_other']) · {!! trans_choice(':count عکسیِ دیگر', $copyCounts['photos_other'], ['count' => '<span class="font-bold text-ink">' . Num::num($copyCounts['photos_other']) . '</span>']) !!}@endif
                @if($copyCounts['possibly_same']) · {!! trans_choice(':count معرفیِ احتمالاً تکراری', $copyCounts['possibly_same'], ['count' => '<span class="font-bold text-ink">' . Num::num($copyCounts['possibly_same']) . '</span>']) !!}@endif
            </p>
        @endif
        @if($showCopyFilters ?? false)
            @include('works.partials.copy-filters')
        @endif
        <div class="bg-surface border border-line">
            <div class="overflow-x-auto">
                <table class="w-full text-start text-xs sm:text-[13px] min-w-[640px]">
                    <thead class="text-muted border-b border-gold select-none">
                        @php
                            $renderSortHeader = function($col, $title, $align = 'right') use ($work, $sort, $direction) {
                                $isActive = ($sort === $col);
                                $nextDir = ($isActive && $direction === 'asc') ? 'desc' : 'asc';
                                $url = route('works.show', array_merge(request()->except(['page']), ['id' => $work->getRouteKey(), 'sort' => $col, 'direction' => $nextDir, 'page' => 1])) . '#manuscripts';

                                $html = '<a href="' . e($url) . '" class="inline-flex items-center gap-1.5 hover:text-cinnabar transition group ' . ($isActive ? 'text-cinnabar font-bold' : '') . '" title="' . e(__('مرتب‌سازی بر اساس :column', ['column' => $title])) . '">';
                                $html .= '<span>' . e($title) . '</span>';

                                if ($isActive) {
                                    $html .= $direction === 'asc'
                                        ? '<svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 15l7-7 7 7"/></svg>'
                                        : '<svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7"/></svg>';
                                } else {
                                    $html .= '<svg class="w-3 h-3 opacity-40 group-hover:opacity-100 shrink-0 transition" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4"/></svg>';
                                }

                                return $html . '</a>';
                            };
                        @endphp
                        <tr>
                            <th class="py-3 px-3 w-14 text-center font-semibold">{!! $renderSortHeader('sequence', __('ردیف'), 'center') !!}</th>
                            <th class="py-3 px-3 font-semibold">{!! $renderSortHeader('library', __('کتابخانه')) !!}</th>
                            <th class="py-3 px-3 font-semibold">{!! $renderSortHeader('shelfmark', __('شماره')) !!}</th>
                            <th class="py-3 px-3 font-semibold">{!! $renderSortHeader('scribe', __('کاتب')) !!}</th>
                            <th class="py-3 px-3 font-semibold">{!! $renderSortHeader('date', __('تاریخ کتابت')) !!}</th>
                            <th class="py-3 px-3 font-semibold">{!! $renderSortHeader('script', __('خط')) !!}</th>
                            <th class="py-3 px-3 font-semibold">{!! $renderSortHeader('folios', __('برگ')) !!}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line text-ink tabular-nums">
                        @forelse($manuscripts as $index => $ms)
                            <tr onclick="if (!window.getSelection().toString()) { if (event.ctrlKey || event.metaKey) { window.open('{{ route('manuscripts.show', $ms) }}', '_blank'); } else { window.location.href = '{{ route('manuscripts.show', $ms) }}'; } }"
                                onauxclick="if (event.button === 1) { window.open('{{ route('manuscripts.show', $ms) }}', '_blank'); }"
                                class="hover:bg-paper cursor-pointer transition">
                                <td class="py-2.5 px-3 text-center text-muted">{{ Num::num($manuscripts->firstItem() + $index) }}</td>
                                <td class="py-2.5 px-3">
                                    <a href="{{ route('manuscripts.show', $ms) }}" class="font-semibold hover:text-cinnabar" title="{{ $ms->libraryRecord?->display_name }}" onclick="event.stopPropagation()">{{ $ms->libraryRecord?->short_name ?? \App\Support\Vocab::term($ms->library) ?? __('نامشخص') }}</a>
                                    @if($ms->is_facsimile)<span class="ms-1 px-1.5 rounded-sm bg-paper border border-line text-[10px] font-semibold text-muted">{{ __('عکسی') }}</span>@endif
                                    @if($ms->city)<span class="block text-[11px] text-muted">{{ \App\Support\Vocab::term($ms->city) }}</span>@endif
                                    @if($ms->is_facsimile)<span class="block text-[11px] text-amber-800 dark:text-amber-300">{{ __('مادر:') }} {{ $ms->original_note ? Num::digits($ms->original_note) : __('نامعلوم') }}</span>@endif
                                </td>
                                <td class="py-2.5 px-3 font-semibold">
                                    @if($ms->shelfmark)<span dir="ltr">{{ Num::digits($ms->shelfmark) }}</span><x-series-mark :manuscript="$ms" />@else {{ __('بی‌شماره') }} @endif
                                    @if($ms->is_addendum_entry)
                                        <span class="block text-[10px] font-semibold text-muted" title="{{ __('معرفی‌شده در بخش استدراک، ج :volume ص :page', ['volume' => $ms->fankhaEntry?->volume_number, 'page' => $ms->fankhaEntry?->page_start]) }}">{{ __('استدراک') }}</span>
                                    @endif
                                    @if($ms->is_distinct_work)
                                        <span class="block text-[10px] font-semibold text-sky-700 dark:text-sky-300" title="{{ __('متنی جدا با همان عنوان (مدخل غیر همانند)') }}">{{ __('اثر متمایز') }}</span>
                                    @endif
                                </td>
                                <td class="py-2.5 px-3">
                                    @if($ms->scribe_name)
                                        {{ $ms->scribe_label }}
                                        <x-ui.life :person="$ms->scribe" />
                                        @if($ms->is_autograph)<span class="text-xs font-semibold text-emerald-700 dark:text-emerald-400 ms-1">({{ __('مؤلف') }}{{ $ms->autograph_hedge ? "، {$ms->autograph_hedge}" : "" }})</span>@endif
                                    @elseif($ms->is_autograph)
                                        <span class="text-emerald-700 dark:text-emerald-400">{{ $work->effective_author?->tr('name') ?? $work->effective_author_name ?? '' }} <span class="text-xs font-semibold">{{ __('(مؤلف)') }}</span></span>
                                    @else
                                        <span class="text-muted">{{ __('نامشخص') }}</span>
                                    @endif
                                </td>
                                <td class="py-2.5 px-3">
                                    @if($ms->copy_date_raw)
                                        {{ Num::digits($ms->copy_date_raw) }}
                                    @else
                                        <span class="text-muted">{{ __('نامشخص') }}</span>
                                    @endif
                                </td>
                                <td class="py-2.5 px-3">{{ \App\Support\Vocab::terms($ms->script_names) ?? '—' }}</td>
                                <td class="py-2.5 px-3">{{ $ms->folios ? Num::digits($ms->folios) : ($ms->pages ? Num::digits($ms->pages) . ' ' . __('ص') : '—') }}</td>
                            </tr>
                            @foreach($linkedCopies->get($ms->id, collect()) as $child)
                                @php $link = $copyLinks->links[$child->id]; $isPhoto = $child->is_facsimile || $link['type'] === 'facsimile_of'; @endphp
                                <tr class="bg-paper/60 text-[12px] text-muted" data-linked-copy="{{ $child->id }}">
                                    <td></td>
                                    <td colspan="6" class="py-1.5 px-3">
                                        <span aria-hidden="true">↲</span>
                                        <span class="px-1.5 rounded-sm border border-line text-[10px] font-semibold">{{ $isPhoto ? __('عکسی') : __('احتمالاً همان نسخه') }}</span>
                                        <a href="{{ route('manuscripts.show', $child) }}" class="font-semibold text-ink hover:text-cinnabar">{{ $child->libraryRecord?->short_name ?? \App\Support\Vocab::term($child->library) ?? __('نامشخص') }}@if($child->city)، {{ \App\Support\Vocab::term($child->city) }}@endif</a>
                                        · {{ __('شمارۀ') }} @if($child->shelfmark)<span dir="ltr">{{ Num::digits($child->shelfmark) }}</span>@else — @endif
                                        @if($child->catalog_citation) · {{ Num::digits(trim($child->catalog_citation, '[] ')) }}@endif
                                        @if($link['note'])<span class="block text-[11px]">{{ $link['note'] }}</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                        @empty
                            <tr>
                                <td colspan="7" class="py-8 text-center text-muted">{{ ($copyFilters ?? null)?->isEmpty() === false ? __('هیچ نسخه‌ای با این فیلترها نیست.') : __('هیچ نسخه‌ای برای این اثر ثبت نشده است.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if($manuscripts->hasPages())
                <div class="p-4 border-t border-line">
                    {{ $manuscripts->fragment('manuscripts')->links() }}
                </div>
            @endif
        </div>
    </x-ui.section>

    <!-- SUGGESTION DESK: per-field and general correction suggestions -->
    <x-suggest.desk type="work" :record="$work" />

    <!-- QR CODE MODAL DIALOG (Alpine.js) -->
    <div 
        x-show="qrModalOpen" 
        x-cloak
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm"
        style="display: none;">
        
        <div 
            @click.away="qrModalOpen = false"
            class="bg-surface w-full max-w-sm rounded-3xl p-6 sm:p-7 border border-line shadow-2xl space-y-5 text-center relative overflow-hidden">
            
            <div class="flex items-center justify-between pb-3 border-b border-line">
                <div class="flex items-center gap-2">
                    <span class="w-2 h-5 bg-cinnabar rounded-sm"></span>
                    <p class="font-bold text-base text-ink">{{ __('رمزینه هوشمند (QR Code) اثر') }}</p>
                </div>
                <button @click="qrModalOpen = false" class="text-stone-400 hover:text-stone-600 dark:hover:text-stone-200 text-lg leading-none cursor-pointer">✕</button>
            </div>

            <!-- QR Canvas Container -->
            <div class="flex flex-col items-center justify-center p-4 rounded-2xl bg-white border border-line shadow-inner">
                <canvas id="work-qr-canvas" class="max-w-full h-auto"></canvas>
            </div>

            <!-- Details -->
            <div class="space-y-1.5 text-start bg-paper p-3 rounded-2xl border border-stone-200/70 dark:border-stone-700/70 text-xs">
                <div class="flex justify-between items-center">
                    <span class="text-stone-400">{{ __('عنوان اثر:') }}</span>
                    <span class="font-bold text-cinnabar truncate max-w-[200px]">{{ $work->primary_title }}</span>
                </div>
                @if($work->effective_author || $work->effective_author_name)
                    <div class="flex justify-between items-center">
                        <span class="text-stone-400">{{ __('مؤلف:') }}</span>
                        <span class="font-bold text-ink truncate max-w-[200px]">{{ $work->effective_author?->tr('name') ?? $work->effective_author_name }}</span>
                    </div>
                @endif
                <div class="flex justify-between items-center pt-1.5 border-t border-stone-200/60 dark:border-stone-700/60">
                    <span class="text-stone-400">{{ __('پیوند پایدار:') }}</span>
                    <span class="font-mono text-[11px] font-bold text-ink" dir="ltr">{{ url('/w/' . $work->id) }}</span>
                </div>
            </div>

            <p class="text-[11px] text-muted leading-relaxed text-justify">
                {{ __('این بارکد را اسکن کنید تا صفحه شناسنامه کتاب‌شناختی این اثر مستقیماً روی تلفن همراه باز شود.') }}
            </p>

            <!-- Modal Actions -->
            <div class="pt-1 flex items-center justify-center gap-2">
                <button 
                    type="button" 
                    @click="downloadQr()"
                    class="px-4 py-2 rounded-xl bg-cinnabar hover:opacity-90 text-on-cinnabar text-xs font-bold transition flex items-center gap-1.5 shadow-sm cursor-pointer">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                    </svg>
                    <span>{{ __('ذخیره تصویر QR') }}</span>
                </button>
                <button 
                    type="button" 
                    @click="copyText('{{ url('/w/' . $work->id) }}', 'qr-modal');"
                    class="px-4 py-2 rounded-xl border border-line-strong hover:border-gold text-ink text-xs font-semibold transition cursor-pointer">
                    <span x-show="copiedKey !== 'qr-modal'">{{ __('کپی آدرس') }}</span>
                    <span x-show="copiedKey === 'qr-modal'" class="text-emerald-600 font-bold" style="display: none;">{{ __('کپی شد! ✓') }}</span>
                </button>
            </div>

        </div>
    </div>

</div>
@endsection

@php
    // the introduction the page shows: the work's own, else its Fankha entry where the reader may see it (step 14.539)
    // on a page that shows the description's translation, that is the introduction (step 14.664)
    $seoIntro = ($translation ?? null)?->value ?? $work->description ?? ($fankha && $visibility->shows($fankha->source, $seesFirstHand) ? $fankha->cleanEntryText() : null);
@endphp
@section('meta_description', \App\Support\Seo::workDescription($work, $seoIntro))

@push('structured_data')
<x-seo.json-ld :data="\App\Support\Seo::workSchema($work, $seoIntro)" />
<x-seo.json-ld :data="\App\Support\Seo::breadcrumbs([[$work->primary_title, null]])" />
@endpush

