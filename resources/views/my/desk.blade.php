@extends('layouts.app')

@section('title', __('میز کار') . ' | ' . __('فهارس'))
@section('meta_description', __('یادداشت‌ها، نشان‌ها، پروژه‌ها، دنبال‌شده‌ها و بازدیدهای اخیر شما در فهارس'))

@section('content')
@php
    use App\Support\Num;
    $jsLocale = \App\Support\JsStrings::locale();
    $tabs = [
        'notes' => [__('یادداشت‌ها'), $noteTotal],
        'bookmarks' => [__('نشان‌ها'), $total],
        'projects' => [__('پروژه‌ها'), $projectTotal],
        'reading' => [__('صف خواندن'), $readingTotal],
        'follows' => [__('دنبال‌شده‌ها'), $followTotal],
        'recent' => [__('بازدیدهای اخیر'), $recentTotal],
    ];
@endphp
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6"
     x-data="{
        csrf: @js(csrf_token()), fmt(n) { return Number(n).toLocaleString(@js($jsLocale)) }, base: @js(\App\Support\Locales::to('/my/desk/bookmarks')),
        async request(url, method, body) {
            const res = await fetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf }, body: body ? JSON.stringify(body) : null });
            if (! res.ok) { alert('{{ __('ذخیره نشد؛ دوباره بکوشید.') }}'); throw new Error(res.status); }
            return res.json();
        },
        send(id, method, body) { return this.request(this.base + '/' + id, method, body) },
     }">

    <div class="bg-surface p-6 sm:p-8 rounded-sm border border-line shadow-sm space-y-5">
        <div class="flex items-center gap-3">
            <a href="{{ route('profile') }}" title="{{ __('تصویر کاربر') }}"><x-ui.avatar :user="auth()->user()" size="lg" /></a>
            <div class="min-w-0">
                <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink leading-relaxed">{{ __('میز کار') }}</h1>
                <p class="mt-1 text-xs text-muted">{!! __('یادداشت‌ها، نشان‌ها، پروژه‌ها، صف خواندن، جست‌وجوها و رکوردهایی که دنبال می‌کنید و صفحه‌هایی که اخیراً دیده‌اید؛ همه فقط برای خودتان. در هر صفحه، دکمۀ گرد پایین صفحه یا کلید :key یادداشت سریع را باز می‌کند.', ['key' => '<kbd class="px-1 rounded border border-line-strong">n</kbd>']) !!}</p>
            </div>
        </div>
        <dl class="grid grid-cols-3 gap-3 text-center" data-desk-summary>
            @foreach([['pending', __('پیشنهاد در انتظار داوری'), route('my.suggestions')], ['messages', __('پیام تازه'), route('my.messages')], ['notifications', __('اعلان خوانده‌نشده'), route('notifications.index')]] as [$key, $label, $url])
                <a href="{{ $url }}" class="p-3 rounded-sm bg-paper border border-line hover:border-gold transition">
                    <dd class="text-xl font-bold {{ $summary[$key] ? 'text-cinnabar' : 'text-muted' }}">{{ Num::num($summary[$key]) }}</dd>
                    <dt class="text-[11px] text-muted">{{ $label }}</dt>
                </a>
            @endforeach
        </dl>
    </div>

    <nav class="flex overflow-x-auto border-b border-line text-sm whitespace-nowrap" aria-label="{{ __('بخش‌های میز کار') }}" data-desk-tabs>
        @foreach($tabs as $key => [$label, $n])
            <a href="{{ route('desk', ['tab' => $key]) }}" @if($tab === $key) aria-current="page" @endif
               class="px-4 py-2 -mb-px border-b-2 transition {{ $tab === $key ? 'border-cinnabar text-cinnabar font-bold' : 'border-transparent text-muted hover:text-ink' }}">
                {{ $label }} <span class="text-[11px] {{ $tab === $key ? '' : 'text-muted' }}">{{ Num::num($n) }}</span>
            </a>
        @endforeach
    </nav>

    @include('my.desk-' . $tab)

    @include('my.desk-question')
</div>
@endsection
