@props(['name', 'alt', 'legend'])
{{-- A figure of «راهنمای مشارکت» (step 14.620): the computer and the phone screenshot, each with its numbered pins
     (App\Support\ContributeGuide) and its legend; the page's `dev` shows one. `legend`: ['desktop' => [...],
     'mobile' => [...] or null for the computer's], sentences already translated, their links built by the page. --}}
@use('App\Support\Num')
@php $shots = \App\Support\ContributeGuide::FIGURES[$name]; @endphp
@foreach(['desktop', 'mobile'] as $dev)
    @php $shot = $shots[$dev]; $items = $legend[$dev] ?? $legend['desktop']; @endphp
    <figure x-show="dev === '{{ $dev }}'" @if($dev === 'mobile') x-cloak @endif data-guide-figure="{{ $name }}-{{ $dev }}"
            @class(['m-0', 'sm:flex sm:items-start sm:gap-6' => $dev === 'mobile'])>
        <div @class(['relative overflow-hidden bg-surface',
                     'border border-line rounded-md shadow-sm' => $dev === 'desktop',
                     'flex-none w-full max-w-[340px] mx-auto sm:mx-0 sm:w-[300px] rounded-[22px] border-[6px] border-ink' => $dev === 'mobile'])>
            <img src="{{ asset('images/guide/contribute/' . $name . '-' . $dev . '.webp') }}" width="{{ $shot['w'] }}" height="{{ $shot['h'] }}"
                 alt="{{ $alt }}" loading="lazy" decoding="async" class="block w-full h-auto">
            @foreach($shot['rings'] as [$right, $top, $width, $height])
                <span class="absolute border-[3px] border-cinnabar rounded-lg" aria-hidden="true"
                      style="right: {{ $right }}%; top: {{ $top }}%; width: {{ $width }}%; height: {{ $height }}%"></span>
            @endforeach
            @foreach($shot['pins'] as [$n, $right, $top])
                <span class="absolute flex items-center justify-center w-6 h-6 sm:w-7 sm:h-7 translate-x-1/2 -translate-y-1/2 rounded-full bg-cinnabar text-white text-xs sm:text-sm font-bold ring-2 ring-white shadow"
                      aria-hidden="true" style="right: {{ $right }}%; top: {{ $top }}%">{{ Num::digits((string) $n) }}</span>
            @endforeach
        </div>
        <ol @class(['list-none p-0 space-y-2.5 text-sm sm:text-[15px] leading-7 text-ink', 'mt-4' => $dev === 'desktop', 'mt-4 sm:mt-0' => $dev === 'mobile'])>
            @foreach($items as $i => $text)
                <li class="flex gap-2.5">
                    <span class="flex-none flex items-center justify-center w-6 h-6 mt-0.5 rounded-full bg-cinnabar text-white text-xs font-bold">{{ Num::digits((string) ($i + 1)) }}</span>
                    <span>{!! $text !!}</span>
                </li>
            @endforeach
        </ol>
    </figure>
@endforeach
