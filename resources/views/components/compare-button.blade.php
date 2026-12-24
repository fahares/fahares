@props(['manuscript'])
{{-- The «مقایسه» button of a copy's page: opens the comparison of its work's copies (step 14.570). Shown to every reader,
     guests too, since the comparison is open to all (step 14.670). --}}
<form method="get" action="{{ route('compare') }}" class="inline-flex"><input type="hidden" name="ms" value="{{ $manuscript->getKey() }}"><button type="submit" data-compare-button
   class="inline-flex items-center gap-1 px-3 py-1 rounded-full border border-line-strong text-xs text-muted hover:border-gold hover:text-cinnabar transition"
   title="{{ __('مقایسۀ این نسخه با نسخه‌های دیگر همین اثر، در ستون‌ها') }}">
    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 4v16M15 4v16M4 4h16v16H4z"/></svg>
    <span>{{ __('مقایسه') }}</span>
</button></form>
