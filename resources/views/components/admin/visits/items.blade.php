@props(['items', 'head', 'search' => false, 'type' => null, 'report' => null])
@php use App\Support\Fa; $most = max(1, (int) $items->max('views')); @endphp
{{-- The most viewed of a kind as a table, with a bar under each count; «search» filters the rows by «find» of the section --}}
<x-admin.table>
    <x-slot:head>
        <x-admin.th>{{ $head }}</x-admin.th>
        <x-admin.th>بازدید</x-admin.th>
        <x-admin.th>بازدیدکنندۀ روزانه</x-admin.th>
    </x-slot:head>
    @foreach($items as $item)
        <x-admin.row :data-label="$search ? $item->label : null" :x-show="$search ? '! find.trim() || $el.dataset.label.includes(find.trim())' : null">
            <x-admin.cell main>
                @if($item->url)
                    <a href="{{ $item->url }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $item->label }}</a>
                @else
                    <span class="text-muted">{{ $item->label }} (یافت نشد)</span>
                @endif
                @if($report)<a href="{{ $report(['page' => $type . '|' . $item->ref]) }}" class="text-[11px] text-cinnabar hover:underline whitespace-nowrap ms-1.5" aria-label="گزارش {{ $item->label }}">گزارش</a>@endif
            </x-admin.cell>
            <x-admin.cell label="بازدید" class="tabular-nums md:w-32">{{ Fa::num($item->views) }}
                <div class="hidden md:block h-1 mt-1 bg-line/60 rounded-full overflow-hidden"><div class="h-full bg-cinnabar/80 rounded-full" style="width: {{ round(100 * $item->views / $most, 1) }}%"></div></div>
            </x-admin.cell>
            <x-admin.cell label="بازدیدکنندۀ روزانه" class="tabular-nums md:w-36">{{ Fa::num($item->visitors) }}</x-admin.cell>
        </x-admin.row>
    @endforeach
</x-admin.table>
