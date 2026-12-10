@extends('layouts.app')

@section('title', __('تأیید ایمیل | فهارس'))

@section('content')
<div class="max-w-xl mx-auto px-4 sm:px-6 py-12">
    <div class="p-8 rounded-sm bg-surface border border-line shadow-sm space-y-4 text-center">
        <h1 class="text-lg font-bold text-ink">{{ __('تأیید ایمیل') }}</h1>
        <p class="text-sm text-ink/80 leading-relaxed">
            {!! __('پیوند تأیید به :email فرستاده می‌شود. با تأیید ایمیل، نام شما کنار پیشنهادهایی که اجازۀ نمایش نام را داده‌اید منتشر می‌شود، و پیشنهادهایی که پیش‌تر بدون ورود و با همین ایمیل فرستاده بودید به حساب شما وصل می‌شوند.', ['email' => '<strong dir="ltr">' . e(auth()->user()->email) . '</strong>']) !!}
        </p>
        @if(session('info'))
            <div class="p-3 rounded-sm bg-sky-50 dark:bg-sky-950/30 border border-sky-200 dark:border-sky-900 text-sky-800 dark:text-sky-200 text-xs font-bold">{{ session('info') }}</div>
        @endif
        <form action="{{ route('verification.send') }}" method="POST">
            @csrf
            <button type="submit" class="px-5 py-2.5 bg-cinnabar text-on-cinnabar hover:opacity-90 rounded-sm text-sm font-bold transition">{{ __('فرستادن پیوند تأیید') }}</button>
        </form>
    </div>
</div>
@endsection
