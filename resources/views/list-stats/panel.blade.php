{{--
    The small summary of a long list on its record page (backlog item 106, step 14.453): the three first cities of
    copying, the copies of each century in a small bar, and the share of autographs and illuminated copies, each with
    the number of copies it rests on. The full charts stay on the insights page the button leads to. $stats is
    ListStats::for(). On a work's page a century or the autographs filter the page's own list of copies (the copy
    filters of item 79); elsewhere they lead to the insights page.
--}}
@php
    use App\Support\Num;
    use App\Support\ListStats;

    $param = $stats['param'];
    $id = (int) $stats['id'];
    $what = match ($param) {
        'author' => __('نسخه از آثارش'),
        'scribe' => __('نسخۀ کتابت‌شده'),
        'subject' => __('نسخه از آثار این موضوع'),
        default => __('نسخه'),
    };
    $total = $stats['total'];
    $centuries = $stats['centuries'];
    if ($centuries) {
        $centuries = array_replace(array_fill_keys(range(min(array_keys($centuries)), max(array_keys($centuries))), 0), $centuries);
    }
    $peak = $centuries ? max($centuries) : 0;
    // A scribe's works by century of composition: [known, estimated] for each century from the first to the last
    $workCenturies = [];
    $estimatedTotal = 0;
    if ($param === 'scribe' && ($works = $stats['works'] ?? null) && ($keys = array_keys($works['known'] + $works['estimated']))) {
        foreach (range(min($keys), max($keys)) as $c) {
            $workCenturies[$c] = [$works['known'][$c] ?? 0, $works['estimated'][$c] ?? 0];
        }
        $estimatedTotal = array_sum($works['estimated']);
    }
    $workPeak = $workCenturies ? max(array_map('array_sum', $workCenturies)) : 0;
    $url = fn (array $more = []) => ListStats::url($param, $id, $more);
    $workKey = $param === 'work' ? \App\Models\Work::find($id)?->getRouteKey() : null;
    $local = $workKey ? fn (array $f) => route('works.show', ['id' => $workKey] + $f) . '#manuscripts' : null;
    $filter = $local ?? $url;
@endphp
<div class="mb-4 border border-line bg-surface px-4 py-3 grid gap-4 sm:grid-cols-3 text-sm" data-list-stats="{{ $param }}">
    <div class="min-w-0">
        <div class="text-xs font-bold text-muted mb-1.5">{{ __('شهرهای کتابت') }}</div>
        <p class="-mt-1 mb-1.5 text-[11px] text-muted leading-relaxed">{{ __('جای کتابت، چنان‌که فهرست‌ها نوشته‌اند') }}</p>
        @if($stats['cities'])
            <ol class="space-y-0.5">
                @foreach($stats['cities'] as $row)
                    <li class="flex items-baseline gap-2">
                        <a href="{{ $url(['copy_city' => $row['city']]) }}" rel="nofollow" class="text-ink hover:text-cinnabar transition">{{ \App\Support\Vocab::term($row['city']) }}</a>
                        <span class="leader" aria-hidden="true"></span>
                        <span class="text-xs text-muted tabular-nums">{{ Num::num($row['count']) }}</span>
                    </li>
                @endforeach
            </ol>
            <p class="mt-1 text-[11px] text-muted" data-list-stats-placed>{{ __(':placed از :total :what محل کتابت دارند', ['placed' => Num::num($stats['placed']), 'total' => Num::num($total), 'what' => $what]) }}</p>
        @else
            <p class="text-xs text-muted">{{ __('هیچ‌یک از :total :what محل کتابتِ شناخته‌شده ندارد.', ['total' => Num::num($total), 'what' => $what]) }}</p>
        @endif
    </div>

    @if($param === 'scribe')
    {{-- A scribe's copies lie within a century or two: the centuries of the works he copied say more (step 14.464) --}}
    <div class="min-w-0" data-list-stats-works>
        <div class="text-xs font-bold text-muted mb-1.5">{{ __('روزگار تألیف آثاری که کتابت کرده') }}</div>
        <p class="-mt-1 mb-1.5 text-[11px] text-muted leading-relaxed">{{ __('هر ستون: نسخه‌هایی از آثارِ تألیف‌شده در آن سده. بخش کم‌رنگ: سده از تخمین تاریخ تألیف، برای اثری که تاریخ تألیف ثبت‌شده ندارد.') }}</p>
        @if($workCenturies)
            <div class="flex items-end gap-0.5 h-12" role="list" aria-label="{{ __('شمار نسخه‌ها در هر سدۀ تألیف اثرشان') }}">
                @foreach($workCenturies as $c => [$known, $estimated])
                    @php $n = $known + $estimated; @endphp
                    <div role="listitem" class="flex-1 min-w-[6px] max-w-[28px] h-full flex flex-col justify-end" data-century="{{ $c }}"
                         title="{{ __('سدۀ :c: :known نسخه با تاریخ تألیف ثبت‌شده، :estimated با تخمین', ['c' => Num::num($c), 'known' => Num::num($known), 'estimated' => Num::num($estimated)]) }}"
                         aria-label="{{ __('سدۀ :c: :known نسخه با تاریخ تألیف ثبت‌شده، :estimated با تخمین', ['c' => Num::num($c), 'known' => Num::num($known), 'estimated' => Num::num($estimated)]) }}">
                        @if($n)
                            <span class="flex flex-col justify-end w-full" style="height: {{ max(6, round(100 * $n / $workPeak)) }}%">
                                @if($estimated)<span class="block w-full bg-cinnabar/35" style="height: {{ round(100 * $estimated / $n, 1) }}%" data-estimated></span>@endif
                                @if($known)<span class="block w-full bg-cinnabar/70" style="height: {{ round(100 * $known / $n, 1) }}%"></span>@endif
                            </span>
                        @else
                            <span class="block w-full bg-line" style="height: 2%"></span>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="flex justify-between text-[11px] text-muted tabular-nums mt-0.5" style="max-width: {{ count($workCenturies) * 30 }}px">
                <span>{{ __('سدۀ :c', ['c' => Num::num(array_key_first($workCenturies))]) }}</span>
                @if(count($workCenturies) > 1)<span>{{ Num::num(array_key_last($workCenturies)) }}</span>@endif
            </div>
            <p class="mt-1 text-[11px] text-muted" data-list-stats-works-dated>{{ __(':dated از :total :what تاریخ تألیف اثرشان یا تخمین آن را دارند', ['dated' => Num::num($stats['works_dated']), 'total' => Num::num($total), 'what' => $what]) }}@if($estimatedTotal) ({{ __(':n با تخمین', ['n' => Num::num($estimatedTotal)]) }})@endif</p>
        @else
            <p class="text-xs text-muted">{{ __('برای آثار این :total :what تاریخ تألیف یا تخمینی از آن در دست نیست.', ['total' => Num::num($total), 'what' => $what]) }}</p>
        @endif
    </div>
    @else
    <div class="min-w-0">
        <div class="text-xs font-bold text-muted mb-1.5">{{ __('سده‌های کتابت') }}</div>
        <p class="-mt-1 mb-1.5 text-[11px] text-muted leading-relaxed">{{ __('هر ستون: نسخه‌هایی که تاریخ کتابتشان در آن سده است') }}</p>
        @if($centuries)
            <div class="flex items-end gap-0.5 h-12" role="list" aria-label="{{ __('شمار نسخه‌ها در هر سدۀ کتابت') }}">
                @foreach($centuries as $c => $n)
                    <a href="{{ $filter(['century' => $c]) }}" rel="nofollow" role="listitem" title="{{ __('سدۀ :c: :n :what', ['c' => Num::num($c), 'n' => Num::num($n), 'what' => $what]) }}" aria-label="{{ __('سدۀ :c: :n :what', ['c' => Num::num($c), 'n' => Num::num($n), 'what' => $what]) }}"
                       class="group flex-1 min-w-[6px] max-w-[28px] h-full flex items-end" data-century="{{ $c }}">
                        <span class="block w-full {{ $n ? 'bg-cinnabar/70 group-hover:bg-cinnabar' : 'bg-line' }} transition" style="height: {{ $n ? max(6, round(100 * $n / $peak)) : 2 }}%"></span>
                    </a>
                @endforeach
            </div>
            <div class="flex justify-between text-[11px] text-muted tabular-nums mt-0.5" style="max-width: {{ count($centuries) * 30 }}px">
                <span>{{ __('سدۀ :c', ['c' => Num::num(array_key_first($centuries))]) }}</span>
                @if(count($centuries) > 1)<span>{{ Num::num(array_key_last($centuries)) }}</span>@endif
            </div>
            <p class="mt-1 text-[11px] text-muted" data-list-stats-dated>{{ __(':dated از :total :what سدۀ کتابتشان روشن است', ['dated' => Num::num($stats['dated']), 'total' => Num::num($total), 'what' => $what]) }}</p>
        @else
            <p class="text-xs text-muted">{{ __('هیچ‌یک از :total :what تاریخی در یک سده ندارد.', ['total' => Num::num($total), 'what' => $what]) }}</p>
        @endif
    </div>
    @endif

    <div class="min-w-0">
        {{-- A feature no copy of the list has is left out, and the heading with them when none is left (step 14.469) --}}
        @if($param === 'scribe' || $stats['autograph'] || $stats['illuminated'])
        <div class="text-xs font-bold text-muted mb-1.5">{{ __('ویژگی نسخه‌ها') }}</div>
        @if($stats['autograph'] || $stats['illuminated'])
            <p class="-mt-1 mb-1.5 text-[11px] text-muted leading-relaxed">{{ __('سهم از همۀ نسخه‌های این فهرست') }}</p>
        @endif
        <dl class="grid grid-cols-[max-content_1fr] gap-x-3 gap-y-0.5">
            @if($param === 'scribe')
                {{-- The years of copying as a line: for a scribe a bar of one or two centuries says little --}}
                <dt class="text-ink">{{ __('سال کتابت') }}</dt>
                <dd class="text-xs text-muted tabular-nums" data-list-stats-years>
                    @if($stats['years'])
                        {{ Num::digits($stats['years']['from'] === $stats['years']['to'] ? $stats['years']['from'] : $stats['years']['from'] . ' ' . __('تا') . ' ' . $stats['years']['to']) }} {{ __('ق') }} <span>({{ trans_choice(':count نسخۀ تاریخ‌دار', $stats['years']['count'], ['count' => Num::num($stats['years']['count'])]) }})</span>
                    @elseif($stats['centuries'])
                        {{ collect($stats['centuries'])->map(fn ($n, $c) => __('سدۀ :c', ['c' => Num::num($c)]) . ' (' . Num::num($n) . ')')->implode('، ') }}
                    @else
                        —
                    @endif
                </dd>
            @endif
            @if($stats['autograph'])
            <dt>@if($local)<a href="{{ $local(['autograph' => 1]) }}" rel="nofollow" class="text-ink hover:text-cinnabar transition">{{ __('خط مؤلف') }}</a>@else<span class="text-ink">{{ __('خط مؤلف') }}</span>@endif</dt>
            <dd class="text-xs text-muted tabular-nums" data-list-stats-autograph>{{ ListStats::percent($stats['autograph'], $total) }}٪ <span>({{ Num::num($stats['autograph']) }})</span></dd>
            @endif
            @if($stats['illuminated'])
            <dt class="text-ink">{{ __('مذهّب') }}</dt>
            <dd class="text-xs text-muted tabular-nums" data-list-stats-illuminated>{{ ListStats::percent($stats['illuminated'], $total) }}٪ <span>({{ Num::num($stats['illuminated']) }})</span></dd>
            @endif
        </dl>
        @endif
        <a href="{{ $url() }}" rel="nofollow" class="inline-block {{ $param === 'scribe' || $stats['autograph'] || $stats['illuminated'] ? 'mt-2' : '' }} text-xs font-bold text-cinnabar hover:underline">{{ __('نمودارهای کامل در صفحۀ آمار ←') }}</a>
    </div>
</div>
