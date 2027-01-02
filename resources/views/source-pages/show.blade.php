@extends('layouts.app')

@php
    use App\Support\Num;
    $source = $printed->source;
    $sourceName = $source->shown_name;
    $volumeNumber = $printed->volume->volume_number;
    // a neighbour may be a page of the front matter, before page 1 (step 14.759): it has `front` and `label`
    $pageUrl = fn (?array $p) => $p ? (isset($p['front']) ? route('source-front-pages.show', [$source->code, $p['volume'], $p['front']])
        : route('source-pages.show', [$source->code, $p['volume'], $p['page']])) : null;
    $pageLabel = fn (array $p) => ($p['volume'] !== $volumeNumber ? Num::digits(__('ج') . " {$p['volume']}") . '، ' : '')
        . ($p['label'] ?? Num::digits(__($printed->unit()) . ' ' . $p['page']));
    $viewer = $printed->viewer();
    // a book's odd page lies left of the spine in a right-to-left book: its gutter is on the right, its number on the left
    $odd = $printed->page % 2 === 1;
    $width = match (true) { $printed->columns() > 2 => 'max-w-[74rem]', $printed->columns() > 1 => 'max-w-[62rem]', default => 'max-w-[46rem]' };
    $snippet = mb_substr(preg_replace('/\s+/u', ' ', \App\Support\PageMarks::strip(collect($printed->blocks)->pluck('text')->implode(' '))), 0, 150);
@endphp

@section('title', __(':title، :place | فهارس', ['title' => $source->shown_title, 'place' => $printed->placeLabel()]))
@section('meta_description', $sourceName . '، ' . $printed->placeLabel() . ($snippet !== '' ? ': ' . $snippet : ''))
{{-- every entry's text has its own page; this one is for reading on, not for the index --}}
@section('robots', 'noindex, follow')

@section('content')
{{-- One printed page of a source (plan docs/plans/source-page-text.md), set as a book's page: the running head, the
     text with each entry's heading linking to its entry page, the page number at the foot. The entries and works of
     the page, its image and «رفتن به صفحه» are beside it; the arrow keys turn the page. --}}
{{-- the notes on the page's text stand in a margin beside the sheet on a wide screen (step 14.678): a page with
     notes opens with room for it, and resources/js/text-anchor.js takes it away when the reader hides the margin --}}
<div @class(['note-page max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6', 'note-margin-on' => \App\Models\NoteLink::shownOn($printed->volume, (int) $printed->page, auth()->user()), 'note-page--wide' => $printed->columns() > 1])
     data-note-page
     x-data="{ go(url) { if (url) window.location = url } }"
     @keydown.window.arrow-right="if (! ['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName)) go(@js($pageUrl($printed->previous)))"
     @keydown.window.arrow-left="if (! ['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName)) go(@js($pageUrl($printed->next)))">
    <nav class="flex flex-wrap items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.index') }}" class="hover:text-cinnabar">{{ __('منابع') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $source->code) }}" class="hover:text-cinnabar">{{ $sourceName }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $source->code) }}#v{{ $volumeNumber }}" class="hover:text-cinnabar">{{ Num::digits(__('ج') . ' ' . $volumeNumber) }}</a>
        @if($printed->frontMatter)
            <span aria-hidden="true">/</span>
            <span>{{ __('پیش‌گفتار') }}</span>
        @endif
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold">{{ Num::digits(__($printed->unit()) . ' ' . $printed->page) }}</span>
    </nav>

    <h1 class="sr-only">{{ $source->shown_title }}، {{ $printed->placeLabel() }}</h1>

    <div>
        <x-source.cite-quote :cite="\App\Support\SourceReference::forPage($printed)->inText()" within=".book-sheet" class="min-w-0">
        <div class="min-w-0 space-y-5" x-data="{ copied: false }" data-note-column>
            {{-- turning the page: back, the page to go to, and on, always on one row; the same bar under the sheet. The
                 page's tools follow on a row of their own, so a new tool never pushes «on» under the rest (step 14.576) --}}
            <div class="book-bar {{ $width }} mx-auto">
                <nav class="book-nav" aria-label="{{ __('صفحه‌های پیش و پس') }}" data-page-nav>
                    @if($printed->previous)
                        <a href="{{ $pageUrl($printed->previous) }}" class="book-turn" rel="prev"><span aria-hidden="true">→</span> {{ $pageLabel($printed->previous) }}</a>
                    @else<span class="book-turn invisible" aria-hidden="true">→</span>@endif
                    <form class="book-nav__go" x-data="{ n: '' }"
                          @submit.prevent="const p = String(n).replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).trim(); if (/^\d+$/.test(p)) go(@js(route('source-pages.show', [$source->code, $volumeNumber, 0])).replace(/0$/, p))">
                        <label for="go-to-page" class="text-xs text-muted whitespace-nowrap max-[420px]:sr-only">{{ $printed->unit() === 'ستون' ? __('ستون') : __('صفحه') }}</label>
                        <input id="go-to-page" x-model="n" inputmode="numeric" autocomplete="off" class="w-14 sm:w-16 px-2 py-1 text-sm text-center bg-paper border border-line-strong text-ink focus:border-cinnabar focus:outline-none" placeholder="{{ Num::digits($printed->page) }}" aria-label="{{ __('رفتن به صفحه') }}">
                        <x-ui.btn size="sm" type="submit">{{ __('برو') }}</x-ui.btn>
                    </form>
                    @if($printed->next)
                        <a href="{{ $pageUrl($printed->next) }}" class="book-turn" rel="next">{{ $pageLabel($printed->next) }} <span aria-hidden="true">←</span></a>
                    @else<span class="book-turn invisible" aria-hidden="true">←</span>@endif
                </nav>
                <div class="book-tools" role="toolbar" aria-label="{{ __('ابزارهای این صفحه') }}" data-page-tools>
                    @if($viewer)
                        <x-ui.btn size="sm" x-on:click="$dispatch('open-catalog-viewer', {{ \Illuminate\Support\Js::from($viewer) }})">{{ __('دیدن برگه') }}</x-ui.btn>
                    @endif
                    <x-ui.btn size="sm" x-on:click="navigator.clipboard.writeText([$refs.sheet, $refs.notes].filter(Boolean).map(e => e.innerText.trim()).join('\n\n')); copied = true; setTimeout(() => copied = false, 2500)">
                        <span x-show="!copied">{{ __('رونوشت متن') }}</span>
                        <span x-show="copied" x-cloak class="text-emerald-600">{{ __('رونوشت شد') }}</span>
                    </x-ui.btn>
                    <x-source.cite-link :source="$source->code" :volume="$volumeNumber" :page="$printed->page" />
                    <x-bookmark :record="$printed->volume" :page="$printed->page" />
                </div>
            </div>

            {{-- the page's head above the sheet, in place of a column beside it (step 14.678): the printed page's
                 picture, the entries or works the page holds, and the works of Fahares tied to them --}}
            @php
                $records = $printed->items->isEmpty() && $printed->records ? collect($printed->records)->where('kind', 'work') : null;
                $copies = $records !== null ? collect($printed->records)->where('kind', 'manuscript')->count() : 0;
                $shown = $records ?? $printed->items;
            @endphp
            <div class="page-head {{ $width }} mx-auto flex items-start gap-4 border border-line bg-surface p-3" x-data="{ all: false }" data-page-head>
                @if($viewer)
                    <button type="button" @click="$dispatch('open-catalog-viewer', @js($viewer))" class="shrink-0 w-20 group cursor-pointer text-center" title="{{ __('دیدن برگه در :source', ['source' => $sourceName]) }}" data-viewer-card>
                        <span class="block aspect-[3/4] overflow-hidden border border-line bg-white">
                            <img src="{{ $printed->thumbUrl() }}" alt="{{ __('برگۀ :place', ['place' => $printed->placeLabel()]) }}" loading="lazy" class="w-full h-full object-cover object-top group-hover:opacity-90 transition" onerror="this.closest('[data-viewer-card]').remove()">
                        </span>
                        <span class="block mt-1 text-[11px] font-semibold text-cinnabar">{{ __('دیدن برگه') }}</span>
                    </button>
                @endif
                <div class="min-w-0 flex-1 space-y-2 text-sm">
                    <div>
                        <span class="text-xs text-muted">{{ $records !== null ? __('آثار این صفحه') : __('مدخل‌های این صفحه') }}</span>
                        @if($shown->isEmpty())
                            <p class="text-muted">{{ __('این صفحه مدخلی ندارد.') }}</p>
                        @else
                            <ul class="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                                @foreach($shown as $i => $entry)
                                    <li @if($loop->index >= 8) x-show="all" x-cloak @endif class="flex items-baseline gap-1.5">
                                        <span class="w-1.5 h-1.5 shrink-0 rotate-45 bg-gold translate-y-[-2px]" aria-hidden="true"></span>
                                        @if($records !== null)
                                            <a href="{{ $entry['url'] }}" class="text-ink hover:text-cinnabar" data-page-record>{{ $entry['title'] }}</a>
                                        @else
                                            <a href="{{ $entry->url() }}" class="text-ink hover:text-cinnabar" data-page-entry>{{ $entry->title ?: __('پیش از نخستین مدخل') }}@if($entry->entry_number)<span class="text-xs text-muted"> {{ Num::digits('(' . __('ش') . ' ' . $entry->entry_number . ')') }}</span>@endif
                                                @if($entry->page_start < $printed->page)<span class="text-[11px] text-muted"> {{ Num::digits(__('از :place', ['place' => __($printed->unit()) . ' ' . $entry->page_start])) }}</span>@endif</a>
                                        @endif
                                    </li>
                                @endforeach
                                @if($shown->count() > 8)
                                    <li x-show="! all"><button type="button" class="text-xs text-muted hover:text-cinnabar" @click="all = true">{{ Num::digits('+' . ($shown->count() - 8)) }}</button></li>
                                @endif
                            </ul>
                        @endif
                        @if($copies)<p class="mt-1 text-xs text-muted">{{ Num::digits(__(':count نسخه، با پیوند در متن', ['count' => $copies])) }}</p>@endif
                    </div>
                    @if($links->isNotEmpty())
                        <div id="page-works" class="pt-2 border-t border-line">
                            <span class="text-xs text-muted">{{ __('آثار فهارس') }}</span>
                            <ul class="mt-1 flex flex-wrap gap-x-5 gap-y-1">
                                @foreach($links as $link)
                                    <li class="flex items-start gap-1" data-machine-item="{{ $link->reviewKey() }}" data-item-link>
                                        <span class="min-w-0">
                                            <a href="{{ route('works.show', $link->citable) }}" class="font-bold text-ink hover:text-cinnabar">{{ $link->citable->shown_title }}</a>
                                            @if($link->citable->author_label)<span class="text-xs text-muted">، {{ $link->citable->author_label }}</span>@endif
                                        </span>
                                        @if($link->isAwaitingReview())
                                            <x-ui.machine-badge class="shrink-0 mt-0.5" :text="$link->machineNote()" :review="$link->badgeReview()" />
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </div>
            <div class="relative mx-auto {{ $width }}" data-note-sheet>
            <article @class(['book-sheet mx-auto', $width, 'book-sheet--columns' => $printed->columns() > 1, 'book-sheet--columns-3' => $printed->columns() > 2, 'book-sheet--odd' => $odd]) data-printed-page>
                <header class="book-sheet__head">
                    <span @class(['book-sheet__folio', 'order-last' => $odd])>{{ Num::digits($printed->page) }}</span>
                    <span class="book-sheet__title">{{ $source->shown_title }}</span>
                    <span @class(['book-sheet__volume', 'order-first' => $odd])>{{ Num::digits(__('ج') . ' ' . $volumeNumber) }}</span>
                </header>

                @if($printed->frontMatter)
                    <p class="book-sheet__label">{{ __('پیش‌گفتار جلد :n', ['n' => Num::digits($volumeNumber)]) }}</p>
                @endif

                {{-- the printed text, in the source's language on a page of another (step 14.691); a book in Latin letters has its first column on the left --}}
                <div class="book-sheet__body" x-ref="sheet"@datalang($source->language){!! \App\Support\DataLang::ltr($source->language) ? ' dir="ltr"' : '' !!}>
                    @forelse($printed->blocks as $block)
                        @php
                            $item = $block['item'];
                            $lines = explode("\n", $block['text'], 2);
                            // al-Dhari'a's volume 26 prints the number alone, «[ 972 ]», and the title on the next line
                            // in parentheses: the title is linked too, the rest of its line goes on after it
                            $title = null;
                            // al-Dhari'a's heading, «( 5 : شارحة الصدور )» or an unnumbered «( ديوان محمد مذهب )», runs on with
                            // its paragraph: only the heading is the link (a mark's opening, whose link's title may hold
                            // a parenthesis, is passed whole, step 14.982)
                            $rest = '';
                            if (preg_match('/^(\((?:\x{E020}[^\x{E021}]*\x{E021}|[^)\n\x{E020}])*\))(.+)$/us', $lines[0], $split)) {
                                [$lines[0], $rest] = [$split[1], $split[2]];
                            }
                            if (preg_match('/^\[\s*\d+\s*\]$/u', trim($lines[0])) && preg_match('/^\s*(\((?:\x{E020}[^\x{E021}]*\x{E021}|[^)\n\x{E020}])+\))(.*)$/us', $lines[1] ?? '', $m)) {
                                [$title, $lines[1]] = [$m[1], $m[2]];
                            }
                        @endphp
                        @php
                            // the heading leads to the entry's work (ⓘ while a machine's guess), not to its text again
                            $tied = $item ? ($works[$item->id] ?? collect()) : collect();
                            $work = $tied->first();
                            $workUrl = $work ? route('works.show', $work->citable) : null;
                            // al-Dhari'a's author mark links the work's author when it names him
                            $author = $item ? ($authors[$item->id] ?? null) : null;
                        @endphp
                        <section class="book-sheet__entry" @if($item) data-entry="{{ $item->item_key }}" @endif>
                            @if($block['continued'])
                                @if($item)
                                    <a href="{{ $item->pageUrl() }}" class="book-sheet__cont" data-entry-continued>{{ __('ادامۀ «:title» از :place', ['title' => $item->title ?: __('پیش‌گفتار'), 'place' => Num::digits(__($printed->unit()) . ' ' . $item->page_start)]) }}</a>
                                @endif
                                @if(! empty($block['marks']))
                                    {{-- a catalogue's page: its works' headings and its copies' lines link their records --}}
                                    <div class="whitespace-pre-line">{!! collect(\App\Support\PrintedPage::pieces($block))->map(fn ($p) => match (true) {
                                        ($p['kind'] ?? null) === 'catalogue' => '<a href="' . e($p['url']) . '" class="book-sheet__cite" title="' . e($p['title']) . '" data-cite="catalogue"'
                                            . ($p['viewer'] ? ' onclick="event.preventDefault(); window.dispatchEvent(new CustomEvent(\'open-catalog-viewer\', { detail: ' . e(json_encode($p['viewer'], JSON_UNESCAPED_UNICODE)) . ' }))"' : '')
                                            . '>' . e(Num::digits($p['text'])) . '</a>',
                                        isset($p['url']) => '<a href="' . e($p['url']) . '" class="book-sheet__mark book-sheet__mark--' . $p['kind'] . '" title="' . e($p['title']) . '" data-record-link="' . $p['kind'] . '">' . e(Num::digits($p['text'])) . '</a>',
                                        default => (string) \App\Support\PrintedPage::text($p['text'], null, $p['work'] ?? null),
                                    })->implode('') !!}</div>
                                @else
                                    <div class="whitespace-pre-line">{{ \App\Support\PrintedPage::text($block['text'], $author) }}</div>
                                @endif
                            @else
                                <div class="book-sheet__headline">
                                    @if($workUrl && ! $title)
                                        <a href="{{ $workUrl }}" class="book-sheet__heading book-sheet__heading--work" title="{{ $work->citable->shown_title }}" data-entry-heading data-work-link>{{ \App\Support\PrintedPage::text(\App\Support\PrintedPage::unlinked($lines[0])) }}</a>
                                    @else
                                        <span class="book-sheet__heading" data-entry-heading>{{ \App\Support\PrintedPage::text($lines[0]) }}</span>
                                    @endif
                                    @if($work)
                                        @if($work->isAwaitingReview())<x-ui.machine-badge class="ms-1 align-middle" :text="$work->machineNote()" :review="$work->badgeReview()" />@endif
                                        @if($tied->count() > 1)<a href="#page-works" class="ms-1 font-sans text-xs text-muted hover:text-cinnabar" title="{{ __('آثار دیگر این مدخل') }}">{{ Num::digits('+' . ($tied->count() - 1)) }}</a>@endif
                                    @endif
                                    @if($rest !== '')<span class="book-sheet__rest">{{ \App\Support\PrintedPage::text($rest, $author) }}</span>@endif
                                </div>
                                @if($title)
                                    <div class="whitespace-pre-line">@if($workUrl)<a href="{{ $workUrl }}" class="book-sheet__heading book-sheet__heading--work" title="{{ $work->citable->shown_title }}" data-work-link>{{ \App\Support\PrintedPage::text(\App\Support\PrintedPage::unlinked($title)) }}</a>@else<span class="book-sheet__heading">{{ \App\Support\PrintedPage::text($title) }}</span>@endif{{ \App\Support\PrintedPage::text(rtrim($lines[1]), $author) }}</div>
                                @elseif(isset($lines[1]) && trim($lines[1]) !== '')
                                    <div class="whitespace-pre-line">{{ \App\Support\PrintedPage::text(trim($lines[1], "\n"), $author) }}</div>
                                @endif
                            @endif
                        </section>
                    @empty
                        <p class="text-center text-sm text-muted font-sans py-16">{{ __('این صفحه در چاپ متنی ندارد.') }}</p>
                    @endforelse
                </div>

                @if($printed->footnotes)
                    {{-- the page's footnotes under a short rule, as the book prints them --}}
                    <aside class="book-sheet__notes" x-ref="notes" data-footnotes>
                        @foreach($printed->footnotes as $note)
                            <div class="whitespace-pre-line">{{ \App\Support\PrintedPage::text($note) }}</div>
                        @endforeach
                    </aside>
                @endif

                <footer class="book-sheet__foot" aria-hidden="true">{{ Num::digits($printed->page) }}</footer>
            </article>
            {{-- the margin of the notes, filled by <x-text-notes> --}}
            <div class="note-rail" data-note-rail data-anchor-skip></div>
            </div>

            <nav class="flex justify-between gap-4 text-sm {{ $width }} mx-auto" aria-label="{{ __('صفحه‌های پیش و پس، زیر برگه') }}">
                @if($printed->previous)
                    <a href="{{ $pageUrl($printed->previous) }}" class="book-turn" rel="prev"><span aria-hidden="true">→</span> {{ $pageLabel($printed->previous) }}</a>
                @else<span></span>@endif
                @if($printed->next)
                    <a href="{{ $pageUrl($printed->next) }}" class="book-turn" rel="next">{{ $pageLabel($printed->next) }} <span aria-hidden="true">←</span></a>
                @endif
            </nav>
        </div>
        </x-source.cite-quote>
        {{-- where the sources' texts cite this page: a citation read in another source's page, a reference of this source
             to its own page (step 14.741, SourceMentions) --}}
        @php($citedPage = \App\Models\SourcePage::where('source_volume_id', $printed->volume->id)->where('page', $printed->page)->first())
        @if($citedPage)
            {{-- a page cited in many places: a few of each source, and the list of one source (?cited_from=azhar; step 14.994) --}}
            @php([$pageMentions, $pageMentionsPages, $pageMentionsMore, $pageMentionsTotal] = \App\Support\SourceMentions::ofPage($citedPage))
            <x-source.mentions id="cited" :mentions="$pageMentions" :paginator="$pageMentionsPages" :more="$pageMentionsMore" :total="$pageMentionsTotal" title="{{ __('ارجاع منابع به این صفحه') }}"
                :back="request()->query('cited_from') && $pageMentions->isNotEmpty() ? request()->url() . '#cited' : null"
                class="{{ $width }} mx-auto mt-8" data-page-cited
                note="{{ __('این ارجاع‌ها را ماشین از متن صفحه‌های منابع خوانده است، و ممکن است خطا داشته باشند.') }}" />
        @endif
        {{-- where readers linked a piece of another source's text to this page (step 14.693) --}}
        <x-source.reader-links :record="$printed->volume" :page="$printed->page" class="{{ $width }} mx-auto mt-8" />
    </div>
</div>
@endsection
