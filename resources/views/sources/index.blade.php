@extends('layouts.app')

@section('title', __('منابع و مراجع | فهارس'))
@section('meta_description', __('فهرست‌های چاپی کتابخانه‌ها، کتاب‌شناسی‌ها و تراجمی که فهارس از آن‌ها ساخته شده یا رکوردهایش را به آن‌ها پیوند داده است، و فهرستگانی که از این فهرست‌ها گرد آمده، با متن و برگۀ چاپی آن‌ها'))

@php
    use App\Support\Num;
    use App\Models\Source;
    use App\Support\SourceShelf;
    $headings = [
        Source::KIND_LIBRARY_CATALOGUE => __('فهرست‌های کتابخانه‌ها'),
        Source::KIND_BIBLIOGRAPHY => __('کتاب‌شناسی‌ها'),
        Source::KIND_BIOGRAPHICAL => __('تراجم'),
        Source::KIND_OTHER => __('دیگر منابع'),
    ];
    // a source's counts with its editions'
    $sum = fn (Source $s, string $key) => collect([$s, ...$s->editions])->sum(fn ($e) => $counts[$e->id][$key] ?? 0);
@endphp

@section('content')
{{-- «منابع و مراجع» (step 13.80): the sources by kind, each with what the site has of it; a box narrows the list --}}
<div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-8" x-data="{ q: '' }">
    <header class="text-center grid justify-items-center gap-2 pb-2">
        <p class="text-xs font-bold text-cinnabar">{{ __('کتاب‌هایی که فهارس از آن‌ها ساخته شده است') }}</p>
        <h1 class="font-naskh text-[28px] sm:text-[38px] font-bold leading-[1.6] text-ink text-balance">{{ __('منابع و مراجع') }}</h1>
        <p class="text-sm text-muted max-w-2xl leading-relaxed">
            {{ __('فهرست‌های چاپی کتابخانه‌ها که نسخه‌ها از آن‌ها آمده‌اند، کتاب‌شناسی‌ها و تراجمی که آثار و اشخاص به آن‌ها پیوند دارند، و فهرستگانی که از این فهرست‌ها گرد آمده است.') }}
            {{ __('هر منبع با جلدهایش، متن صفحه‌ها و برگۀ چاپی‌اش، هرجا که سایت آن را دارد.') }}
        </p>
        <div class="relative w-full max-w-md mt-3">
            <label for="sources-q" class="sr-only">{{ __('نام منبع') }}</label>
            <input id="sources-q" type="text" x-model="q" placeholder="{{ __('نام منبع یا کتابخانه') }}" autocomplete="off"
                class="w-full ps-10 pe-4 py-2.5 bg-surface rounded-sm border border-line-strong text-sm text-ink placeholder:text-muted focus:border-cinnabar focus:ring-4 focus:ring-cinnabar/15 outline-none">
            <svg class="absolute start-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-muted pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
        </div>
    </header>

    <div class="jadval" aria-hidden="true"></div>

    @foreach($groups as $kind => $sources)
        <x-ui.section :title="$headings[$kind] ?? $kind" :count="$sources->count()" data-source-kind="{{ $kind }}">
            <ul class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-x-6 gap-y-10">
                @foreach($sources as $source)
                    @php
                        $text = $sum($source, 'pages') + $sum($source, 'items') > 0;
                        $images = collect([$source, ...$source->editions])->contains(fn ($e) => SourceShelf::hasImages($e));
                        $haystack = mb_strtolower($source->title . ' ' . $source->title_translation . ' ' . $source->shown_name . ' ' . $source->short_name . ' ' . $source->library?->display_name . ' ' . $source->compiler . ' ' . $source->shown('compiler'));
                        // an unprinted catalogue is shown by the library's printed one, the book a reader can open,
                        // with that book's own volumes and counts (step 14.240)
                        $printed = $source->isUnpublished() ? $source->editions->first() : null;
                        $card = $printed ?? $source;
                        $count = fn (string $key) => $printed ? ($counts[$printed->id][$key] ?? 0) : $sum($source, $key);
                    @endphp
                    <li x-show="! q || faMatches(@js($haystack), q)" data-source="{{ $card->code }}">
                        <a href="{{ route('sources.show', $card->code) }}" class="group grid gap-2 content-start">
                            <x-source.cover :source="$card" class="w-full group-hover:-translate-y-1 transition duration-300 motion-reduce:transition-none" />
                            <span class="text-sm font-bold text-ink leading-6 group-hover:text-cinnabar transition">{{ $card->shown_title }}</span>
                            <x-source.translation :source="$card" class="text-xs leading-5" />
                            <span class="text-[11px] text-muted leading-5">
                                {{ $card->library?->display_name ?? $source->library?->display_name ?? $card->shown('compiler') }}
                                @if($source->editions->isNotEmpty() && ! $printed)· {{ Num::num($source->editions->count() + 1) }} {{ __('چاپ') }}@endif
                                @if(($card->volumes_count ?? $card->volumes->count()) > 1)· {{ Num::num($card->volumes_count ?? $card->volumes->count()) }} {{ __('جلد') }}@endif
                                @if($n = $count('manuscripts'))· {{ Num::num($n) }} {{ __('نسخه') }}@endif
                                @if($n = $count('works'))· {{ Num::num($n) }} {{ __('اثر') }}@endif
                            </span>
                            @if($text || $images)
                                <span class="flex gap-1.5">
                                    @if($text)<span class="px-1.5 text-[10px] font-bold text-gold border border-gold/50 rounded-sm" title="{{ __('متن صفحه‌ها در سایت هست') }}">{{ __('متن') }}</span>@endif
                                    @if($images)<span class="px-1.5 text-[10px] font-bold text-muted border border-line-strong rounded-sm" title="{{ __('برگۀ چاپی در سایت هست') }}">{{ __('برگه') }}</span>@endif
                                </span>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
        </x-ui.section>
    @endforeach
</div>
@endsection
