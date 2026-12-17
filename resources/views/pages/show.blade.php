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
        {{-- the edit mode's way to this text (backlog item 67) --}}
        <x-edit.panel-link :href="route('admin.pages.edit', $page)" can="pages.manage" class="mt-2" />
    </header>

    <div class="jadval" aria-hidden="true"></div>

    <div class="post-body"@datalang($page->trLanguage('body'))>{!! $page->trBodyHtml() !!}</div>

    @if($page->slug === 'about')
        {{-- step 14.499 --}}
        <p class="pt-4 border-t border-line text-sm text-muted">
            {!! __('از کسانی که به فهارس یاری رسانده‌اند، در صفحۀ :link یاد شده است.', ['link' => '<a href="' . e(route('thanks')) . '" class="text-cinnabar hover:underline">' . e(__('سپاس‌گزاری')) . '</a>']) !!}
        </p>
        {{-- step 14.700 --}}
        <p class="text-sm text-muted">
            {!! __('همۀ دادۀ قابل انتشار فهارس، با پروانۀ CC BY 4.0، در صفحۀ :link آمده است.', ['link' => '<a href="' . e(route('open-data')) . '" class="text-cinnabar hover:underline">' . e(__('دادۀ باز فهارس')) . '</a>']) !!}
        </p>
    @endif

    @if(auth()->user()?->can('pages.manage'))
        <p class="pt-6 border-t border-line text-xs">
            <a href="{{ route('admin.pages.edit', $page) }}" class="text-cinnabar hover:underline font-bold">{{ __('ویرایش این صفحه در پنل') }}</a>
        </p>
    @endif
</article>
@endsection
