@if ($paginator->hasPages())
    <nav role="navigation" aria-label="{{ __('ناوبری صفحات') }}" class="flex flex-col sm:flex-row items-center justify-between gap-4 py-4">

        {{-- Results Summary Count --}}
        <div class="text-xs sm:text-sm text-muted font-medium">
            @php
                $pn = fn ($n) => app()->getLocale() === config('locales.default') ? number_format($n) : \App\Support\Num::num($n);
            @endphp
            @if ($paginator->firstItem())
                {!! __('نمایش :from تا :to از مجموع :total نتیجه', [
                    'from' => '<span class="font-bold text-ink">' . e($pn($paginator->firstItem())) . '</span>',
                    'to' => '<span class="font-bold text-ink">' . e($pn($paginator->lastItem())) . '</span>',
                    'total' => '<span class="font-bold text-cinnabar">' . e($pn($paginator->total())) . '</span>',
                ]) !!}
            @else
                {!! __('نمایش :count نتیجه', ['count' => '<span class="font-bold text-cinnabar">' . e($pn($paginator->count())) . '</span>']) !!}
            @endif
        </div>

        {{-- Mobile Pagination (Prev / Next Buttons) --}}
        <div class="flex items-center justify-between w-full sm:hidden gap-2">
            @if ($paginator->onFirstPage())
                <span class="px-4 py-2 text-xs font-semibold text-stone-300 dark:text-stone-600 bg-surface border border-line rounded-xl cursor-not-allowed">
                    {{ __('صفحه قبلی') }}
                </span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="px-4 py-2 text-xs font-semibold text-ink hover:text-cinnabar bg-surface border border-line rounded-xl shadow-xs transition">
                    {{ __('صفحه قبلی') }}
                </a>
            @endif

            <span class="text-xs text-stone-500 font-medium">
                {{ __('صفحۀ :page از :last', ['page' => $pn($paginator->currentPage()), 'last' => $pn($paginator->lastPage())]) }}
            </span>

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="px-4 py-2 text-xs font-semibold text-ink hover:text-cinnabar bg-surface border border-line rounded-xl shadow-xs transition">
                    {{ __('صفحه بعدی') }}
                </a>
            @else
                <span class="px-4 py-2 text-xs font-semibold text-stone-300 dark:text-stone-600 bg-surface border border-line rounded-xl cursor-not-allowed">
                    {{ __('صفحه بعدی') }}
                </span>
            @endif
        </div>

        {{-- Desktop Pagination Elements --}}
        <div class="hidden sm:flex items-center gap-1 bg-surface p-1.5 rounded-2xl border border-line shadow-xs">
            
            {{-- Previous Page Link (Points Right in RTL) --}}
            @if ($paginator->onFirstPage())
                <span aria-disabled="true" aria-label="{{ __('صفحه قبلی') }}" class="w-9 h-9 inline-flex items-center justify-center text-stone-300 dark:text-stone-700 rounded-xl cursor-not-allowed">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                    </svg>
                </span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" aria-label="{{ __('صفحه قبلی') }}" title="{{ __('صفحه قبلی') }}" class="w-9 h-9 inline-flex items-center justify-center text-ink/80 hover:text-cinnabar hover:bg-amber-50 dark:hover:bg-stone-800/80 rounded-xl transition">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                    </svg>
                </a>
            @endif

            {{-- Numbers & Dots --}}
            @foreach ($elements as $element)
                {{-- Separator ... --}}
                @if (is_string($element))
                    <span class="w-8 h-9 inline-flex items-center justify-center text-xs text-stone-400 font-medium">
                        {{ $element }}
                    </span>
                @endif

                {{-- Page Links Array --}}
                @if (is_array($element))
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <span aria-current="page" class="min-w-9 h-9 px-2.5 inline-flex items-center justify-center text-xs font-bold text-on-cinnabar bg-cinnabar rounded-xl shadow-xs">
                                {{ $page }}
                            </span>
                        @else
                            <a href="{{ $url }}" class="min-w-9 h-9 px-2.5 inline-flex items-center justify-center text-xs font-semibold text-ink hover:text-cinnabar hover:bg-amber-50/80 dark:hover:bg-stone-800/80 rounded-xl transition" aria-label="برو به صفحه {{ $page }}">
                                {{ $page }}
                            </a>
                        @endif
                    @endforeach
                @endif
            @endforeach

            {{-- Next Page Link (Points Left in RTL) --}}
            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" aria-label="{{ __('صفحه بعدی') }}" title="{{ __('صفحه بعدی') }}" class="w-9 h-9 inline-flex items-center justify-center text-ink/80 hover:text-cinnabar hover:bg-amber-50 dark:hover:bg-stone-800/80 rounded-xl transition">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </a>
            @else
                <span aria-disabled="true" aria-label="{{ __('صفحه بعدی') }}" class="w-9 h-9 inline-flex items-center justify-center text-stone-300 dark:text-stone-700 rounded-xl cursor-not-allowed">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </span>
            @endif

        </div>

    </nav>
@endif
