@props(['tiles'])
{{-- Headline numbers: label, value, note, change against the days before, and a small line by day --}}
@foreach($tiles as $tile)
    <x-ui.card class="!p-4 flex flex-col gap-1">
        <div class="text-xs text-muted">{{ $tile['label'] }}</div>
        <div class="flex flex-wrap items-baseline gap-x-2">
            <span class="text-2xl font-bold text-ink tabular-nums">{{ $tile['value'] }}</span>
            <x-admin.visits.change :change="$tile['change']" short />
        </div>
        <div class="text-[11px] text-muted">{{ $tile['note'] }}</div>
        <div class="mt-auto pt-1"><x-admin.visits.spark :line="$tile['line']" /></div>
    </x-ui.card>
@endforeach
