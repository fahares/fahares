@if ($paginator->hasPages())
    <nav role="navigation" aria-label="{{ __('ناوبری صفحات') }}" class="flex items-center justify-between gap-3 py-4">

        @if ($paginator->onFirstPage())
            <span class="px-4 py-2 text-xs font-semibold text-stone-300 dark:text-stone-600 bg-surface border border-line rounded-xl cursor-not-allowed">
                {{ __('صفحه قبلی') }}
            </span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="px-4 py-2 text-xs font-semibold text-ink hover:text-cinnabar bg-surface border border-line rounded-xl shadow-xs transition">
                {{ __('صفحه قبلی') }}
            </a>
        @endif

        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="px-4 py-2 text-xs font-semibold text-ink hover:text-cinnabar bg-surface border border-line rounded-xl shadow-xs transition">
                {{ __('صفحه بعدی') }}
            </a>
        @else
            <span class="px-4 py-2 text-xs font-semibold text-stone-300 dark:text-stone-600 bg-surface border border-line rounded-xl cursor-not-allowed">
                {{ __('صفحه بعدی') }}
            </span>
        @endif

    </nav>
@endif
