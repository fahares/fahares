@extends('layouts.app')

@section('title', __('لغو اشتراک | فهارس'))

@section('content')
<div class="max-w-xl mx-auto px-4 sm:px-6 py-12">
    <div class="p-8 rounded-sm bg-surface border border-line shadow-sm text-center space-y-3">
        <h1 class="text-lg font-bold text-ink">{{ __('اشتراک لغو شد') }}</h1>
        <p class="text-sm text-ink/80">{{ __('دیگر برای «:label» از راه :channel اعلانی دریافت نمی‌کنید.', ['label' => __($label), 'channel' => __($channel)]) }}</p>
        <p class="text-xs text-muted">{!! __('هر زمان بخواهید، می‌توانید آن را در :link دوباره روشن کنید.', ['link' => '<a href="' . e(route('notifications.settings')) . '" class="text-cinnabar hover:underline font-bold">' . e(__('تنظیمات اعلان')) . '</a>']) !!}</p>
    </div>
</div>
@endsection
