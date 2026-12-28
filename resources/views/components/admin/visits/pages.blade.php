@props(['title', 'pages', 'note' => null, 'more' => null, 'groups' => false, 'report' => null])
@php use App\Support\Fa; use App\Support\PageViews; use App\Support\Referrers; @endphp
{{-- A short list of records and pages with their views (and, for landing pages, the ways in; for movers, the change) --}}
<x-ui.card class="space-y-2">
    <div class="flex items-baseline justify-between gap-2">
        <h2 class="rubric text-base">{{ $title }}</h2>
        @if($more)<a href="{{ $more }}" class="text-xs text-cinnabar hover:underline whitespace-nowrap">بیشتر</a>@endif
    </div>
    @if($note)<p class="text-[11px] text-muted">{{ $note }}</p>@endif
    <ul class="divide-y divide-line">
        @forelse($pages as $page)
            <li class="flex items-baseline gap-3 py-1.5">
                <span class="min-w-0 flex-1">
                    <span class="text-[11px] text-muted">{{ PageViews::TYPE_LABELS[$page->type] ?? $page->type }}:</span>
                    @if($page->url)
                        <a href="{{ $page->url }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $page->label }}</a>
                    @else
                        <span class="text-muted">{{ $page->label }} (یافت نشد)</span>
                    @endif
                    @if($report)<a href="{{ $report(['page' => $page->type . '|' . $page->ref]) }}" class="text-[11px] text-cinnabar hover:underline whitespace-nowrap ms-1.5" aria-label="گزارش {{ $page->label }}">گزارش</a>@endif
                    @if($groups)<span class="block text-[11px] text-muted">{{ collect($page->groups)->map(fn ($n, $g) => (Referrers::GROUPS[$g] ?? $g) . ' ' . Fa::num($n))->implode('، ') }}</span>@endif
                </span>
                @if(isset($page->now))
                    <span class="tabular-nums text-muted whitespace-nowrap text-xs">{{ Fa::num((int) $page->before) }} ← <b class="text-ink">{{ Fa::num((int) $page->now) }}</b></span>
                @else
                    <span class="tabular-nums whitespace-nowrap">{{ Fa::num($page->views) }}</span>
                @endif
            </li>
        @empty
            <li class="py-2 text-xs text-muted">موردی نیست.</li>
        @endforelse
    </ul>
</x-ui.card>
