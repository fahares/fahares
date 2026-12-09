@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 3b. Copies per work, and the works of each century (backlog item 146) --}}
@php $pw = $data['copies_per_work']; $cw = $data['century_works']; @endphp
<x-ui.section title="{{ __('هر اثر چند نسخه دارد') }}" id="copies-per-work">
    <x-ui.card>
        @if($pw['works'] < $min)
            @include('insights.thin', ['n' => $pw['works'], 'what' => __('اثر')])
        @else
            @include('insights.small', ['n' => $pw['works'], 'what' => __('اثر')])
            @php $maxBandWorks = max([1, ...array_column($pw['bands'], 'works')]); $maxBandCopies = max([1, ...array_column($pw['bands'], 'copies')]); @endphp
            <p class="text-xs text-muted mb-3">
                {{ $scope->isEmpty() ? __('آثار بر پایۀ شمار نسخه‌هایشان. نوار بالا شمار آثار هر دسته است و نوار پایین نسخه‌هایی که آن آثار دارند.') : __('آثار بر پایۀ شمار نسخه‌هایشان در این دامنه. نوار بالا شمار آثار هر دسته است و نوار پایین نسخه‌هایی که آن آثار دارند.') }}
            </p>
            <ul class="space-y-3 text-sm">
                @foreach($pw['bands'] as $band)
                    @continue($band['works'] === 0)
                    <li>
                        <span class="flex items-baseline gap-2">
                            <span class="text-ink">
                                @if($band['upto'] === null) {{ __('بیش از :n نسخه', ['n' => Num::digits($band['above'])]) }}
                                @elseif($band['upto'] === $band['above'] + 1) {{ $band['upto'] === 1 ? __('تک‌نسخه') : trans_choice(':count نسخه', $band['upto'], ['count' => Num::digits($band['upto'])]) }}
                                @else {{ __(':from تا :to نسخه', ['from' => Num::digits($band['above'] + 1), 'to' => Num::digits($band['upto'])]) }}
                                @endif
                            </span>
                            <span class="leader" aria-hidden="true"></span>
                            <span class="text-xs text-muted tabular-nums whitespace-nowrap">{{ trans_choice(':count اثر', $band['works'], ['count' => Num::num($band['works'])]) }} ({{ $pct(round($band['works'] * 100 / max(1, $pw['works']), 1)) }}) · {{ trans_choice(':count نسخه', $band['copies'], ['count' => Num::num($band['copies'])]) }} ({{ $pct(round($band['copies'] * 100 / max(1, $pw['copies']), 1)) }})</span>
                        </span>
                        <span class="mt-1 block h-1.5 bg-line rounded-full overflow-hidden" aria-hidden="true">
                            <span class="block h-full bg-cinnabar/70 rounded-full" style="width: max(2px, {{ round($band['works'] * 100 / $maxBandWorks, 2) }}%)"></span>
                        </span>
                        <span class="mt-0.5 block h-1.5 bg-line rounded-full overflow-hidden" aria-hidden="true">
                            <span class="block h-full bg-gold/80 rounded-full" style="width: max(2px, {{ round($band['copies'] * 100 / $maxBandCopies, 2) }}%)"></span>
                        </span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-4 text-xs text-muted leading-relaxed">
                <span class="inline-block w-2.5 h-2.5 bg-cinnabar/70 rounded-full align-middle" aria-hidden="true"></span> {{ __('آثار') }}
                <span class="inline-block w-2.5 h-2.5 bg-gold/80 rounded-full align-middle ms-2" aria-hidden="true"></span> {{ __('نسخه‌ها') }} ·
                {{ __('از :works اثرِ نسخه‌دار، :single اثر (:pct) تنها یک نسخه دارند.', ['works' => Num::num($pw['works']), 'single' => Num::num($pw['single']), 'pct' => $pct(round($pw['single'] * 100 / max(1, $pw['works']), 1))]) }}
                @if($pw['works'] >= 100)
                    @foreach($pw['top'] as $top)
                        {{ __($top['percent'] === 1 ? 'پرنسخه‌ترین یک درصدِ آثار (:n اثر) :share نسخه‌ها را دارند' : 'پرنسخه‌ترین ده درصدِ آثار (:n اثر) :share نسخه‌ها را دارند', ['n' => Num::num($top['works']), 'share' => $pct($top['share'])]) }}{{ $loop->last ? '.' : '؛' }}
                    @endforeach
                @endif
            </p>
            @include('insights.explain', ['note' => $notes['copiesPerWork'], 'tables' => $tables['copiesPerWork']])
        @endif
    </x-ui.card>
</x-ui.section>
