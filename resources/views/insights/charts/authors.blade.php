@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 1b. Authors by death and works by composition --}}
<x-ui.section title="{{ __('پدیدآورندگان و آثار در گذر سده‌ها') }}" id="authors">
    <x-ui.card>
        @if($a['counted'] < $min && $w['counted'] < $min)
            @include('insights.thin', ['n' => max($a['counted'], $w['counted']), 'what' => __('مؤلف یا اثرِ تاریخ‌دار')])
        @else
        <div x-data="{ by: '{{ $a['counted'] >= $min ? 'authors' : 'works' }}' }">
        <div class="flex flex-wrap items-center gap-1.5 text-xs mb-4">
            <span class="text-muted me-1">{{ __('بر پایۀ') }}</span>
            @foreach(['authors' => __('سال وفات مؤلفان'), 'works' => __('سال تألیف آثار')] as $key => $name)
                <button type="button" @click="by = '{{ $key }}'" :aria-pressed="(by === '{{ $key }}').toString()"
                        :class="by === '{{ $key }}' ? 'bg-cinnabar text-on-cinnabar border-cinnabar' : 'bg-surface text-ink border-line hover:border-cinnabar'"
                        class="px-2.5 py-0.5 rounded-full border transition cursor-pointer">{{ $name }}</button>
            @endforeach
        </div>

        <div x-show="by === 'authors'" @if($a['counted'] < $min) x-cloak @endif>
            @include('insights.small', ['n' => $a['counted'], 'what' => __('مؤلفِ تاریخ‌دار')])
            <p class="text-xs text-muted mb-4">{{ __('شمار مؤلفان (کسانی که اثری از آنان در فهارس هست) در هر سدۀ هجری بر پایۀ سال وفات. وفاتی که تنها سده‌اش ثبت شده («ق۱۳»)، لایۀ خود را دارد.') }}</p>
            @include('insights.century-bars', ['rows' => $a['centuries'], 'unit' => __('مؤلف'), 'label' => __('شمار مؤلفان در هر سده'),
                'href' => fn ($c) => $search('authors', ['role' => 'author', 'death_century' => $c])])
            <p class="mt-5 text-xs text-muted leading-relaxed">
                {{ __('بر پایۀ :n مؤلف، یعنی :pct از :total مؤلف، که تاریخ وفاتشان ثبت شده است:', ['n' => Num::num($a['counted']), 'pct' => $pct($a['coverage']), 'total' => Num::num($a['total'])]) }}
                {{ __(':exact با سال معین و :range تنها با سده.', ['exact' => Num::num($a['exact']), 'range' => Num::num($a['range'])]) }}
                @include('insights.doubtful-note', ['layers' => $a, 'unit' => __('مؤلف'), 'what' => __('سال وفاتشان')])
            </p>
            @include('insights.explain', ['note' => $notes['authors'], 'tables' => $tables['authors']])
        </div>

        {{-- The works of no date that the date engine placed in time are a layer of their own, on from the start (step 14.468) --}}
        <div x-show="by === 'works'" @if($a['counted'] >= $min) x-cloak @endif x-data="{ estimates: {{ $w['estimated_shown'] > 0 ? 'true' : 'false' }} }" data-insights-works-chart>
            @include('insights.small', ['n' => $w['counted'], 'what' => __('اثرِ تاریخ‌دار')])
            <p class="text-xs text-muted mb-4">{{ __('شمار آثار در هر سدۀ هجری بر پایۀ تاریخ تألیف، آن‌جا که فهرست آن را آورده است') }}@if($w['estimated_shown'] > 0){{ __('، و با لایۀ «تخمینی» برای آثاری که تاریخ ندارند ولی زمانشان از وفات مؤلف، نسخه‌ها و مانند آن برآورد شده است') }}@endif.</p>
            @if($w['estimated_shown'] > 0)
                <label class="inline-flex items-center gap-2 text-xs text-ink mb-4 cursor-pointer">
                    <input type="checkbox" x-model="estimates" class="accent-cinnabar" data-insights-estimates-switch>
                    <span>{{ __('با تاریخ‌های تخمینی (:n اثر)', ['n' => Num::num($w['estimated'])]) }}</span>
                </label>
                <div x-show="estimates">
                    @include('insights.century-bars', ['rows' => $w['centuries'], 'unit' => __('اثر'), 'label' => __('شمار آثار در هر سده، با تاریخ‌های تخمینی'), 'estimated' => true,
                        'href' => fn ($c) => $search('works', ['century' => $c, 'estimates' => 1])])
                </div>
            @endif
            <div @if($w['estimated_shown'] > 0) x-show="! estimates" x-cloak @endif>
                @include('insights.century-bars', ['rows' => $w['centuries'], 'unit' => __('اثر'), 'label' => __('شمار آثار در هر سده'),
                    'href' => fn ($c) => $search('works', ['century' => $c])])
            </div>
            <p class="mt-5 text-xs text-muted leading-relaxed">
                {{ __('بر پایۀ :n اثر، یعنی تنها :pct آثار، که تاریخ تألیفشان ثبت شده است.', ['n' => Num::num($w['counted']), 'pct' => $pct($w['coverage'])]) }}
                @if($w['estimated_shown'] > 0)
                    {{ __('لایۀ هاشورخوردۀ «تخمینی» :n اثر بی تاریخ را می‌افزاید که سامانۀ تخمین تاریخ آن‌ها را در بازه‌ای تا :span سال جا داده است؛ با آن‌ها نمودار :pct آثار را دربر دارد. اثری که بازۀ تخمینش دو سده را می‌پوشاند، به نسبت سال‌ها میان آن دو پخش شده است.', ['n' => Num::num($w['estimated']), 'span' => Num::digits(\App\Support\DateEstimates\EstimateText::MAX_SPAN), 'pct' => $pct($w['with_estimates_coverage'])]) }}
                @endif
                @include('insights.doubtful-note', ['layers' => $w, 'unit' => __('اثر'), 'what' => __('تاریخ تألیفشان')])
                @if($w['open'] > 0){{ __(':n اثر با بازۀ باز («پیش از …») جدا شمرده شده است.', ['n' => Num::num($w['open'])]) }}@endif
                {{ __('جست‌وجوی هر سده، آثاری را هم که تاریخ تألیف ندارند به سدۀ وفات مؤلفشان می‌آورد.') }}
            </p>
            @include('insights.explain', ['note' => $notes['works'], 'tables' => $tables['works']])
        </div>
        </div>
        @endif
    </x-ui.card>
</x-ui.section>
