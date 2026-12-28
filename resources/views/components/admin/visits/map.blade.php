@props(['views', 'link', 'chosen' => null, 'note' => null])
@php
    use App\Support\Fa;
    $map = \App\Support\WorldMap::shapes();
    $steps = \App\Support\WorldMap::STEPS;
    // A country's colour is one of five steps of one hue: a scale even in the counts would show one or two countries only
    $fill = function (string $code) use ($views, $steps) {
        $n = $views[$code]['n'] ?? 0;
        $step = count(array_filter($steps, fn ($from) => $n >= $from));

        return $step ? 'color-mix(in srgb, var(--cinnabar) ' . (15 + 17 * $step) . '%, var(--paper))' : 'color-mix(in srgb, var(--line) 55%, var(--paper))';
    };
    $title = fn (string $code) => $views[$code]['label'] . ': ' . Fa::num($views[$code]['n']) . ' بازدید';
@endphp
{{-- The views of each country (App\Support\WorldMap); the list of countries beside it holds the same numbers --}}
<x-ui.card class="space-y-3" data-visit-map>
    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <h2 class="rubric text-base">نقشۀ بازدید کشورها</h2>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-muted">
            <span>بازدید:</span>
            @foreach($steps as $i => $from)
                <span class="inline-flex items-center gap-1"><i class="inline-block w-3 h-3 rounded-[2px]" style="background: color-mix(in srgb, var(--cinnabar) {{ 32 + 17 * $i }}%, var(--paper))"></i>{{ isset($steps[$i + 1]) ? Fa::num($from) . ' تا ' . Fa::num($steps[$i + 1] - 1) : Fa::num($from) . ' و بیشتر' }}</span>
            @endforeach
        </div>
    </div>
    <svg viewBox="0 0 {{ $map['width'] }} {{ $map['height'] }}" class="w-full h-auto" dir="ltr" role="group" aria-label="نقشۀ جهان با شمار بازدید هر کشور" stroke="var(--paper)" stroke-width="0.6" stroke-linejoin="round">
        @foreach($map['countries'] as $code => $path)
            @if(isset($views[$code]))
                <a href="{{ $link(['country' => $code]) }}" aria-label="{{ $title($code) }}" class="hover:opacity-75"><path d="{{ $path }}" fill="{{ $fill($code) }}" @if($chosen === $code) stroke="var(--ink)" stroke-width="1.5" @endif><title>{{ $title($code) }}</title></path></a>
            @else
                <path d="{{ $path }}" fill="{{ $fill('') }}"/>
            @endif
        @endforeach
        @foreach($map['dots'] as $code => [$x, $y])
            @if(isset($views[$code]))
                <a href="{{ $link(['country' => $code]) }}" aria-label="{{ $title($code) }}" class="hover:opacity-75"><circle cx="{{ $x }}" cy="{{ $y }}" r="4" fill="{{ $fill($code) }}" @if($chosen === $code) stroke="var(--ink)" stroke-width="1.5" @endif><title>{{ $title($code) }}</title></circle></a>
            @endif
        @endforeach
    </svg>
    <p class="text-[11px] text-muted">با کلیک روی هر کشور، همۀ گزارش‌ها به آن کشور محدود می‌شود. {{ $note }} <a href="https://www.naturalearthdata.com" class="underline" rel="noopener" target="_blank">نقشه: Natural Earth</a></p>
</x-ui.card>
