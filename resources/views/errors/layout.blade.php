{{--
    The error pages of the public site in its own frame (header, footer, search): 404, 403, 419, 429 and any other 4xx.
    A 5xx page is plain (errors/plain), since the frame needs the database and may be what failed.
    An address no route matched ran no middleware, so its language is read here from its prefix (/ar/…).
--}}
@php
    if (request()->route() === null) {
        $prefix = request()->segment(1);
        foreach (\App\Support\Locales::publicCodes() as $code) {
            if ($prefix !== null && \App\Support\Locales::prefix($code) === $prefix) {
                app()->setLocale($code);
            }
        }
    }
    $status = isset($exception) && method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : 404;
@endphp
@extends('layouts.app')

@section('title', $__env->yieldContent('heading') . ' | ' . __('فهارس'))
@section('robots', 'noindex, follow')

@section('content')
<section class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 py-14 sm:py-20 text-center">

    <div class="relative inline-flex items-center justify-center mb-6" aria-hidden="true">
        <img src="{{ \App\Support\VersionedAsset::url('images/brand/shamseh-256.png') }}" alt="" width="160" height="160"
             class="w-32 h-32 sm:w-40 sm:h-40 opacity-[0.13] dark:opacity-20 select-none">
        <span class="absolute inset-0 flex items-center justify-center font-naskh font-bold text-cinnabar text-[44px] sm:text-[56px] leading-none tracking-wide">
            {{ \App\Support\Num::digits((string) $status) }}
        </span>
    </div>

    <h1 class="font-naskh text-[26px] sm:text-[34px] font-bold leading-[1.6] text-ink text-balance">@yield('heading')</h1>

    <div class="jadval w-24 mx-auto my-5" aria-hidden="true"></div>

    <p class="text-[15px] sm:text-base leading-8 text-muted text-pretty max-w-xl mx-auto">@yield('message')</p>

    @hasSection('search')
        <form action="{{ route('search') }}" method="GET" class="relative mt-8 max-w-lg mx-auto group">
            <input type="hidden" name="scope" value="all">
            <label for="error-search" class="sr-only">{{ __('جست‌وجو') }}</label>
            <input type="text" name="q" id="error-search" autocomplete="off" placeholder="{{ __('عنوان اثر، نام مؤلف یا کتابخانه') }}"
                   class="w-full ps-10 pe-24 py-3 bg-surface text-ink placeholder:text-muted text-base rounded-sm border border-line-strong focus:border-cinnabar focus:ring-4 focus:ring-cinnabar/15 outline-none transition">
            <svg class="absolute start-3.5 top-1/2 -translate-y-1/2 w-5 h-5 text-muted group-focus-within:text-cinnabar transition pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            <button type="submit" class="absolute end-1.5 top-1/2 -translate-y-1/2 px-4 py-2 bg-cinnabar text-on-cinnabar font-semibold rounded-sm text-sm hover:opacity-90 transition cursor-pointer">{{ __('جست‌وجو') }}</button>
        </form>
    @endif

    <div class="mt-8 flex flex-wrap items-center justify-center gap-2.5">
        @yield('actions')
        <x-ui.btn :href="route('home')" variant="primary">{{ __('صفحۀ نخست') }}</x-ui.btn>
        <x-ui.btn :href="route('search')">{{ __('جست‌وجوی پیشرفته') }}</x-ui.btn>
        <x-ui.btn variant="ghost" x-data x-show="history.length > 1" x-cloak @click="history.back()">{{ __('بازگشت به صفحۀ پیش') }}</x-ui.btn>
    </div>

    @hasSection('footnote')
        <p class="mt-10 text-sm text-muted">@yield('footnote')</p>
    @endif
</section>
@endsection
