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

