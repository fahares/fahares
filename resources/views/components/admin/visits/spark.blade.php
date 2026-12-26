@props(['line' => []])
@php
    // Oldest at the right, as in the charts; a null (an estimated day of a share) breaks the line
    $count = count($line);
    $most = max(1, ...array_map(fn ($n) => (int) $n, $line ?: [0]));
    $path = '';
    $pen = false;
    foreach (array_values($line) as $i => $n) {
        if ($n === null) {
            $pen = false;
            continue;
        }
        $path .= ($pen ? 'L' : 'M') . round(100 - 100 * $i / max(1, $count - 1), 2) . ' ' . round(23 - 21 * $n / $most, 2);
        $pen = true;
    }
@endphp
@if($count > 2 && $path !== '')
    <svg viewBox="0 0 100 24" preserveAspectRatio="none" class="w-full h-6 text-cinnabar" aria-hidden="true">
        <path d="{{ $path }}" fill="none" stroke="currentColor" stroke-width="1.5" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>
    </svg>
@endif
