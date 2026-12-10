@extends('layouts.app')

@php
    use App\Support\Num;
    $source = $reference->source;
    $sourceName = $source->short_name ?: $source->title;
    $journal = $source->isPeriodical();
    $what = match (true) {
        $reference->item !== null => __('این مدخل'),
        $reference->page !== null => __('این صفحه'),
        $reference->volume !== null => $journal ? __('این شماره') : __('این جلد'),
        default => $journal ? __('این نشریه') : __('این کتاب'),
    };
    $missing = $reference->missing();
    $query = array_filter(['source' => $source->code, 'volume' => $reference->volume?->volume_number,
        'page' => $reference->item ? null : $reference->page, 'entry' => $reference->item?->urlKey()]);
    $forms = [
        'fahares' => [__('ارجاع به فهارس'), __('به صفحه‌ای از فهارس که متن یا تصویر منبع را در آن دیده‌اید.'), $reference->fahares()],
        'in-text' => [__('ارجاع درون‌متنی'), null, $reference->inText()],
        'apa' => ['APA', null, $reference->apa()],
        'chicago' => [__('شیکاگو'), null, $reference->chicago()],
    ];
@endphp

@section('title', __('ارجاع به :label | فهارس', ['label' => $reference->label()]))
@section('meta_description', __('ارجاع آماده به :label، با قالب‌های APA و شیکاگو و دریافت BibTeX و RIS.', ['label' => $reference->label()]))
@section('robots', 'noindex, follow')

@section('content')
{{-- The citation of a printed source, one of its pages or one entry (step 14.389, backlog item 132): the printed book
     first, as research cites the book the text is in; then the page on Fahares, the in-text, APA and Chicago forms, the
     permanent address and the downloads. Each form copies with one button. --}}
<div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6" x-data="{ copied: null, copy(key, text) { navigator.clipboard.writeText(text); this.copied = key; setTimeout(() => { if (this.copied === key) this.copied = null }, 2500) } }">
    <nav class="flex flex-wrap items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.index') }}" class="hover:text-cinnabar">{{ __('منابع') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $source->code) }}" class="hover:text-cinnabar">{{ $sourceName }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold">{{ __('ارجاع') }}</span>
    </nav>

    <header class="space-y-2">
        <h1 class="text-2xl font-bold text-ink">{{ __('ارجاع به :what', ['what' => $what]) }}</h1>
        <p class="text-sm text-muted leading-7" data-cite-label>
            <a href="{{ $reference->url() }}" class="text-cinnabar hover:underline">{{ $reference->label() }}</a>
            @if($reference->item && filled($reference->item->title))
                <span>، {{ __('مدخل «:title»', ['title' => $reference->item->title]) }}</span>
            @endif
        </p>
    </header>

    {{-- the printed book: what to cite in research --}}
    <section class="border border-line-strong bg-surface p-4 sm:p-5 space-y-3" data-cite-form="printed">
        <h2 class="text-sm font-bold text-ink">{{ $journal ? __('ارجاع به مقالۀ نشریه') : __('ارجاع به چاپ منبع') }}</h2>
        <p class="text-xs text-muted leading-6">{{ $journal ? __('در پژوهش، به مقاله‌ای از نشریۀ چاپی که متن از آن است ارجاع دهید.') : __('در پژوهش، به کتاب چاپی که متن از آن است ارجاع دهید.') }}</p>
        <p class="font-lotus text-[1.1rem] leading-9 text-ink select-all" data-cite-text>{{ $reference->printed() }}</p>
        @if($missing)
            <p class="text-xs text-muted leading-6" data-cite-missing>
                {!! __(':missing این منبع در فهارس ثبت نشده است. اگر کتاب در دسترستان است، آن را در ارجاع خود بیفزایید، یا در :link با «مشارکت در این صفحه» به ما بگویید.', ['missing' => e(implode('، ', array_slice(array_map(fn ($m) => __($m), $missing), 0, -1)) . (count($missing) > 1 ? ' ' . __('و') . ' ' : '') . __(end($missing))), 'link' => '<a href="' . e(route('sources.show', $source->code)) . '" class="text-cinnabar hover:underline">' . e(__('صفحۀ منبع')) . '</a>']) !!}
            </p>
        @endif
        <x-ui.btn size="sm" x-on:click="copy('printed', {{ \Illuminate\Support\Js::from($reference->printed()) }})">
            <span x-show="copied !== 'printed'">{{ __('رونوشت') }}</span>
            <span x-show="copied === 'printed'" x-cloak class="text-emerald-600">{{ __('رونوشت شد') }}</span>
        </x-ui.btn>
    </section>

    @foreach($forms as $key => [$title, $hint, $text])
        <section class="border border-line bg-paper p-4 sm:p-5 space-y-3" data-cite-form="{{ $key }}">
            <h2 class="text-sm font-bold text-ink">{{ $title }}</h2>
            @if($hint)<p class="text-xs text-muted leading-6">{{ $hint }}</p>@endif
            {{-- the address in a Persian sentence keeps its own direction --}}
            <p class="font-lotus text-[1.05rem] leading-8 text-ink select-all [overflow-wrap:anywhere]" data-cite-text>{!! str_replace(e($reference->url()), '<bdi dir="ltr" class="font-sans text-[0.8em]">' . e($reference->url()) . '</bdi>', e($text)) !!}</p>
            <x-ui.btn size="sm" x-on:click="copy('{{ $key }}', {{ \Illuminate\Support\Js::from($text) }})">
                <span x-show="copied !== '{{ $key }}'">{{ __('رونوشت') }}</span>
                <span x-show="copied === '{{ $key }}'" x-cloak class="text-emerald-600">{{ __('رونوشت شد') }}</span>
            </x-ui.btn>
        </section>
    @endforeach

    {{-- the permanent address, and its QR code for a printed page (a thesis, a slide), drawn in the browser by the
         site's own qrcode library: nothing is sent elsewhere. PNG for Word and slides, SVG for print. --}}
    <section class="border border-line bg-paper p-4 sm:p-5" data-cite-form="permalink"
        x-data="{
            url: {{ \Illuminate\Support\Js::from($reference->url()) }},
            name: {{ \Illuminate\Support\Js::from('qr-' . $reference->key()) }},
            colors: { dark: '#241F1A', light: '#FFFFFF' },
            draw() { if (window.QRCode) window.QRCode.toCanvas(this.$refs.qr, this.url, { width: 132, margin: 1, color: this.colors }) },
            save(href, ext) { const a = document.createElement('a'); a.download = this.name + '.' + ext; a.href = href; a.click() },
            png() { const c = document.createElement('canvas'); window.QRCode.toCanvas(c, this.url, { width: 600, margin: 2, color: this.colors }, () => this.save(c.toDataURL('image/png'), 'png')) },
            svg() { window.QRCode.toString(this.url, { type: 'svg', margin: 2, color: this.colors }, (e, text) => { if (! e) this.save(URL.createObjectURL(new Blob([text], { type: 'image/svg+xml' })), 'svg') }) },
        }" x-init="draw()">
        <div class="flex flex-col-reverse sm:flex-row sm:items-start gap-4">
            <div class="flex-1 min-w-0 space-y-3">
                <h2 class="text-sm font-bold text-ink">{{ __('نشانی پایدار') }}</h2>
                <p class="text-xs text-muted leading-6">{{ __('این نشانی همیشه به همین :kind در فهارس می‌رسد. رمزینۀ QR آن را در نسخۀ چاپی بگذارید تا خواننده با تلفن همراه به همین‌جا برسد.', ['kind' => $reference->item ? __('مدخل') : ($reference->page && $reference->url() !== route('sources.show', $source->code) ? __('صفحه') : __('منبع'))]) }}</p>
                <p class="text-sm text-ink [overflow-wrap:anywhere]" dir="ltr" data-cite-text>{{ $reference->url() }}</p>
                <div class="flex flex-wrap gap-2">
                    <x-ui.btn size="sm" x-on:click="copy('permalink', {{ \Illuminate\Support\Js::from($reference->url()) }})">
                        <span x-show="copied !== 'permalink'">{{ __('رونوشت') }}</span>
                        <span x-show="copied === 'permalink'" x-cloak class="text-emerald-600">{{ __('رونوشت شد') }}</span>
                    </x-ui.btn>
                    <x-ui.btn size="sm" x-on:click="png()" data-cite-qr-png>{{ __('دریافت QR (PNG)') }}</x-ui.btn>
                    <x-ui.btn size="sm" x-on:click="svg()" data-cite-qr-svg>{{ __('دریافت QR (SVG، برای چاپ)') }}</x-ui.btn>
                </div>
            </div>
            <canvas x-ref="qr" width="132" height="132" class="self-center sm:self-start border border-line bg-white shrink-0" role="img" aria-label="{{ __('رمزینۀ QR نشانی پایدار') }}" data-cite-qr></canvas>
        </div>
    </section>

    <p class="flex flex-wrap items-center gap-2 text-sm text-muted" data-cite-downloads>
        <span>{{ __('دریافت برای نرم‌افزارهای مدیریت منابع (Zotero، EndNote، Mendeley):') }}</span>
        <x-ui.btn size="sm" :href="route('cite.show', $query + ['format' => 'bib'])" rel="nofollow">BibTeX</x-ui.btn>
        <x-ui.btn size="sm" :href="route('cite.show', $query + ['format' => 'ris'])" rel="nofollow">RIS</x-ui.btn>
    </p>

    @if($reference->volume)
        <p class="text-xs text-muted">
            {!! __('ارجاع به :link', ['link' => '<a href="' . e(route('cite.show', ['source' => $source->code])) . '" class="text-cinnabar hover:underline">' . e($journal ? __('کل نشریه') : __('کل کتاب')) . '</a>']) !!}
            @if($reference->item && $reference->item->page_start)
                · <a href="{{ route('cite.show', ['source' => $source->code, 'volume' => $reference->volume->volume_number, 'page' => $reference->item->page_start]) }}" class="text-cinnabar hover:underline">{{ __('صفحۀ این مدخل') }}</a>
            @endif
        </p>
    @endif
</div>
@endsection
