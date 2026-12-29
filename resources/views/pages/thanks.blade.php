@extends('layouts.app')

@section('title', $page->tr('title') . ' | ' . __('فهارس'))
@section('meta_description', $page->excerpt)

@section('content')
<article class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold truncate"@datalang($page->trLanguage('title'))>{{ $page->tr('title') }}</span>
    </nav>

    <header class="text-center pb-2">
        <h1 class="font-naskh text-[26px] sm:text-[36px] font-bold leading-[1.6] text-ink text-balance"@datalang($page->trLanguage('title'))>{{ $page->tr('title') }}</h1>
        <x-edit.panel-link :href="route('admin.acknowledgments.index')" can="pages.manage" class="mt-2" />
    </header>

    <div class="jadval" aria-hidden="true"></div>

    @if(trim((string) $page->tr('body')) !== '')
        <div class="post-body"@datalang($page->trLanguage('body'))>{!! $page->trBodyHtml() !!}</div>
    @endif

    {{-- the acknowledgments, each once with its categories (steps 14.499, 14.503) --}}
    @if($items->isNotEmpty())
        <ul class="divide-y divide-line border-y border-line">
            @foreach($items as $item)
                <li id="ack{{ $item->id }}" class="py-4 space-y-1.5">
                    <p class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                        @if($item->url)
                            <a href="{{ $item->url }}" class="font-bold text-ink hover:text-cinnabar" @if(str_starts_with($item->url, 'http')) rel="noopener" target="_blank" @endif>{{ $item->name }}</a>
                        @else
                            <span class="font-bold text-ink"@datalang(config('locales.default'))>{{ $item->name }}</span>
                        @endif
                        @if($item->title)
                            <span class="text-sm text-muted"@datalang(config('locales.default'))>{{ $item->title }}</span>
                        @endif
                        @if($item->helped_on)
                            <span class="ms-auto text-xs text-muted whitespace-nowrap">@jdate($item->helped_on, 'MMMM y')</span>
                        @endif
                    </p>
                    @if($item->category_labels)
                        <p class="flex flex-wrap gap-1.5">
                            @foreach($item->category_labels as $categoryLabel)
                                <span class="text-xs px-2 py-0.5 rounded-sm border border-line text-muted">{{ $categoryLabel }}</span>
                            @endforeach
                        </p>
                    @endif
                    @if($item->description)
                        <p class="text-sm leading-7 text-ink/90"@datalang(config('locales.default'))>{{ $item->description }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    <p class="pt-2 text-sm text-muted">
        {!! __('اصلاح‌ها و تعلیقه‌هایی که پژوهشگران بر داده‌های فهارس فرستاده‌اند و پذیرفته شده، در صفحۀ :link آمده است.', ['link' => '<a href="' . e(route('contributions.index')) . '" class="text-cinnabar hover:underline">' . e(__(config('contributions.title'))) . '</a>']) !!}
    </p>

    @if(auth()->user()?->can('pages.manage'))
        <p class="text-xs">
            <a href="{{ route('admin.acknowledgments.index') }}" class="text-cinnabar hover:underline font-bold">{{ __('ویرایش این صفحه در پنل') }}</a>
        </p>
    @endif
</article>
@endsection
