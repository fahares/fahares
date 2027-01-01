@extends('layouts.app')

@section('title', \App\Support\Seo::manuscriptTitle($manuscript))
@section('meta_description', \App\Support\Seo::manuscriptDescription($manuscript))
@section('og_type', 'article')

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
            const canvas = document.getElementById('manuscript-qr-canvas');
            if (canvas && window.QRCode) {
                window.QRCode.toCanvas(canvas, '{{ url('/m/' . $manuscript->id) }}', {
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
        const canvas = document.getElementById('manuscript-qr-canvas');
        if (canvas) {
            const link = document.createElement('a');
            link.download = 'qrcode-manuscript-{{ $manuscript->id }}.png';
            link.href = canvas.toDataURL('image/png');
            link.click();
        }
    }
}" class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

    @php
        use App\Support\Num;
        // the record's sources (steps 13.2 and 13.4), all alike in the order of their rank; its Fankha entry gives the
        // addendum chip
        $sources = $manuscript->sources();
        // the language of the cataloguer's words, for a page of another language (step 14.604)
        $dataLang = $sources->language();
        $fankha = $sources->primary();
        $libraryName = $manuscript->libraryRecord?->display_name ?? \App\Support\Vocab::term($manuscript->library) ?? __('کتابخانۀ نامشخص');
        $formerLocations = (array) ($manuscript->metadata['former_locations'] ?? []);
        // A photograph's mother, and what the record does not say that the mother does (step 14.16)
        ['chain' => $photoChain, 'mother' => $mother] = $manuscript->facsimileChain();
        $motherNote = $manuscript->original_note ?? collect($photoChain)->map(fn ($p) => $p->original_note)->filter()->last();
        $possiblySame = $manuscript->possiblySame();
        $motherLabel = $mother ? trim(($mother->libraryRecord?->tr('name') ?? \App\Support\Vocab::term($mother->library) ?? '') . ' ' . ($mother->shownShelfmark() ?? '')) : null;
        // The «مجموعه» the copy reads from: treatises bound together, two or more (backlog item 163, step 14.324)
        $volume = $manuscript->boundCollection();
        $fromMother = fn (?string $value) => $value !== null && $value !== ''
            ? '<span class="border-b border-dotted border-line-strong">' . e(Num::digits($value)) . '</span> <span class="text-[11px] text-muted">' . e(__('از نسخۀ مادر')) . '</span>'
            : null;
        $imageNote = ($researchNotes ?? collect())->firstWhere('field_name', 'image');
        // The parsed year adds nothing when the catalog text already shows it in digits
        $showParsedYear = $manuscript->copy_date_raw && $manuscript->copy_date_hijri_year
            && ! str_contains(strtr($manuscript->copy_date_raw, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']), (string) $manuscript->copy_date_hijri_year);
        $flags = [
            'is_autograph' => __('نسخۀ اصل (دستخط مؤلف)'),
            'has_author_marginalia' => __('حواشی به خط مؤلف'),
            'corrected_by_author' => __('مقابله یا تصحیح به دست مؤلف'),
            'collated_with_author_copy' => __('مقابله با نسخۀ مؤلف'),
            'copied_from_author_copy' => __('کتابت از روی نسخۀ مؤلف'),
            'is_illuminated' => __('تذهیب و سرلوح'),
            'is_illustrated' => __('نگاره و نقاشی'),
            'is_corrected' => __('تصحیح‌شده'),
            'has_marginal_notes' => __('حواشی (محشّی)'),
            'is_ruled' => __('جدول‌کشی'),
            'has_catchwords' => __('رکابه'),
            'is_collated' => __('مقابله و بلاغ'),
            'is_facsimile' => __('نسخۀ عکسی یا میکروفیلم'),
        ];
    @endphp

    <!-- Breadcrumb -->
    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('search', ['type' => 'manuscripts']) }}" class="hover:text-cinnabar">{{ __('نسخه‌ها') }}</a>
        <span aria-hidden="true">/</span>
        @if($manuscript->work)
            <a href="{{ route('works.show', $manuscript->work) }}" class="hover:text-cinnabar truncate max-w-xs">{{ $manuscript->work->shown_title }}</a>
            <span aria-hidden="true">/</span>
        @endif
        <span class="text-ink font-semibold">@if($manuscript->shelfmark)<span dir="ltr">{{ $manuscript->shownShelfmark() }}</span><x-series-mark :manuscript="$manuscript" />@else {{ __('شناسنامۀ نسخه') }} @endif</span>
    </nav>

    <!-- MANUSCRIPT HEADER -->
    <header class="text-center grid justify-items-center gap-2 pb-6">
        <p class="text-xs font-bold text-cinnabar">{{ __('شناسنامۀ نسخۀ خطی') }}</p>
        @if($manuscript->work)
            <h1 class="font-naskh text-[26px] sm:text-[36px] font-bold leading-[1.6] text-ink text-balance">
                <a href="{{ route('works.show', $manuscript->work) }}" class="hover:text-cinnabar transition">{{ $manuscript->work->shown_title }}</a>
            </h1>
            @if($manuscript->work->effective_author)
                <p class="text-sm text-ink">
                    {!! __('از :author', ['author' => '<a href="' . e(route('people.show', $manuscript->work->effective_author)) . '" class="font-bold border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">' . e($manuscript->work->effective_author->tr('name')) . '</a>']) !!}
                    <x-ui.life :person="$manuscript->work->effective_author" />
                    @if($manuscript->work->inherits('author'))<x-work-inherited :from="$manuscript->work->traitSource('author')" />@endif
                </p>
            @endif
        @endif
        <p class="mt-1 text-base sm:text-lg text-ink">
            <span class="font-bold">{{ $libraryName }}</span>@if($manuscript->city)<span class="text-muted">، {{ \App\Support\Vocab::term($manuscript->city) }}</span>@endif
            <span class="text-muted">·</span>
            <span class="font-bold text-cinnabar">{{ __('شمارۀ') }} @if($manuscript->shelfmark)<span dir="ltr">{{ $manuscript->shownShelfmark() }}</span><x-series-mark :manuscript="$manuscript" />@else — @endif</span>
        </p>
        <div class="flex flex-wrap justify-center gap-1.5 mt-2">
            @if($manuscript->copy_date_raw)<x-ui.chip>{{ __('کتابت :date', ['date' => Num::digits($manuscript->shown_copy_date)]) }}</x-ui.chip>@endif
            @if($manuscript->script_names)<x-ui.chip>{{ \App\Support\Vocab::terms($manuscript->script_names) }}</x-ui.chip>@endif
            @if($manuscript->is_autograph)<x-ui.chip tone="good">{{ $manuscript->autograph_label }}</x-ui.chip>@endif
            @if($manuscript->is_illuminated)<x-ui.chip tone="accent">{{ __('مذهّب') }}</x-ui.chip>@endif
            @if($manuscript->is_illustrated)<x-ui.chip tone="accent">{{ __('مصوّر') }}</x-ui.chip>@endif
            @if($manuscript->is_distinct_work)<x-ui.chip title="{{ __('این نسخه ذیل مدخلی «غیر همانند» آمده است: متنی جدا با همان عنوان') }}">{{ __('اثر متمایز') }}</x-ui.chip>@endif
            @if($fankha?->role === \App\Models\SourceEntry::ROLE_ADDENDUM)<x-ui.chip tone="accent" title="{{ __('این نسخه در بخش استدراک مأخذ معرفی شده است') }}">{{ __('استدراک') }}</x-ui.chip>@endif
            @if($manuscript->is_facsimile)<x-ui.chip title="{{ __('نسخۀ عکسی یا میکروفیلم') }}">{{ __('عکسی') }}</x-ui.chip>@endif
        </div>
        <x-bookmark :record="$manuscript" class="mt-2" />
    </header>

    {{-- A photograph and its mother, or a description possibly of another copy (step 14.16) --}}
    @if($mother || $manuscript->is_facsimile || $possiblySame)
        <div class="border border-line bg-paper px-4 py-3 text-sm leading-relaxed space-y-1.5" data-copy-link x-data>
            @if($mother)
                <p>{!! __('این نسخه عکسی یا میکروفیلمِ :copy است.', ['copy' => '<a href="' . e(route('manuscripts.show', $mother)) . '" class="font-semibold border-b border-line-strong hover:text-cinnabar">' . e(Num::digits($motherLabel)) . '</a>' . ($mother->city ? '<span class="text-muted">، ' . e(\App\Support\Vocab::term($mother->city)) . '</span>' : '')]) !!}
                    @if($photoChain)<span class="text-muted">{!! __('(از راه عکسیِ :copy)', ['copy' => '<a href="' . e(route('manuscripts.show', $photoChain[0])) . '" class="border-b border-line-strong hover:text-cinnabar">' . e(Num::digits(trim(\App\Support\Vocab::term($photoChain[0]->library ?? '') . ' ' . ($photoChain[0]->shownShelfmark() ?? '')))) . '</a>']) !!}</span>@endif
                    {{ __('آنچه این نسخه ندارد و با خط نقطه‌چین آمده، از آن نسخه است.') }}</p>
            @elseif($manuscript->is_facsimile)
                <p>{{ __('این نسخه عکسی یا میکروفیلم است. نسخۀ مادر:') }} <span class="font-semibold">{{ $motherNote ? Num::digits($motherNote) : __('نامعلوم') }}</span>
                    {{-- the mother as written here can be corrected, e.g. a shelfmark the catalogue printed wrongly (step 14.923) --}}
                    <x-suggest.field name="original_note" class="ms-1" />
                    @if($photoChain)<span class="text-muted">{!! __('(همان مادرِ عکسیِ :copy)', ['copy' => '<a href="' . e(route('manuscripts.show', $photoChain[0])) . '" class="border-b border-line-strong hover:text-cinnabar">' . e(Num::digits(trim(\App\Support\Vocab::term($photoChain[0]->library ?? '') . ' ' . ($photoChain[0]->shownShelfmark() ?? '')))) . '</a>']) !!}</span>@endif
                </p>
                @if($motherNote)
                    <button type="button" @click="$dispatch('suggest-field', { general: true, relation: 'manuscript_relation' })" class="text-[13px] font-bold text-cinnabar hover:underline cursor-pointer">{{ __('این نسخۀ مادر را در سامانه یافته‌اید؟') }}</button>
                @else
                    <button type="button" @click="$dispatch('suggest-field', { general: true })" class="text-[13px] font-bold text-cinnabar hover:underline cursor-pointer">{{ __('نسخۀ مادرش را می‌شناسید؟') }}</button>
                @endif
            @endif
            @if($possiblySame)
                <p>{!! __('بنا بر یادداشت «همان نسخه بالا» در مأخذ، این معرفی احتمالاً همان نسخۀ :copy است. تا روشن شدن آن، دو رکورد جدا مانده‌اند.', ['copy' => '<a href="' . e(route('manuscripts.show', $possiblySame)) . '" class="font-semibold border-b border-line-strong hover:text-cinnabar">' . e(Num::digits(trim(($possiblySame->libraryRecord?->tr('name') ?? \App\Support\Vocab::term($possiblySame->library) ?? '') . ' ' . ($possiblySame->shownShelfmark() ?? '')))) . '</a>']) !!}</p>
                {{-- One step for a reader who knows: a suggestion with the other copy already chosen, for the reviewers --}}
                @php $sameTarget = \App\Suggestions\SuggestionRegistry::describe($possiblySame) + ['id' => $possiblySame->id]; @endphp
                <div class="flex flex-wrap items-center gap-2 text-[13px]" data-same-answer>
                    <span class="text-muted">{{ __('شما می‌دانید؟') }}</span>
                    <button type="button" @click="$dispatch('suggest-field', { general: true, relation: 'duplicate', target: @js($sameTarget) })" class="px-2.5 py-1 rounded-sm border border-line-strong font-bold hover:text-cinnabar hover:border-cinnabar cursor-pointer">{{ __('یک نسخه‌اند') }}</button>
                    <button type="button" @click="$dispatch('suggest-field', { general: true, relation: 'manuscript_relation', role: 'distinct_from', target: @js($sameTarget) })" class="px-2.5 py-1 rounded-sm border border-line-strong font-bold hover:text-cinnabar hover:border-cinnabar cursor-pointer">{{ __('دو نسخۀ جدایند') }}</button>
                </div>
            @endif
        </div>
    @endif

    <div class="jadval" aria-hidden="true"></div>

    <!-- Quick actions: permalink, QR, digital image, suggestion mode; citing is on the source pages (step 14.390) -->
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <x-permalink :path="'/m/' . $manuscript->id" title="{{ __('پیوند پایدار نسخه') }}" qr-title="{{ __('رمزینۀ QR نسخه') }}" />
            {{-- A published digital image of this copy (research note), see <x-suggest.notes> --}}
            @if($imageNote)
                <x-ui.btn size="sm" href="#research-notes">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    {{ __('تصویر نسخه') }}
                </x-ui.btn>
            @elseif($imagesOnline = $manuscript->onlineRecord()['images'] ?? null)
                {{-- where the online catalogue says the copy's images are seen (step 14.655) --}}
                <x-ui.btn size="sm" :href="$imagesOnline" target="_blank" rel="noopener" data-online-images>
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    {{ str_contains($imagesOnline, 'vhmml') ? __('تصویر نسخه در vHMML ↗') : __('تصویر نسخه در کتابخانۀ دیجیتال ↗') }}
                </x-ui.btn>
            @endif
            <x-suggest.toggle type="manuscript" />
        </div>
        <span class="text-xs text-muted"><x-visit-count type="manuscript" :id="$manuscript->id" />{{ __('شناسۀ فهارس:') }} <span class="font-mono text-ink font-bold">#{{ $manuscript->id }}</span></span>
    </div>

    <div class="grid gap-8 lg:grid-cols-[minmax(0,1fr)_280px] items-start">

        <!-- Summary column: first on phones, beside the details on wide screens -->
        <aside class="space-y-4 lg:order-last">
            <x-ui.card :framed="true" class="space-y-3 text-sm">
                @if($manuscript->libraryRecord?->logo_url)
                    <!-- The holding library's emblem heads the card, as large as its file allows -->
                    <a href="{{ route('libraries.show', $manuscript->libraryRecord) }}" class="block hover:opacity-90 transition" tabindex="-1" aria-hidden="true">
                        <x-library-logo :library="$manuscript->libraryRecord" size="band" :decorative="true" />
                    </a>
                @endif
                <div>
                    <div class="text-xs text-muted">{{ __('محل نگهداری') }}</div>
                    @if($manuscript->libraryRecord || $manuscript->library_id)
                        <a href="{{ route('libraries.show', $manuscript->libraryRecord ?? $manuscript->library_id) }}" class="font-bold text-ink hover:text-cinnabar transition">{{ $libraryName }}</a>
                    @else
                        <span class="font-bold text-ink">{{ $libraryName }}</span>
                    @endif
                    {{-- the library and its city are corrected by the relation «منتقل شده یا شماره‌اش تغییر کرده» (step 14.689) --}}
                    <x-suggest.relation relation="relocated" hint="{{ __('پیشنهاد اصلاح محل نگهداری') }}" class="ms-1" />
                    @if($manuscript->city)<span class="block text-xs text-muted">{{ \App\Support\Vocab::term($manuscript->city) }}</span>@endif
                    {{-- the library's portal of digital copies (step 14.482, backlog item 7) --}}
                    @foreach($manuscript->libraryRecord ? \App\Support\ExternalLinks::of($manuscript->libraryRecord, 'portal') : [] as $portal)
                        <a href="{{ $portal['url'] }}" target="_blank" rel="noopener noreferrer external" title="{{ $portal['host'] }}" data-library-portal
                            class="mt-1.5 flex w-fit items-center gap-1 text-xs font-bold text-cinnabar hover:underline">
                            {{ $portal['label'] }}
                            <svg class="w-3 h-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                        </a>
                    @endforeach
                </div>
                <div>
                    {{-- an unnumbered copy says «بی‌شماره» alone, with no «شمارۀ نسخه» above it (step 14.744) --}}
                    @if($manuscript->shelfmark)<div class="text-xs text-muted">{{ __('شمارۀ نسخه') }}</div>@endif
                    <span class="font-naskh text-2xl font-bold text-cinnabar">@if($manuscript->shelfmark)<span dir="ltr">{{ $manuscript->shownShelfmark() }}</span><x-series-mark :manuscript="$manuscript" />@else {{ __('بی‌شماره') }} @endif</span>
                    <x-suggest.field name="shelfmark" class="ms-1" />
                    {{-- the number Fankha gave, where the printed catalogue gives another (step 14.554, backlog item 64) --}}
                    @foreach((array) ($manuscript->metadata['other_shelfmarks'] ?? []) as $other)
                        <div class="suggest-row text-xs text-muted">{{ __('شمارۀ دیگر:') }} <span class="text-ink font-semibold" dir="ltr">{{ \App\Support\ShownShelfmark::of($other['shelfmark'] ?? '', $manuscript->library, $manuscript->city) }}</span>@if(($other['in'] ?? null) === 'fankha') {{ __('(در فنخا)') }}@endif
                            @if($loop->last)<x-suggest.field name="other_shelfmarks" class="ms-1" />@endif</div>
                    @endforeach
                </div>
                @if($formerLocations)
                    <!-- Where the copy was before it moved or was renumbered (older catalogs cite these) -->
                    <div class="pt-3 border-t border-line text-xs text-muted space-y-0.5">
                        @foreach($formerLocations as $former)
                            <div>{{ __('نشانی پیشین:') }} <span class="text-ink font-semibold">{{ implode('، ', array_filter([\App\Support\Vocab::term($former['library'] ?? null), \App\Support\Vocab::term($former['city'] ?? null)])) ?: '—' }}، @if(isset($former['shelfmark'])){{ __('شمارۀ') }} <span dir="ltr">{{ \App\Support\ShownShelfmark::of($former['shelfmark'], $former['library'] ?? null, $former['city'] ?? null) }}</span>@else{{ __('بی‌شماره') }}@endif</span>@if($extent = \App\Support\FormerLocation::extent($former))<span>، {{ $extent }}</span>@endif @if(isset($former['catalog']))<span> ({{ __('در :catalog', ['catalog' => Num::digits($former['catalog'])]) }})</span>@endif</div>
                        @endforeach
                    </div>
                @endif
                @if($manuscript->work)
                    <x-ui.btn :href="route('works.show', $manuscript->work)" class="w-full">
                        {{ __('نسخه‌های دیگر این اثر') }}
                        @if($manuscript->work->manuscripts_count)<span class="text-muted font-normal">({{ Num::num($manuscript->work->manuscripts_count) }})</span>@endif
                    </x-ui.btn>
                @endif
            </x-ui.card>

            <!-- The copy's places in the sources (step 13.4), in the order of their rank: the library's catalogues first, Fankha, compiled from them, last -->
            <x-ui.card class="space-y-4">
                <div class="text-xs text-muted">{{ __('در مآخذ نسخه‌شناسی') }}</div>
                @php
                    // Fankha's own card folded under the printed catalogues' (backlog item 147), and left out, but for its
                    // audience, when the reader sees the copy in its catalogue (steps 14.376 and 14.426)
                    $seesFirstHand = $sources->seesFirstHand();
                    $visibility = \App\Support\SourceVisibility::forViewer();
                    [$secondHandGroups, $firstHandGroups] = $sources->cardGroups()
                        ->filter(fn ($g) => $visibility->shows($g['entries'][0]->source, $seesFirstHand))
                        ->partition(fn ($g) => $g['entries'][0]->isSecondHand());
                @endphp
                @foreach($firstHandGroups as $group)
                    @if($group['label'])
                        {{-- several pages of one volume (step 14.42) --}}
                        <div class="space-y-2 pb-4 border-b border-line last:border-b-0 last:pb-0" data-source-group>
                            <div class="text-sm font-bold text-ink leading-6">{{ $group['label'] }}</div>
                            @foreach($group['entries'] as $entry)
                                <x-source.page-card :entry="$entry" :record="$manuscript" grouped />
                            @endforeach
                        </div>
                    @else
                        <x-source.page-card :entry="$group['entries'][0]" :record="$manuscript" />
                    @endif
                @endforeach
                @if($secondHandGroups->isNotEmpty())
                    <x-source.secondary>
                        @foreach($secondHandGroups as $group)
                            @foreach($group['entries'] as $entry)
                                <x-source.page-card :entry="$entry" :record="$manuscript" />
                            @endforeach
                        @endforeach
                    </x-source.secondary>
                @endif
                {{-- A copy made in the panel (backlog item 149): where the knowledge of it came from --}}
                @if($provenance = $manuscript->provenance())
                    <div class="space-y-1 pb-4 border-b border-line last:border-b-0 last:pb-0" data-provenance="{{ $provenance['kind'] }}">
                        <div class="text-xs text-muted">{{ __('منبع اطلاع') }}</div>
                        <p class="text-sm font-bold text-ink leading-6">{{ Num::digits($provenance['label']) }}</p>
                        {{-- the online catalogue's own romanization of the title and author (Fihrist, step 14.498; vHMML, step 14.545) --}}
                        @php
                            $online = $manuscript->onlineRecord();
                        @endphp
                        @if($online && $online['romanized'])
                            <div class="text-xs text-muted leading-6" data-provenance-romanized>
                                <div>{{ __('آوانویسی در :name:', ['name' => $online['name']]) }}</div>
                                <div dir="ltr" lang="en" class="text-start">{{ implode(' — ', $online['romanized']) }}</div>
                            </div>
                        @endif
                        {{-- the credit and licence the catalogue's metadata comes under (vHMML: CC BY 4.0), and its cataloguer --}}
                        @if($online && $online['licence'])
                            <div class="text-xs text-muted leading-6" data-provenance-licence>
                                {{ __($online['licence']['credit']) }} <a href="{{ $online['licence']['url'] }}" target="_blank" rel="license noopener" class="hover:text-cinnabar hover:underline" dir="ltr">{{ $online['licence']['label'] }}</a>.
                                @if($online['acknowledgments'])
                                    <div dir="ltr" lang="en" class="text-start">{{ $online['acknowledgments'] }}</div>
                                @endif
                            </div>
                        @endif
                        {{-- the link once: not again when a card above already opens that record (step 14.498) --}}
                        @if($provenance['url'] && ! $sources->entries->contains(fn ($e) => $e->recordUrl() === $provenance['url']))
                            <a href="{{ $provenance['url'] }}" target="_blank" rel="nofollow noopener" class="inline-block text-xs font-bold text-cinnabar hover:underline" data-provenance-link>{{ __('دیدن در فهرست برخط کتابخانه ↗') }}</a>
                        @endif
                        @if($provenance['suggestion_id'])
                            @can('suggestions.review')
                                <a href="{{ route('admin.suggestions.show', $provenance['suggestion_id']) }}" class="text-[11px] text-muted hover:text-cinnabar" data-provenance-suggestion>{{ __('پیشنهاد #:n', ['n' => Num::digits($provenance['suggestion_id'])]) }}</a>
                            @endcan
                        @endif
                    </div>
                @endif
                @php
                    // the cataloger, volume and part of the copy's citation entry (step 14.402), or of its own entry in the
                    // library catalogue when Fankha cites none (step 14.967)
                    $cited = $manuscript->citedEntry ?? ($manuscript->relationLoaded('firstHandEntry') ? $manuscript->firstHandEntry : null);
                    $cataloger = $cited?->cataloger;
                    $catalogVolume = $cited?->catalogVolume;
                @endphp
                @if($cataloger)
                    @php
                        // A copy in a volume compiled under someone else (an article of «اوراق عتیق»): name the volume and its supervisor
                        $supervisors = $catalogVolume?->catalogers->where('pivot.role', 'supervisor')->where('id', '!=', $cataloger->id);
                        // ...or of a part of a volume of several libraries' catalogues: the part, its other catalogers, and
                        // the volume's people, all its editors (step 13.150)
                        $part = $cited->relationLoaded('catalogVolumePart') ? $cited->catalogVolumePart : null;
                        if ($part) {
                            $supervisors = $catalogVolume?->catalogers->where('id', '!=', $cataloger->id);
                            $coauthors = $part->catalogers->where('id', '!=', $cataloger->id);
                        }
                    @endphp
                    <a href="{{ route('catalogers.show', $cataloger) }}" class="flex items-center gap-3 pt-3 border-t border-line group">
                        <span class="w-24 h-32 shrink-0 rounded-t-full overflow-hidden border border-gold bg-paper grid place-items-center">
                            @if($cataloger->avatar_url)
                                <img src="{{ $cataloger->avatar_url }}" alt="" class="w-full h-full object-cover sepia-[.85]">
                            @else
                                <x-ui.no-picture />
                            @endif
                        </span>
                        <span class="min-w-0">
                            <span class="block text-xs text-muted">{{ __('فهرست‌نگار') }}</span>
                            <span class="block text-sm font-bold text-ink group-hover:text-cinnabar transition">{{ $cataloger->tr('name') }}</span>
                            @if($cataloger->life_years_text)
                                <span class="block text-[11px] text-muted">{{ Num::digits($cataloger->life_years_text) }}</span>
                            @endif
                            @if($part)
                                @if($coauthors->isNotEmpty())<span class="block text-[11px] text-muted" data-cataloger-coauthors>{{ __('با :names', ['names' => $coauthors->map(fn ($c) => $c->tr('name'))->implode('، ')]) }}</span>@endif
                                <span class="block text-[11px] text-muted" data-cataloger-part>{{ __('در «:volume»، بخش «:part»', ['volume' => Num::digits($catalogVolume->shown_title), 'part' => Num::digits($part->shown_title)]) }}{{ $part->pages_text ? ' (' . Num::digits($part->pages_text) . ')' : '' }}{{ $supervisors?->isNotEmpty() ? '، ' . __('زیر نظر :names', ['names' => $supervisors->map(fn ($c) => $c->tr('name'))->implode('، ')]) : '' }}</span>
                            @elseif($supervisors?->isNotEmpty())
                                <span class="block text-[11px] text-muted" data-cataloger-volume>{{ __('در «:volume»، زیر نظر :names', ['volume' => Num::digits($catalogVolume->shown_title), 'names' => $supervisors->map(fn ($c) => $c->tr('name'))->implode('، ')]) }}</span>
                            @endif
                        </span>
                    </a>
                @endif
            </x-ui.card>
        </aside>

        <!-- Details -->
        <div class="min-w-0 space-y-10">
            <x-ui.section title="{{ __('کاتب و کتابت') }}">
                <x-ui.meta-list>
                    <x-ui.meta label="{{ __('کاتب') }}" field="scribe_name">
                        @if($manuscript->scribeEntries->count() > 1 || $manuscript->scribeEntries->contains(fn($e) => ! $e->person_id) || ($manuscript->has_other_scribes && $manuscript->scribeEntries->isNotEmpty()))
                            <x-contributors :entries="$manuscript->scribeEntries" :others="$manuscript->has_other_scribes" :life="true"
                                link-class="font-semibold border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition" />
                        @elseif($manuscript->is_autograph)
                            @php $autographPerson = $manuscript->work?->effective_author ?? $manuscript->scribe; @endphp
                            @if($autographPerson)
                                <a href="{{ route('people.show', $autographPerson) }}" class="font-semibold text-emerald-700 dark:text-emerald-400 hover:underline">{{ __('دستخط مؤلف') }} ({{ $autographPerson->tr('name') }}{{ $manuscript->autograph_hedge ? "، {$manuscript->autograph_hedge}" : "" }})</a>
                                <x-ui.life :person="$autographPerson" />
                                {{-- only part of the copy is in the author's hand: the cataloguer's words say which (step 14.857) --}}
                                @if($partNote = $manuscript->scribeEntries->first()?->note)
                                    <span class="text-[11px] font-normal text-muted"@datalang($dataLang)>({{ Num::digits($partNote) }})</span>
                                @endif
                            @else
                                <span class="font-semibold text-emerald-700 dark:text-emerald-400">{{ __('مؤلف (نسخۀ اصل)') }}</span>
                            @endif
                        @elseif($manuscript->scribe_id)
                            <a href="{{ route('people.show', $manuscript->scribe_id) }}" class="font-semibold border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ $manuscript->loadMissing('scribe')->scribe_label ?: __('دیدن کاتب') }}</a>
                            <x-certainty :level="$manuscript->scribe_certainty" :hedge="$manuscript->scribe_hedge_raw" />
                            <x-ui.life :person="$manuscript->scribe" />
                        @elseif($manuscript->scribe_name)
                            {{ $manuscript->scribe_name }} <x-certainty :level="$manuscript->scribe_certainty" :hedge="$manuscript->scribe_hedge_raw" />
                        @elseif($inherited = $fromMother($mother?->scribe_name))
                            {!! $inherited !!}
                        @elseif($manuscript->inheritsFromCollection('scribe'))
                            {{-- the scribe its volume's treatises agree on (backlog item 163, step 14.324) --}}
                            @if($volume->scribe_id)
                                <a href="{{ route('people.show', $volume->scribe_id) }}" class="font-semibold border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ $volume->scribe_name ?: $volume->scribe?->tr('name') }}</a>
                            @else
                                {{ $volume->scribe_name }}
                            @endif
                            <x-manuscript-inherited :manuscript="$manuscript" field="scribe" />
                        @else
                            <span class="text-muted">{{ __('ثبت نشده') }}</span>
                        @endif
                        <x-statement.sayings :record="$manuscript" property="scribe" />
                    </x-ui.meta>
                    <x-ui.meta label="{{ __('تاریخ کتابت') }}" field="copy_date_raw">
                        @if($manuscript->copy_date_raw)
                            {{ Num::digits($manuscript->shown_copy_date) }}
                            {{-- the text keeps the cataloguer's word; a page of another language adds the level's name (item 18) --}}
                            @if((app()->getLocale() !== config('locales.default') || $manuscript->copy_date_hedge_raw === null) && ! \App\Support\CopyDateRange::rereadYear($manuscript->copy_date_hedge_raw))<x-certainty :level="$manuscript->copy_date_certainty" :hedge="$manuscript->copy_date_hedge_raw" />@endif
                            @if($showParsedYear)<span class="text-muted">({{ Num::digits($manuscript->copy_date_hijri_year) }} {{ __('ق') }})</span>@endif
                            {{-- A note on the date the parser split off it («در حیات مؤلف»), backlog item 96 --}}
                            @if($manuscript->copy_date_note)<span class="block text-[12px] text-muted">{{ $manuscript->copy_date_note }} <x-suggest.field name="copy_date_note" title="{{ __('پیشنهاد اصلاح یادداشت تاریخ') }}" aria-label="{{ __('پیشنهاد اصلاح یادداشت تاریخ') }}" /></span>@endif
                            {{-- A three-digit year far before the work, read again as a year that lost a digit (item 128) --}}
                            @if($rereadYear = \App\Support\CopyDateRange::rereadYear($manuscript->copy_date_hedge_raw))
                                <span class="block text-[12px] text-muted">{{ __('سال :year', ['year' => Num::digits($rereadYear)]) }} {{ $rereadYear < \App\Support\CopyDateRange::EARLIEST ? __('برای تاریخ کتابت بسیار کهن است') : __('از زمان این اثر بسیار پیش‌تر است') }}. {{ str_starts_with($manuscript->copy_date_hedge_raw, \App\Support\CopyDateRange::SWAP) ? __('با فرض جابه‌جا شدن رقم‌ها، چنان‌که رسالۀ دیگری از همین مجلد دارد،') : __('با فرض افتادن یک رقم،') }} {{ __(':date ق خوانده شد.', ['date' => Num::digits($manuscript->copy_date_from === $manuscript->copy_date_to ? $manuscript->copy_date_from : $manuscript->copy_date_from . ' ' . __('تا') . ' ' . $manuscript->copy_date_to)]) }}</span>
                            @elseif($manuscript->copy_date_hedge_raw === \App\Support\CopyDateRange::UNREAD)
                                {{-- years before 200 that no reading fits: the date has no range (item 128, step 14.432) --}}
                                <span class="block text-[12px] text-muted">{{ __('سال این تاریخ برای کتابت بسیار کهن است و با فرض افتادن یک رقم هم با زمان اثر نمی‌خواند؛ سال کتابت نامعلوم گرفته شد.') }}</span>
                            @endif
                        @elseif($inherited = $fromMother($mother?->copy_date_raw))
                            {!! $inherited !!}
                        @else
                            <span class="text-muted">{{ __('ثبت نشده') }}</span>
                            <x-manuscript-siblings-stating :manuscript="$manuscript" field="copy_date_raw" what="{{ __('تاریخ کتابت') }}" />
                        @endif
                    </x-ui.meta>
                    <x-date-conflict-note type="manuscript" :id="$manuscript->id" field="copy" />
                    <x-ui.meta label="{{ __('محل کتابت') }}" field="copy_place">
                        @if($manuscript->copy_place){{ \App\Support\CopyTerms::place($manuscript->copy_place) }}@if(app()->getLocale() !== config('locales.default') || $manuscript->copy_place_hedge_raw === null) <x-certainty :level="$manuscript->copy_place_certainty" :hedge="$manuscript->copy_place_hedge_raw" />@endif @elseif($inherited = $fromMother($mother?->copy_place)){!! $inherited !!}@else<span class="text-muted">{{ __('ثبت نشده') }}</span><x-manuscript-siblings-stating :manuscript="$manuscript" field="copy_place" what="{{ __('محل کتابت') }}" />@endif
                    </x-ui.meta>
                    {{-- A commissioner listed among the people of the copy (role patron, backlog item 96) is not repeated here --}}
                    @unless($manuscript->commissioned_by && $manuscript->otherPeople()->where('role', 'patron')->whereNull('person_id')->where('name', $manuscript->commissioned_by)->exists())
                        <x-ui.meta label="{{ __('سفارش‌دهنده') }}" field="commissioned_by" :empty="! $manuscript->commissioned_by">{{ $manuscript->commissioned_by }}</x-ui.meta>
                    @endunless
                </x-ui.meta-list>
            </x-ui.section>

            <x-ui.section title="{{ __('ویژگی‌های ظاهری') }}">
                <x-ui.meta-list>
                    {{-- Two fields in one row: each pencil stands by its own value, and the one of an empty «کیفیت خط»
                         comes only in suggestion mode, with its name (a bare second pencil says nothing) --}}
                    <x-ui.meta label="{{ __('خط') }}">
                        @if($manuscript->script_names){{ \App\Support\Vocab::terms($manuscript->script_names) }}@elseif($inherited = $fromMother(\App\Support\Vocab::terms($mother?->script_names))){!! $inherited !!}@elseif($manuscript->inheritsFromCollection('script_names')){{ \App\Support\Vocab::terms($volume->script_names) }}@if($volume->script_style) <span class="text-muted">({{ $volume->script_style }})</span>@endif <x-manuscript-inherited :manuscript="$manuscript" field="script_names" /><x-suggest.field name="collection_script_names" title="{{ __('پیشنهاد اصلاح خط همۀ مجموعه') }}" aria-label="{{ __('پیشنهاد اصلاح خط همۀ مجموعه') }}" />@else<span class="text-muted">{{ __('ثبت نشده') }}</span>@endif
                        <x-suggest.field name="script_names" class="ms-1" />
                        @if($manuscript->script_style)
                            <span class="text-muted ms-1">({{ \App\Support\CopyTerms::shown($manuscript->script_style, 'script_style') }})</span>
                            <x-suggest.field name="script_style" title="{{ __('پیشنهاد اصلاح کیفیت خط') }}" aria-label="{{ __('پیشنهاد اصلاح کیفیت خط') }}" />
                        @else
                            <span x-show="$store.suggest.on" x-cloak data-script-style-empty><span class="text-muted ms-1">{{ __('کیفیت خط: ثبت نشده') }}</span> <x-suggest.field name="script_style" /></span>
                        @endif
                        {{-- «نوع خط» is the catalogue's wording; the script list links each script it stands for to the search filter --}}
                        @php $scriptLinks = $manuscript->scripts->sortByDesc('pivot.is_primary'); @endphp
                        @if($scriptLinks->isNotEmpty() && $scriptLinks->pluck('name')->implode('، ') !== $manuscript->script_names)
                            <span class="block text-xs text-muted mt-1">{{ __('در فهرست خطوط:') }}
                                @foreach($scriptLinks as $sc)<a href="{{ route('search', ['type' => 'manuscripts', 'script_id' => $sc->id]) }}" class="border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ $sc->tr('name') }}</a>@if(! $loop->last) · @endif @endforeach
                            </span>
                        @endif
                    </x-ui.meta>
                    {{-- Leaves or pages, and the leaves the copy takes in its volume (backlog item 97) --}}
                    @php $pagesOnly = $manuscript->pages && ! $manuscript->folios; @endphp
                    <x-ui.meta :label="$pagesOnly ? __('شمار صفحه') : __('شمار برگ')" :field="$pagesOnly ? 'pages' : 'folios'">
                        @if($manuscript->extentLabel()){{ $manuscript->extentLabel() }}@else<span class="text-muted">{{ __('ثبت نشده') }}</span>@endif
                    </x-ui.meta>
                    {{-- The other count and the place in the volume are fields of their own (step 14.244), reached in
                         suggestion mode: a catalogue's «12ص» that counts leaves is emptied here (step 14.317) --}}
                    <div class="contents suggest-row" x-show="$store.suggest.on" x-cloak data-extent-fields>
                        <dt class="text-muted text-[13px] sm:pt-px">{{ $pagesOnly ? __('شمار برگ') : __('شمار صفحه') }}</dt>
                        <dd class="m-0 mb-2 sm:mb-0 text-ink min-w-0 leading-relaxed">
                            @php $otherCount = $pagesOnly ? $manuscript->folios : $manuscript->pages; @endphp
                            @if($otherCount){{ Num::digits($otherCount) }}@else<span class="text-muted">{{ __('ثبت نشده') }}</span>@endif
                            <x-suggest.field :name="$pagesOnly ? 'folios' : 'pages'" class="ms-1" />
                        </dd>
                        <dt class="text-muted text-[13px] sm:pt-px">{{ __('جای نسخه در مجموعه') }}</dt>
                        <dd class="m-0 mb-2 sm:mb-0 text-ink min-w-0 leading-relaxed">
                            @if($manuscript->rangeLabel()){{ $manuscript->rangeLabel() }}@else<span class="text-muted">{{ __('ثبت نشده') }}</span>@endif
                            <x-suggest.field name="range_from" class="ms-1" />
                        </dd>
                    </div>
                    <x-ui.meta label="{{ __('شمار سطر') }}" :field="$manuscript->lines_raw && ! $manuscript->inheritsFromCollection('lines') ? 'lines_raw' : 'lines'" :empty="! $manuscript->lines_raw && ! $manuscript->lines && ! $manuscript->inheritsFromCollection('lines')">
                        @if($manuscript->inheritsFromCollection('lines')){{ Num::digits(\App\Support\CopyTerms::shown($volume->lines_raw, 'lines') ?: $volume->lines . ' ' . __('سطر')) }} <x-manuscript-inherited :manuscript="$manuscript" field="lines" /><x-suggest.field name="collection_lines" title="{{ __('پیشنهاد اصلاح شمار سطر همۀ مجموعه') }}" aria-label="{{ __('پیشنهاد اصلاح شمار سطر همۀ مجموعه') }}" />@elseif($manuscript->lines_raw){{-- the catalogue's wording keeps every layout: «18 و 21 سطر» (step 13.156) --}}{{ Num::digits($manuscript->lines_raw) }}@elseif($manuscript->lines){{ Num::digits($manuscript->lines) }} {{ __('سطر') }}@else<span class="text-muted">—</span>@endif
                    </x-ui.meta>
                    {{-- The size, the paper and the binding of a treatise in a «مجموعه» are the volume's: they stand in its
                         section below (x-manuscript-collection; backlog item 163, step 14.324) --}}
                    @unless($volume)
                    {{-- a catalogue may give the book's format by name («وزیری»، «رحلی کوچک») instead of its measures (step 14.447) --}}
                    <x-ui.meta :label="$manuscript->dimensions && ! preg_match('/[0-9۰-۹]/u', $manuscript->dimensions) ? __('قطع') : __('اندازه (سانتی‌متر)')" field="dimensions" :empty="! $manuscript->dimensions">
                        @if($manuscript->dimensions){{ Num::digits(\App\Support\CopyTerms::shown($manuscript->dimensions, 'dimensions')) }}@else<span class="text-muted">—</span>@endif
                    </x-ui.meta>
                    <x-ui.meta label="{{ __('کاغذ') }}" field="paper" :empty="! $manuscript->paper">
                        @if($manuscript->paper){{ \App\Support\CopyTerms::shown($manuscript->paper, 'paper') }}@else<span class="text-muted">—</span>@endif
                    </x-ui.meta>
                    <x-ui.meta label="{{ __('جلد') }}" field="binding" :empty="! $manuscript->binding">
                        @if($manuscript->binding){{ \App\Support\CopyTerms::shown($manuscript->binding, 'binding') }}@else<span class="text-muted">—</span>@endif
                    </x-ui.meta>
                    @endunless
                </x-ui.meta-list>
            </x-ui.section>

            <!-- The verses a copy of the Qur'an holds (step 14.811) -->
            <x-quran-contents :manuscript="$manuscript" />

            <!-- The «مجموعه» the copy is bound in: what is the volume's, and its treatises (from the shelfmark) -->
            <x-manuscript-collection :manuscript="$manuscript" />

            {{-- Only the marks the record has are shown: an unset mark means the catalogue is silent, and a list of
                 them read as the copy's features. The unset ones (and the whole section, when none is set) appear in
                 suggestion mode, where one can be proposed (step 14.150) --}}
            @php $hasFlags = collect($flags)->keys()->contains(fn ($flag) => (bool) $manuscript->{$flag}); @endphp
            <x-ui.section title="{{ __('نشان‌های نسخه‌شناسی') }}" data-flags-section
                :x-show="$hasFlags ? null : '$store.suggest.on'" :x-cloak="! $hasFlags">
                <ul class="grid grid-cols-1 sm:grid-cols-2 gap-x-8 gap-y-1.5 text-sm">
                    @foreach($flags as $flag => $flagLabel)
                        @if($manuscript->{$flag})
                            <li class="flex items-center gap-2.5 text-ink font-semibold" data-flag="{{ $flag }}">
                                <span class="w-2 h-2 shrink-0 rotate-45 bg-cinnabar" aria-hidden="true"></span>
                                <span>{{ $flagLabel }}</span>
                                <x-suggest.field :name="$flag" />
                            </li>
                        @else
                            <li class="flex items-center gap-2.5 text-muted" data-flag-unset="{{ $flag }}" x-show="$store.suggest.on" x-cloak>
                                <span class="w-2 h-2 shrink-0 rotate-45 border border-line-strong" aria-hidden="true"></span>
                                <span>{{ $flagLabel }}</span>
                                <span class="text-[11px]">{{ __('(ثبت نشده)') }}</span>
                                <x-suggest.field :name="$flag" />
                            </li>
                        @endif
                    @endforeach
                </ul>
            </x-ui.section>

            <!-- People connected with the copy other than its scribes -->
            <x-manuscript-people :manuscript="$manuscript" />

            <!-- Relations with other copies (copied from, collated with…) -->
            <x-record-relations :record="$manuscript" />

            @foreach(['incipit_text' => [__('آغاز'), $manuscript->incipits_list], 'explicit_text' => [__('انجام'), $manuscript->explicits_list]] as $field => [$kind, $list])
                @if(count($list) > 0)
                    {{-- A copy of several incipits or explicits: each has its own button and one more is added from the
                         section's (step 14.419); a copy of one keeps the one button of the whole --}}
                    @php
                        $several = count(\App\Suggestions\SuggestionRegistry::quoteList($manuscript, $field)) > 1;
                        $addName = \App\Suggestions\SuggestionRegistry::QUOTE_ITEMS[$field][0] . 'new';
                    @endphp
                    <x-ui.section :title="__(':kind نسخه', ['kind' => $kind])" :field="$several ? null : $field" :count="count($list) > 1 ? count($list) : null">
                        <x-slot:actions>
                            <span x-show="$store.suggest.on" x-cloak class="inline-flex items-center gap-1.5 text-xs font-bold text-ink">{{ __('افزودن :kind دیگر', ['kind' => $kind]) }} <x-suggest.field :name="$addName" /></span>
                        </x-slot:actions>
                        <div class="space-y-5">
                            @foreach($list as $idx => $item)
                                @php
                                    $itemLabel = $item['label'] ?? null;
                                    if (! $itemLabel && count($list) > 1) {
                                        $itemLabel = $kind . ' ' . Num::digits($idx + 1);
                                    }
                                    // the item's own field, by its row (step 14.544); a pointer at the work's excerpt shows another text and has no button
                                    $itemField = $several && empty($item['is_work_match']) ? \App\Suggestions\SuggestionRegistry::quoteItemNameOf($field, ['id' => $item['excerpt_id'] ?? null, 'text' => $item['text'] ?? '']) : null;
                                    $itemField = $itemField && \App\Suggestions\SuggestionRegistry::quoteItem($manuscript, ['quote_of' => $field, 'quote_item' => $itemField]) ? $itemField : null;
                                @endphp
                                @if(! empty($item['is_placeholder']))
                                    <div>
                                        @if($itemLabel)<div class="text-xs font-bold text-cinnabar mb-1">{{ $itemLabel }}</div>@endif
                                        <p class="text-sm text-muted leading-relaxed whitespace-pre-line">{{ $item['text'] }}</p>
                                    </div>
                                @else
                                    {{-- a lone item under the section «آغاز نسخه» needs no label of its own (step 14.424) --}}
                                    <x-ui.quote :label="$itemLabel" :field="$itemField">{{ trim($item['text'], "«» \t\n\r\0\x0B") }}</x-ui.quote>
                                    {{-- A pointer at one of the work's numbered or part incipits leads to it (backlog item 98) --}}
                                    @if(! empty($item['work_excerpt_id']) && $manuscript->work)
                                        <a href="{{ route('works.show', $manuscript->work) }}#excerpt-{{ $item['work_excerpt_id'] }}" class="inline-block mt-1 text-[11px] text-cinnabar hover:underline">{{ __('در صفحۀ اثر ←') }}</a>
                                    @endif
                                @endif
                            @endforeach
                        </div>
                    </x-ui.section>
                @endif
            @endforeach

            <!-- Sections hidden while empty: reachable in suggestion mode -->
            @php
                // The copy's typed notes take the place of the three sections below (backlog item 87, step 14.260). A copy
                // whose seals list a reviewer corrected keeps that list, and so does one without a note of provenance.
                $noteGroups = $manuscript->noteGroups();
                $oldSeals = $manuscript->keepsSealsList();
                // ...and the two other old lists stay while no note of the import stands in their place: a copy without
                // a note, or with notes a reviewer added (step 14.318)
                $oldNotes = ($manuscript->residual_notes_text || $manuscript->editorial_notes_list) && $manuscript->keepsOldNotes();
                // the Arabic of those notes, by the text of each (step 14.666)
                $residualParts = $oldNotes ? $manuscript->residualNoteParts() : [];
                $editorialNotes = $oldNotes ? $manuscript->editorial_notes_list : [];
                $noteTranslations = \App\Support\MachineTranslations::texts(array_merge($residualParts, $editorialNotes), $dataLang);
                // ...and of the typed notes written in the site's own language (step 14.667)
                $typedNoteTranslations = \App\Support\MachineTranslations::texts(collect($noteGroups)->flatten(1)
                    ->filter(fn ($n) => ($n->lang ?: $dataLang) === config('locales.default'))->pluck('text')->all());
                $residualTranslated = collect($residualParts)->contains(fn ($part) => \App\Support\MachineTranslations::textOf($noteTranslations, $part));
                $editorialTranslated = collect($editorialNotes)->contains(fn ($part) => \App\Support\MachineTranslations::textOf($noteTranslations, $part));
                $emptySections = array_filter([
                    'incipit_text' => count($manuscript->incipits_list) === 0 ? __('آغاز نسخه') : null,
                    'explicit_text' => count($manuscript->explicits_list) === 0 ? __('انجام نسخه') : null,
                ]);
                // A note can be added to a section the page does not have yet (steps 14.264, 14.269), on a copy without
                // a note too: one button, and the form asks the note's type (step 14.318). A note of provenance is not
                // added beside the old list of them (SuggestionRegistry::recordFields).
                $addsProvenance = ! $oldSeals || ! $manuscript->ownership_and_seals_list;
                $addsNote = false;
                foreach (\App\Models\ManuscriptNote::GROUPS as $groupKey => $group) {
                    $lacks = ! isset($noteGroups[$groupKey]) || ($groupKey === 'provenance' && $oldSeals);
                    $addsNote = $addsNote || ($lacks && ($groupKey !== 'provenance' || $addsProvenance));
                }
            @endphp
            @if($emptySections || $addsNote)
                <div x-show="$store.suggest.on" x-cloak class="p-4 border border-dashed border-cinnabar/40 bg-cinnabar/5 flex flex-wrap items-center gap-x-5 gap-y-2 text-xs">
                    <span class="text-muted font-semibold">{{ __('بخش‌های خالیِ این نسخه:') }}</span>
                    @foreach($emptySections as $name => $label)
                        <span class="inline-flex items-center gap-1.5 font-bold text-ink">{{ $label }} <x-suggest.field :name="$name" /></span>
                    @endforeach
                    @if($addsNote)
                        <span class="inline-flex items-center gap-1.5 font-bold text-ink">{{ __('افزودن یادداشت') }}
                            <button type="button" data-suggest-new-note @click="$dispatch('suggest-field', { newNote: true })"
                                title="{{ __('پیشنهاد افزودن یادداشت؛ نوع آن در فرم پرسیده می‌شود') }}" aria-label="{{ __('پیشنهاد افزودن یادداشت') }}"
                                class="suggest-btn is-on inline-flex items-center justify-center shrink-0 w-6 h-6 rounded-lg border border-gold/50 bg-amber-50 dark:bg-amber-950/40 text-cinnabar hover:bg-cinnabar hover:text-white transition cursor-pointer align-middle">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 5v14m-7-7h14"/></svg>
                            </button>
                            <span class="font-normal text-muted">({{ $addsProvenance ? __('مهر، تملک، حواشی') : __('حواشی، مقابله') }}{{ __('، یادداشت فهرست‌نگار و…') }})</span>
                        </span>
                    @endif
                </div>
            @endif

            @foreach($noteGroups as $groupKey => $groupNotes)
                @continue($groupKey === 'provenance' && $oldSeals)
                @php
                    // a note of an online catalogue keeps its English and says so (step 14.655); the heading's note
                    // names the language when the section's notes are all in one
                    $groupLangs = $groupNotes->map(fn ($n) => $n->lang ?: $dataLang)->unique();
                    $groupLang = $groupLangs->count() === 1 ? $groupLangs->first() : $dataLang;
                @endphp
                @php
                    $groupTranslated = $groupNotes->contains(fn ($n) => ($n->lang ?: $dataLang) === config('locales.default')
                        && \App\Support\MachineTranslations::textOf($typedNoteTranslations, $n->text));
                @endphp
                <x-ui.section :title="__(\App\Models\ManuscriptNote::GROUPS[$groupKey]['title'])" :count="$groupNotes->count()"
                    :lang="$groupTranslated ? null : $groupLang"
                    :note="$groupTranslated ? __('ترجمۀ ماشینی') : null"
                    :note-title="$groupTranslated ? __('این متن را ماشین از فارسی ترجمه کرده و کسی آن را بازبینی نکرده است؛ مرجع، متن اصلی است.') : null">
                    <ul class="space-y-2 text-sm">
                        @foreach($groupNotes as $note)
                            <li class="flex items-start gap-3 leading-relaxed">
                                <span class="mt-0.5 shrink-0 w-20 text-center text-[11px] font-bold py-0.5 border {{ $note->type === 'seal' ? 'border-cinnabar/40 text-cinnabar' : ($note->type === 'endowment' ? 'border-emerald-600/40 text-emerald-700 dark:text-emerald-300' : 'border-line-strong text-muted') }}">{{ __(\App\Models\ManuscriptNote::TYPES[$note->type] ?? $note->type) }}</span>
                                @php
                                    $nt = ($note->lang ?: $dataLang) === config('locales.default') ? \App\Support\MachineTranslations::textOf($typedNoteTranslations, $note->text) : null;
                                                                @endphp
                                @if($nt)
                                    <span class="min-w-0">
                                        <span class="text-ink whitespace-pre-line" data-translation="{{ $nt->origin }}">{{ Num::digits($nt->value) }}@if($note->by_author) <x-ui.chip tone="good" class="!text-[11px] !py-0 ms-1">{{ $note->by_author_hedge ? $note->by_author_hedge . ' ' : '' }}{{ __('از مؤلف') }}</x-ui.chip>@endif <x-suggest.field :name="'note_' . $note->id" /> <x-suggest.field :name="'note_type_' . $note->id" x-show="$store.suggest.on" x-cloak title="{{ __('پیشنهاد تغییر نوع این یادداشت') }}" aria-label="{{ __('پیشنهاد تغییر نوع این یادداشت') }}" class="!border-line-strong !bg-surface !text-muted" /> <button type="button" x-show="$store.suggest.on" x-cloak data-suggest-field="note_author_{{ $note->id }}" @click="$dispatch('suggest-field', { field: 'note_author_{{ $note->id }}' })" class="text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('از مؤلف؟') }}</button></span>
                                        <details class="mt-1" data-translation-source>
                                            <summary class="cursor-pointer text-xs text-muted hover:text-ink">{{ __('متن اصلی به فارسی') }}</summary>
                                            <span class="block mt-1 text-ink whitespace-pre-line"@datalang($note->lang ?: $dataLang)>{!! $note->typed_by === 'catalogue' ? \App\Support\CatalogueNoteText::html($note->text, false) : e(Num::digits($note->text)) !!}</span>
                                        </details>
                                    </span>
                                @else
                                    <span class="text-ink whitespace-pre-line"{!! \App\Support\DataLang::attrs($note->lang ?: $dataLang) !!}>{!! $note->typed_by === 'catalogue' ? \App\Support\CatalogueNoteText::html($note->text, \App\Support\DataLang::ltr($note->lang)) : e(\App\Support\DataLang::ltr($note->lang) ? $note->text : Num::digits($note->text)) !!}@if($note->by_author) <x-ui.chip tone="good" class="!text-[11px] !py-0 ms-1">{{ $note->by_author_hedge ? $note->by_author_hedge . ' ' : '' }}{{ __('از مؤلف') }}</x-ui.chip>@endif <x-suggest.field :name="'note_' . $note->id" /> <x-suggest.field :name="'note_type_' . $note->id" x-show="$store.suggest.on" x-cloak title="{{ __('پیشنهاد تغییر نوع این یادداشت') }}" aria-label="{{ __('پیشنهاد تغییر نوع این یادداشت') }}" class="!border-line-strong !bg-surface !text-muted" /> <button type="button" x-show="$store.suggest.on" x-cloak data-suggest-field="note_author_{{ $note->id }}" @click="$dispatch('suggest-field', { field: 'note_author_{{ $note->id }}' })" class="text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('از مؤلف؟') }}</button></span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    {{-- a note of the section's types the catalogue lacks (steps 14.264, 14.269) --}}
                    <div x-show="$store.suggest.on" x-cloak class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2 text-xs">
                        @foreach(\App\Models\ManuscriptNote::GROUPS[$groupKey]['types'] as $newType)
                            @continue(! \App\Suggestions\SuggestionRegistry::newNoteLabel($newType))
                            <span class="inline-flex items-center gap-1.5 font-bold text-ink">{{ \App\Suggestions\SuggestionRegistry::newNoteLabelText($newType) }} <x-suggest.field :name="'note_new_' . $newType" /></span>
                        @endforeach
                    </div>
                </x-ui.section>
            @endforeach

            @if($oldSeals && count($manuscript->ownership_and_seals_list) > 0)
                <x-ui.section title="{{ __('مهرها، تملک‌ها و وقف‌نامه‌ها') }}" field="ownership_and_seals" :count="count($manuscript->ownership_and_seals_list)" :lang="$dataLang">
                    <ul class="space-y-2 text-sm">
                        @foreach($manuscript->ownership_and_seals_list as $seal)
                            @php
                                $sealKind = str_contains($seal, 'مهر') ? 'مهر' : ((str_contains($seal, 'وقف') || str_contains($seal, 'واقف')) ? 'وقف' : 'تملک');
                            @endphp
                            <li class="flex items-start gap-3 leading-relaxed">
                                <span class="mt-0.5 shrink-0 w-11 text-center text-[11px] font-bold py-0.5 border {{ $sealKind === 'مهر' ? 'border-cinnabar/40 text-cinnabar' : ($sealKind === 'وقف' ? 'border-emerald-600/40 text-emerald-700 dark:text-emerald-300' : 'border-line-strong text-muted') }}">{{ __($sealKind) }}</span>
                                <span class="text-ink"@datalang($dataLang)>{{ Num::digits($seal) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.section>
            @endif

            @if($oldNotes && $manuscript->residual_notes_text)
                @if($residualTranslated)
                    <x-ui.section title="{{ __('فوائد و رسائل مندرج در نسخه') }}" field="residual_notes"
                        :note="__('ترجمۀ ماشینی')"
                        :note-title="__('این متن را ماشین از فارسی ترجمه کرده و کسی آن را بازبینی نکرده است؛ مرجع، متن اصلی است.')">
                        <div class="space-y-3 max-w-[72ch]">
                            @foreach($residualParts as $part)
                                @php $t = \App\Support\MachineTranslations::textOf($noteTranslations, $part); @endphp
                                @if($t)
                                    <div>
                                        <div class="text-sm text-ink leading-loose whitespace-pre-line" data-translation="{{ $t->origin }}">{{ Num::digits($t->value) }}</div>
                                        <details class="mt-1" data-translation-source>
                                            <summary class="cursor-pointer text-xs text-muted hover:text-ink">{{ __('متن اصلی به فارسی') }}</summary>
                                            <div class="mt-2 text-sm text-ink leading-loose whitespace-pre-line"@datalang($dataLang)>{{ Num::digits($part) }}</div>
                                        </details>
                                    </div>
                                @else
                                    <div class="text-sm text-ink leading-loose whitespace-pre-line"@datalang($dataLang)>{{ Num::digits($part) }}</div>
                                @endif
                            @endforeach
                        </div>
                    </x-ui.section>
                @else
                <x-ui.section title="{{ __('فوائد و رسائل مندرج در نسخه') }}" field="residual_notes" :lang="$dataLang">
                    <div class="text-sm text-ink leading-loose whitespace-pre-line max-w-[72ch]"@datalang($dataLang)>{{ Num::digits($manuscript->residual_notes_text) }}</div>
                </x-ui.section>
                @endif
            @endif

            @if($oldNotes && count($manuscript->editorial_notes_list) > 0)
                <x-ui.section title="{{ __('یادداشت‌های فهرست‌نگار') }}" field="editorial_notes"
                    :lang="$editorialTranslated ? null : $dataLang"
                    :note="$editorialTranslated ? __('ترجمۀ ماشینی') : null"
                    :note-title="$editorialTranslated ? __('این متن را ماشین از فارسی ترجمه کرده و کسی آن را بازبینی نکرده است؛ مرجع، متن اصلی است.') : null">
                    <ul class="space-y-1.5 text-sm">
                        @foreach($manuscript->editorial_notes_list as $editNote)
                            @php $t = \App\Support\MachineTranslations::textOf($noteTranslations, $editNote); @endphp
                            <li class="flex gap-2.5 leading-relaxed">
                                <span class="mt-2.5 w-1.5 h-1.5 shrink-0 rotate-45 bg-gold" aria-hidden="true"></span>
                                @if($t)
                                    <span class="text-ink">
                                        <span class="block" data-translation="{{ $t->origin }}">{{ Num::digits($t->value) }}</span>
                                        <details class="mt-1" data-translation-source>
                                            <summary class="cursor-pointer text-xs text-muted hover:text-ink">{{ __('متن اصلی به فارسی') }}</summary>
                                            <span class="block mt-1"@datalang($dataLang)>{{ Num::digits($editNote) }}</span>
                                        </details>
                                    </span>
                                @else
                                    <span class="text-ink"@datalang($dataLang)>{{ Num::digits($editNote) }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </x-ui.section>
            @endif

            <!-- The text printed at each of those places, under one heading and in the same order (backlog item 60, steps 12.68 and 13.4) -->
            @php
                // what the reader may not see is left out, and the heading with it when nothing is left (steps 14.376 and 14.426)
                $texts = $visibility->filter($sources->texts(), $seesFirstHand);
                [$secondHandTexts, $firstHandTexts] = $texts->partition(fn ($e) => $e->isSecondHand());
            @endphp
            @if($texts->isNotEmpty())
                <x-ui.section title="{{ __('متن مأخذ') }}">
                    <div class="space-y-6">
                        @foreach($firstHandTexts as $entry)
                            <x-source.text :entry="$entry" :record="$manuscript" />
                        @endforeach
                        @if($secondHandTexts->isNotEmpty())
                            <x-source.secondary>
                                @foreach($secondHandTexts as $entry)
                                    <x-source.text :entry="$entry" :record="$manuscript" />
                                @endforeach
                            </x-source.secondary>
                        @endif
                    </div>
                </x-ui.section>
            @endif

            <!-- MENTIONS: where the sources' texts cite this copy by its shelfmark, the reverse of their links to it (step 13.155) -->
            <x-source.mentions :mentions="\App\Support\SourceMentions::of($manuscript)" title="{{ __('یادکرد در منابع') }}"
                note="{{ __('این یادکردها را ماشین از روی کتابخانه، شمارۀ نسخه و عنوان اثر یافته است، و ممکن است خطا داشته باشد.') }}" />

            <x-source.reader-links :record="$manuscript" />

            <!-- READINGS: adopted, alternative and superseded readings from researchers -->
            <x-suggest.readings />

            <!-- RESEARCH NOTES: published notes and the invitation to add one -->
            <x-suggest.notes type="manuscript" />

            <!-- CONTRIBUTE: the empty sections above, as invitations in one box (step 14.132) -->
            <x-suggest.contribute type="manuscript" />

            <!-- CORRECTION HISTORY: approved suggestions that changed this record (backlog item 39) -->
            <x-record-history :record="$manuscript" />
        </div>
    </div>

    <!-- SUGGESTION DESK: per-field and general correction suggestions -->
    <x-suggest.desk type="manuscript" :record="$manuscript" />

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
                    <p class="font-bold text-base text-ink">{{ __('رمزینه هوشمند (QR Code) نسخه') }}</p>
                </div>
                <button @click="qrModalOpen = false" class="text-stone-400 hover:text-stone-600 dark:hover:text-stone-200 text-lg leading-none cursor-pointer">✕</button>
            </div>

            <!-- QR Canvas Container -->
            <div class="flex flex-col items-center justify-center p-4 rounded-2xl bg-white border border-line shadow-inner">
                <canvas id="manuscript-qr-canvas" class="max-w-full h-auto"></canvas>
            </div>

            <!-- Details -->
            <div class="space-y-1.5 text-start bg-paper p-3 rounded-2xl border border-stone-200/70 dark:border-stone-700/70 text-xs">
                <div class="flex justify-between items-center">
                    @if($manuscript->shelfmark)
                        <span class="text-stone-400">{{ __('شمارۀ نسخه:') }}</span>
                        <span class="font-bold text-cinnabar" dir="ltr">{{ \App\Support\ShownShelfmark::text($manuscript->shelfmark, $manuscript->library, $manuscript->city) }}</span>
                    @else
                        <span class="font-bold text-cinnabar">{{ __('بی‌شماره') }}</span>
                    @endif
                </div>
                <div class="flex justify-between items-center">
                    <span class="text-stone-400">{{ __('کتابخانه:') }}</span>
                    <span class="font-bold text-ink truncate max-w-[200px]" title="{{ $libraryName }}">{{ $manuscript->libraryRecord?->short_name ?? \App\Support\Vocab::term($manuscript->library) }}</span>
                </div>
                <div class="flex justify-between items-center pt-1.5 border-t border-stone-200/60 dark:border-stone-700/60">
                    <span class="text-stone-400">{{ __('پیوند پایدار:') }}</span>
                    <span class="font-mono text-[11px] font-bold text-ink" dir="ltr">{{ url('/m/' . $manuscript->id) }}</span>
                </div>
            </div>

            <p class="text-[11px] text-muted leading-relaxed text-justify">
                {{ __('این بارکد را با دوربین تلفن همراه خود اسکن کنید تا در مراجعات حضوری به مخازن، اطلاعات و شناسنامه این نسخه خطی مستقیماً روی گوشی همراه شما نمایش یابد.') }}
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
                    @click="copyText('{{ url('/m/' . $manuscript->id) }}', 'qr-modal');"
                    class="px-4 py-2 rounded-xl border border-line-strong hover:border-gold text-ink text-xs font-semibold transition cursor-pointer">
                    <span x-show="copiedKey !== 'qr-modal'">{{ __('کپی آدرس') }}</span>
                    <span x-show="copiedKey === 'qr-modal'" class="text-emerald-600 font-bold" style="display: none;">{{ __('کپی شد! ✓') }}</span>
                </button>
            </div>

        </div>
    </div>

</div>
@endsection

@push('structured_data')
<x-seo.json-ld :data="\App\Support\Seo::manuscriptSchema($manuscript)" />
<x-seo.json-ld :data="\App\Support\Seo::breadcrumbs(array_values(array_filter([
    $manuscript->libraryRecord ? [$manuscript->libraryRecord->display_name, route('libraries.show', $manuscript->libraryRecord)] : null,
    $manuscript->work ? [$manuscript->work->primary_title, route('works.show', $manuscript->work)] : null,
    [\App\Support\ShownShelfmark::text($manuscript->shelfmark, $manuscript->library, $manuscript->city) ?? __('نسخۀ خطی'), null],
])))" />
@endpush

