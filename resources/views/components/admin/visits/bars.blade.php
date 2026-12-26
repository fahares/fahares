@props(['title', 'bars', 'note' => null, 'empty' => 'موردی نیست.', 'more' => null])
@php
    use App\Support\Fa;
    $most = max(1, ...array_column($bars, 'share') ?: [1]);
@endphp
{{-- A list of counts with a bar for each share; «color» is the slot the item has in the chart beside it --}}
<x-ui.card class="space-y-2.5">
    <div class="flex items-baseline justify-between gap-2">
        <h2 class="rubric text-base">{{ $title }}</h2>
        @if($more)<a href="{{ $more }}" class="text-xs text-cinnabar hover:underline whitespace-nowrap">بیشتر</a>@endif
    </div>
    @if($note)<p class="text-[11px] text-muted">{{ $note }}</p>@endif
    {{ $slot }}
    @forelse($bars as $bar)
        <div>
            <div class="flex items-baseline gap-2">
                <span class="text-ink min-w-0 break-words"><bdi>{{ $bar['label'] }}</bdi></span>
                <span class="ms-auto flex items-baseline gap-2 tabular-nums whitespace-nowrap">
                    <x-admin.visits.change :change="$bar['change'] ?? null" short />
                    <span class="text-ink">{{ Fa::num($bar['n']) }}</span>
                    <span class="text-[11px] text-muted w-9 text-end">{{ $bar['share'] > 0 && $bar['share'] < 1 ? 'زیر ۱' : Fa::digits((int) round($bar['share'])) }}٪</span>
                </span>
            </div>
            <div class="h-1.5 mt-1 bg-line/60 rounded-full overflow-hidden">
                <div class="h-full rounded-full {{ isset($bar['color']) ? '' : 'bg-cinnabar/80' }}" style="width: {{ round(100 * $bar['share'] / $most, 1) }}%;@isset($bar['color']) background: var(--visit-{{ $bar['color'] }})@endisset"></div>
            </div>
        </div>
    @empty
        <p class="text-xs text-muted">{{ $empty }}</p>
    @endforelse
</x-ui.card>
