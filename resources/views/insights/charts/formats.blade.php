@php
    use App\Support\Num;
@endphp
{{-- The page of the copies: height bands, the usual sizes, and the mean page by century and subject (step 14.314) --}}
@php
    $fm = $data['formats'];
    $cm = fn ($v) => Num::digits(str_replace('.', '٫', (string) $v));
    $bandLabel = fn (array $band) => match (true) {
        $band['upto'] === null => __('بلندتر از :n', ['n' => Num::digits($band['above'])]),
        $band['above'] === 0 => __('تا :n', ['n' => Num::digits($band['upto'])]),
        default => __('بیش از :from تا :to', ['from' => Num::digits($band['above']), 'to' => Num::digits($band['upto'])]),
    };
@endphp
<x-ui.section title="{{ __('قطع نسخه‌ها') }}" id="formats">
    <x-ui.card>
        @if($fm['with_size'] < $min)
            @include('insights.thin', ['n' => $fm['with_size'], 'what' => __('نسخه با ابعاد')])
        @else
            @include('insights.small', ['n' => $fm['with_size'], 'what' => __('نسخه با ابعاد')])
            @php
                $maxBand = max([1, ...array_column($fm['bands'], 'count')]);
                $cols = array_filter($fm['centuries'], fn ($c) => $c['count'] >= config('insights.min_sample'));
                $maxHeight = max([1, ...array_column($cols, 'height')]);
                $maxSubject = max([1, ...array_column($fm['subjects'], 'height')]);
            @endphp
            <div class="grid lg:grid-cols-2 gap-8">
                <div>
                    <p class="text-xs text-muted mb-3">{{ __('شمار نسخه‌ها بر پایۀ بلندی صفحه، به سانتی‌متر. میانۀ بلندی :n سانتی‌متر است.', ['n' => $cm($fm['median'])]) }}</p>
                    <ul class="space-y-2.5 text-sm">
                        @foreach($fm['bands'] as $band)
                            <li>
                                <span class="flex items-baseline gap-2">
                                    <span class="text-ink">{{ __(':band سانتی‌متر', ['band' => $bandLabel($band)]) }}</span>
                                    <span class="leader" aria-hidden="true"></span>
                                    <span class="text-xs text-muted tabular-nums">{{ Num::num($band['count']) }} · {{ $pct(round($band['count'] * 100 / max(1, $fm['with_size']), 1)) }}</span>
                                </span>
                                <span class="mt-1 block h-1.5 bg-line rounded-full overflow-hidden" aria-hidden="true">
                                    <span class="block h-full bg-cinnabar/70 rounded-full" style="width: max(2px, {{ round($band['count'] * 100 / $maxBand, 2) }}%)"></span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    @if($fm['common'])
                        <p class="text-xs text-muted mt-6 mb-2">{{ __('پرشمارترین اندازه‌ها (پهنا × بلندی، سانتی‌متر)') }}</p>
                        <ul class="flex flex-wrap gap-1.5 text-xs" data-format-common>
                            @foreach($fm['common'] as $size)
                                <li class="border border-line bg-paper px-2 py-1 tabular-nums"><span class="text-ink" dir="ltr">{{ $cm($size['width']) }}×{{ $cm($size['height']) }}</span> <span class="text-muted">· {{ Num::num($size['count']) }}</span></li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                <div>
                    <p class="text-xs text-muted mb-3">{{ __('میانگین بلندی صفحۀ نسخه‌های هر سده، و زیر آن میانگین پهنا.') }}</p>
                    <div class="flex items-end gap-1 h-36 border-b border-line-strong" role="list" aria-label="{{ __('میانگین بلندی صفحه در هر سده') }}">
                        @foreach($fm['centuries'] as $col)
                            @php $shown = $col['count'] >= config('insights.min_sample'); @endphp
                            <div role="listitem" class="flex-1 h-full flex flex-col justify-end items-center gap-0.5 min-w-0"
                                 data-tip="{{ __('سدۀ :century: :text', ['century' => Num::digits($col['century']), 'text' => $shown ? __('میانگین :w در :h سانتی‌متر از :n نسخه', ['w' => $cm($col['width']), 'h' => $cm($col['height']), 'n' => Num::num($col['count'])]) : __('نسخۀ بسنده نیست')]) }}">
                                @if($shown)
                                    <span class="text-[10px] text-muted tabular-nums">{{ $cm($col['height']) }}</span>
                                    <span class="w-full max-w-8 rounded-t-[3px] bg-gold/70" style="height: {{ round($col['height'] * 100 / $maxHeight, 2) }}%"></span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="flex gap-1 mt-1" aria-hidden="true">
                        @foreach($fm['centuries'] as $col)
                            <span class="flex-1 text-center text-[10px] text-ink tabular-nums">{{ Num::digits($col['century']) }}</span>
                        @endforeach
                    </div>
                    <div class="flex gap-1 mt-0.5" aria-label="{{ __('میانگین پهنای صفحه در هر سده') }}">
                        @foreach($fm['centuries'] as $col)
                            <span class="flex-1 text-center text-[10px] text-muted tabular-nums" data-tip="{{ __('میانگین پهنا در سدۀ :century', ['century' => Num::digits($col['century'])]) }}">{{ $col['count'] >= config('insights.min_sample') ? $cm($col['width']) : '·' }}</span>
                        @endforeach
                    </div>
                    <p class="text-center text-[11px] text-muted mt-0.5">{{ __('سدۀ هجری · پهنا به سانتی‌متر') }}</p>
                </div>
            </div>
            @if(count($fm['subjects']) > 1)
                <p class="text-xs text-muted mt-8 mb-3">{{ __('میانگین بلندی صفحه در نسخه‌های هر موضوع، از بلندترین.') }}</p>
                <ul class="grid sm:grid-cols-2 gap-x-8 gap-y-2.5 text-sm" data-format-subjects>
                    @foreach($fm['subjects'] as $row)
                        <li data-tip="{{ \App\Support\InsightsShown::name($row['name']) }}: {{ __('میانگین :w در :h سانتی‌متر از :n نسخه', ['w' => $cm($row['width']), 'h' => $cm($row['height']), 'n' => Num::num($row['count'])]) }}">
                            <span class="flex items-baseline gap-2">
                                <a href="{{ $search('manuscripts', ['subject_id' => $row['id']]) }}" class="text-ink hover:text-cinnabar">{{ \App\Support\InsightsShown::name($row['name']) }}</a>
                                <span class="leader" aria-hidden="true"></span>
                                <span class="text-xs text-muted tabular-nums">{{ __(':n سانتی‌متر', ['n' => $cm($row['height'])]) }}</span>
                            </span>
                            <span class="mt-1 block h-1.5 bg-line rounded-full overflow-hidden" aria-hidden="true">
                                <span class="block h-full bg-gold/70 rounded-full" style="width: {{ round($row['height'] * 100 / $maxSubject, 2) }}%"></span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="mt-5 text-xs text-muted leading-relaxed">
                {{ __('بر پایۀ :n نسخه که ابعادشان به سانتی‌متر ثبت شده است. بلندی، ضلع بلندتر صفحه گرفته شده است، هر کدام که نخست نوشته شده باشد.', ['n' => Num::num($fm['with_size'])]) }}
                @if($fm['left_out'] > 0){{ __(':n نسخه که ابعادشان کمتر از :min یا بیش از :max سانتی‌متر آمده کنار گذاشته شده‌اند.', ['n' => Num::num($fm['left_out']), 'min' => Num::digits(config('insights.page_cm')[0]), 'max' => Num::digits(config('insights.page_cm')[1])]) }}@endif
                {{ __('سده‌ها و موضوع‌هایی که کمتر از :n نسخه دارند نیامده‌اند.', ['n' => Num::digits(config('insights.min_sample'))]) }}
            </p>
            @include('insights.explain', ['note' => $notes['formats'], 'tables' => $tables['formats']])
        @endif
    </x-ui.card>
</x-ui.section>
