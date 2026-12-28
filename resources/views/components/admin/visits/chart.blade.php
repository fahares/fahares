@props(['title', 'chart', 'note' => null, 'head' => 'روز'])
@php use App\Support\Fa; @endphp
{{-- A chart by day (resources/js/visit-charts.js), its legend whose items switch a line off, and its numbers as a table --}}
<x-ui.card class="space-y-3" data-visit-figure>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="rubric text-base">{{ $title }}</h2>
        <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
            @foreach($chart['series'] as $series)
                <button type="button" data-visit-series="{{ $series['name'] }}" aria-pressed="true"
                        class="inline-flex items-center gap-1.5 px-2 py-0.5 border border-line rounded-sm text-ink hover:border-cinnabar cursor-pointer aria-[pressed=false]:opacity-40">
                    <span class="w-2.5 h-2.5 rounded-[2px]" style="background: var(--{{ $series['color'] === 'muted' ? 'muted' : 'visit-' . $series['color'] }})"></span>{{ $series['name'] }}
                </button>
            @endforeach
        </div>
    </div>
    @if($note)<p class="text-[11px] text-muted">{{ $note }}</p>@endif
    <div class="h-72" data-visit-chart="{{ json_encode($chart, JSON_UNESCAPED_UNICODE) }}" role="img" aria-label="{{ $title }}؛ عددها در جدول زیر نمودار"></div>
    <details class="text-xs">
        <summary class="cursor-pointer text-muted hover:text-cinnabar w-fit">عددهای نمودار</summary>
        <div class="mt-2 max-h-80 overflow-auto border border-line">
            <table class="w-full text-right tabular-nums">
                <thead class="sticky top-0 bg-paper text-muted"><tr>
                    <th class="px-3 py-1.5">{{ $head }}</th>
                    @foreach($chart['series'] as $series)<th class="px-3 py-1.5">{{ $series['name'] }}</th>@endforeach
                </tr></thead>
                <tbody class="divide-y divide-line">
                    @foreach(array_reverse(array_keys($chart['days'])) as $i)
                        <tr>
                            <td class="px-3 py-1">{{ $chart['days'][$i] }}</td>
                            @foreach($chart['series'] as $series)<td class="px-3 py-1">{{ ($series['data'][$i] ?? null) === null ? '—' : Fa::num($series['data'][$i]) }}</td>@endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
</x-ui.card>
