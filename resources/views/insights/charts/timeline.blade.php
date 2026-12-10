@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 1. Timeline of copying --}}
<x-ui.section title="{{ __('خط زمانی کتابت') }}" id="timeline">
    <x-ui.card>
        @if($t['shown'] < $min)
            @include('insights.thin', ['n' => $t['shown'], 'what' => __('نسخۀ تاریخ‌دار')])
        @else
        @include('insights.small', ['n' => $t['shown'], 'what' => __('نسخۀ تاریخ‌دار')])
        <div x-data="{ sel: {{ $peak['century'] }}, cs: @js(collect($t['centuries'])->keyBy('century')),
            get decades() { return this.cs[this.sel].decades.map((n, i) => n + this.cs[this.sel].decades_doubtful[i]) },
            {{-- Who ruled the century's busiest city of copying (Insights::dynasties): its runs, with the gaps between them --}}
            rule: @js((object) $data['dynasties']['centuries']),
            get band() {
                const rule = this.rule[this.sel], start = (this.sel - 1) * 100 + 1, parts = [];
                if (! rule) { return parts }
                let at = start;
                for (const [from, to, name] of rule.runs) {
                    if (from > at) { parts.push({ years: from - at, name: null }) }
                    parts.push({ years: to - from + 1, name, from, to });
                    at = to + 1;
                }
                if (at <= start + 99) { parts.push({ years: start + 100 - at, name: null }) }
                return parts;
            } }">
        <p class="text-xs text-muted mb-4">{{ __('شمار نسخه‌های کتابت‌شده در هر سدۀ هجری. نسخه‌ای که تنها سده یا بخشی از سده دارد («قرن ۱۳»، «اواخر قرن ۱۲») لایۀ خود را دارد و اگر بازه‌اش دو سده را بگیرد، میان آن دو بخش شده است. روی هر سده بزنید تا نسخه‌های آن در جست‌وجو باز شود.') }}</p>

        @include('insights.century-bars', ['rows' => $t['centuries'], 'unit' => __('نسخه'), 'label' => __('شمار نسخه‌ها در هر سده'),
            'href' => fn ($c) => $search('manuscripts', ['century' => $c])])

        {{-- Decades of one century --}}
        <div class="mt-6 pt-4 border-t border-line">
            <div class="flex flex-wrap items-center gap-1.5 text-xs">
                <span class="text-muted me-1">{{ __('دهه‌های سدۀ') }}</span>
                @foreach($t['centuries'] as $row)
                    <button type="button" @click="sel = {{ $row['century'] }}"
                            :class="sel === {{ $row['century'] }} ? 'bg-cinnabar text-on-cinnabar border-cinnabar' : 'bg-surface text-ink border-line hover:border-cinnabar'"
                            :aria-pressed="(sel === {{ $row['century'] }}).toString()"
                            class="min-w-8 px-2 py-0.5 rounded-full border tabular-nums transition cursor-pointer">{{ Num::digits($row['century']) }}</button>
                @endforeach
            </div>
            <div x-cloak class="mt-4">
                <div class="flex items-end gap-1 h-28 border-b border-line">
                    <template x-for="(n, i) in decades" :key="i">
                        <div class="flex-1 h-full flex flex-col justify-end items-center gap-0.5 min-w-0"
                             :data-tip="`${'{{ __(':from تا :to') }}'.replace(':from', ((sel - 1) * 100 + i * 10 + 1).toLocaleString('{{ \App\Support\JsStrings::locale() }}', {useGrouping: false})).replace(':to', ((sel - 1) * 100 + i * 10 + 10).toLocaleString('{{ \App\Support\JsStrings::locale() }}', {useGrouping: false}))}: ${'{{ __(':n نسخه') }}'.replace(':n', n.toLocaleString('{{ \App\Support\JsStrings::locale() }}'))}` + (cs[sel].decades_doubtful[i] ? `، ${'{{ __(':n مردد') }}'.replace(':n', cs[sel].decades_doubtful[i].toLocaleString('{{ \App\Support\JsStrings::locale() }}'))}` : '')">
                            <span class="text-[10px] text-muted tabular-nums" x-text="n.toLocaleString('{{ \App\Support\JsStrings::locale() }}')"></span>
                            <span class="w-full max-w-10 flex flex-col-reverse rounded-t-[4px] overflow-hidden"
                                  :style="`height: max(${n ? 2 : 0}px, ${n * 100 / Math.max(1, ...decades)}%)`">
                                <span class="block w-full shrink-0 bg-cinnabar/75" :style="`height: ${cs[sel].decades[i] * 100 / Math.max(1, n)}%`"></span>
                                <span class="block w-full shrink-0 bg-cinnabar/30" :style="`height: ${cs[sel].decades_doubtful[i] * 100 / Math.max(1, n)}%`"></span>
                            </span>
                        </div>
                    </template>
                </div>
                <div class="flex gap-1 mt-1">
                    <template x-for="i in 10" :key="i">
                        <span class="flex-1 text-center text-[10px] text-muted tabular-nums" x-text="((sel - 1) * 100 + (i - 1) * 10 + 1).toLocaleString('{{ \App\Support\JsStrings::locale() }}', {useGrouping: false})"></span>
                    </template>
                </div>
                <div x-show="band.length" class="mt-2" data-insights-band>
                    <div class="flex gap-px h-6 text-[10px] leading-6 text-ink" role="list" aria-label="{{ __('حکومت‌ها در این سده') }}">
                        <template x-for="(part, i) in band" :key="sel + '-' + i">
                            <span role="listitem" class="min-w-0 truncate text-center px-1" :style="`flex: ${part.years} 1 0`"
                                  :class="part.name ? (i % 2 ? 'bg-gold/35' : 'bg-gold/55') : 'bg-line/60'"
                                  :data-tip="part.name ? `${part.name}: ${'{{ __(':from تا :to') }}'.replace(':from', part.from.toLocaleString('{{ \App\Support\JsStrings::locale() }}', {useGrouping: false})).replace(':to', part.to.toLocaleString('{{ \App\Support\JsStrings::locale() }}', {useGrouping: false}))}` : '{{ __('حکومتی شناخته نیست') }}'"
                                  x-text="part.name || ''"></span>
                        </template>
                    </div>
                    <p class="mt-1 text-[11px] text-muted">
                        {!! __('حکومت بر :city، شهری که بیشترین نسخۀ سال‌دار این سده در آن کتابت شده است (:count نسخه). مرز حکومت‌ها تقریبی و به دقت دهه است.', ['city' => '<span class="text-ink" x-text="rule[sel]?.city"></span>', 'count' => '<span x-text="rule[sel]?.count.toLocaleString(\'' . \App\Support\JsStrings::locale() . '\')"></span>']) !!}
                    </p>
                </div>
                <p class="mt-2 text-[11px] text-muted">{{ __('تنها نسخه‌های سال‌دار، چون نسخه‌ای که تنها سده‌اش معلوم است، دهه ندارد.') }}</p>
                <p class="mt-3 text-xs">
                    <a :href="`{{ $search('manuscripts') }}&century=${sel}`" class="text-cinnabar font-semibold hover:underline">
                        {!! __('دیدن نسخه‌های سال‌دار سدۀ :century در جست‌وجو ←', ['century' => '<span x-text="sel.toLocaleString(\'' . \App\Support\JsStrings::locale() . '\')"></span>']) !!}
                    </a>
                </p>
            </div>
        </div>

        <p class="mt-5 text-xs text-muted leading-relaxed">
            {{ __('بر پایۀ :n نسخه، یعنی :pct نسخه‌ها، که تاریخ کتابتشان ثبت شده است:', ['n' => Num::num($t['shown']), 'pct' => $pct($t['coverage'])]) }}
            {{ __(':exact با سال معین و :range تنها با سده یا بخشی از آن.', ['exact' => Num::num($t['exact']), 'range' => Num::num($t['range'])]) }}
            @include('insights.doubtful-note', ['layers' => $t, 'unit' => __('نسخه'), 'what' => __('تاریخ کتابتشان')])
            @if($t['outside'] > 0){{ __(':n نسخۀ بیرون از سده‌های :from تا :to در نمودار نیامده است.', ['n' => Num::num($t['outside']), 'from' => Num::digits(config('insights.centuries')[0]), 'to' => Num::digits(config('insights.centuries')[1])]) }}@endif
            @if($t['open'] > 0){{ __(':n نسخه با بازۀ باز («پیش از ۱۱۰۰»، «پس از ۱۲۰۰») جدا شمرده شده و در نمودار نیامده است.', ['n' => Num::num($t['open'])]) }}@endif
        </p>
        @include('insights.explain', ['note' => $notes['timeline'], 'tables' => $tables['timeline']])
        </div>
        @endif
    </x-ui.card>
</x-ui.section>
