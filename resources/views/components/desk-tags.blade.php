@props(['tags' => [], 'current' => null, 'url'])
{{-- The user's tags as filters of a desk tab, the most used first (step 14.596): the one chosen marked, with a way out. --}}
@if($tags || $current)
    <nav class="flex flex-wrap items-center gap-1.5 text-[11px]" aria-label="{{ __('برچسب‌ها') }}" data-desk-tags>
        <span class="text-muted">{{ __('برچسب‌ها:') }}</span>
        @foreach(array_slice($tags, 0, 30, true) as $tag => $n)
            <a href="{{ $url($current === $tag ? null : $tag) }}"
               class="px-2 py-0.5 rounded-full border transition {{ $current === $tag ? 'border-cinnabar bg-cinnabar text-white' : 'border-line text-muted hover:text-cinnabar' }}">#{{ $tag }} <span class="opacity-70">{{ \App\Support\Num::num($n) }}</span></a>
        @endforeach
        @if($current)<a href="{{ $url(null) }}" class="text-muted hover:text-cinnabar">{{ __('× همه') }}</a>@endif
    </nav>
@endif
