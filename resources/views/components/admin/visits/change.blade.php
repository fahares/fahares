@props(['change' => null, 'short' => false])
@php
    use App\Support\Fa;
    // «percent» is a relative change of a count; «points» the change of a share, in percentage points
    $by = $change['percent'] ?? $change['points'] ?? null;
    $round = $by === null ? 0 : round($by, isset($change['points']) && abs($by) < 10 ? 1 : 0);
@endphp
{{-- A change against the days before: an arrow, a number and, for a share, «واحد» --}}
@if($by !== null)
    <span {{ $attributes->class(['inline-flex items-center gap-0.5 text-[11px] tabular-nums whitespace-nowrap', 'text-emerald-700 dark:text-emerald-400' => $round > 0, 'text-cinnabar' => $round < 0, 'text-muted' => $round == 0]) }}>
        <span aria-hidden="true">{{ $round > 0 ? '▲' : ($round < 0 ? '▼' : '•') }}</span>
        <span class="sr-only">{{ $round > 0 ? 'افزایش' : ($round < 0 ? 'کاهش' : 'بی تغییر') }}</span>
        {{ Fa::digits(str_replace('.', '٫', (string) abs($round))) }}{{ isset($change['points']) ? ($short ? ' واحد' : ' واحد درصد') : '٪' }}
    </span>
@endif
