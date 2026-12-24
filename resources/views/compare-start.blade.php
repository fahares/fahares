@extends('layouts.app')

@section('title', __('مقایسۀ نسخه‌های یک اثر') . ' | ' . __('فهارس'))
@section('robots', 'noindex, nofollow')

@section('content')
{{-- The comparison of one copy, opened from outside the site (step 14.813): see CompareController::show --}}
<div class="max-w-xl mx-auto px-4 py-16 text-center space-y-5" data-compare-start>
    <h1 class="font-naskh text-2xl font-bold text-ink">{{ __('مقایسۀ نسخه‌های یک اثر') }}</h1>
    <p class="text-sm text-muted">{{ __('برای دیدن این نسخه و برگزیدن نسخه‌های دیگر همان اثر، ادامه دهید.') }}</p>
    <form method="get" action="{{ route('compare') }}">
        <input type="hidden" name="ms" value="{{ $id }}">
        <x-ui.btn type="submit">{{ __('ادامه') }}</x-ui.btn>
    </form>
</div>
@endsection
