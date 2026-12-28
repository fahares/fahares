@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 2e1. Dedications and works written at someone's request (step 14.119) --}}
@php
    $dd = $data['dedications'] ?? null;
    $ddCols = $dd ? array_values(array_filter($dd['centuries'], fn ($c) => $c['works'] >= config('insights.min_sample') * 10)) : [];
    $ddMax = max([0.1, ...array_column($ddCols, 'share')]);
    // With the works of no date whose estimated composition lies in one century (step 14.480): the same columns, each
    // with its share among the dated and the estimated works together
    $ddEstimated = $dd && ($dd['estimated_works'] ?? 0) > 0;
    $ddWith = $ddEstimated ? array_map(fn ($c) => ['works' => $c['works'] + $c['estimated_works'], 'count' => $c['count'] + $c['estimated_count'], 'share' => $c['with_estimates_share']] + $c, $dd['centuries']) : [];
    $ddWithCols = array_values(array_filter($ddWith, fn ($c) => $c['works'] >= config('insights.min_sample') * 10));
    $ddWithMax = max([0.1, ...array_column($ddWithCols, 'share')]);
    $ddCenturies = fn (?array $c) => $c === null ? '' : ($c[0] === $c[1] ? __('سدۀ :n', ['n' => Num::digits($c[0])]) : __('سده‌های :from تا :to', ['from' => Num::digits($c[0]), 'to' => Num::digits($c[1])]));
@endphp
@if($dd && $dd['works'] >= max(1, $min))
<x-ui.section title="{{ __('تقدیم و سفارش تألیف') }}" id="dedications">
    <x-ui.card>
        <p class="text-sm text-ink mb-3">{{ __('کسانی که اثری به نامشان یا به درخواستشان نوشته شده است.') }}</p>
        @if(count($dd['items']))
            <ol class="text-sm lg:columns-2 lg:gap-8">
                @foreach($dd['items'] as $row)
                    <li class="py-1.5 border-b border-line flex items-baseline gap-2 break-inside-avoid">
                        @if($row['person'])
                            <a href="{{ route('people.show', $row['person']) }}?tab=role-{{ $row['asked'] * 2 > $row['count'] ? 'commissioner' : 'dedicatee' }}" class="text-ink hover:text-cinnabar">{{ \App\Support\InsightsShown::name($row['name']) }}</a>
                        @else
                            <span class="text-ink">{{ \App\Support\InsightsShown::name($row['name']) }}</span>
                        @endif
                        @if($row['centuries'])<span class="text-[11px] text-muted whitespace-nowrap">{{ $ddCenturies($row['centuries']) }}</span>@endif
                        <span class="leader" aria-hidden="true"></span>
                        @if($row['asked'])<span class="text-[11px] text-muted tabular-nums" data-tip="{{ __('آثاری که به درخواست او نوشته شده') }}">{{ __(':n به درخواست', ['n' => Num::num($row['asked'])]) }}</span>@endif
                        @if($row['person'])
                            <span class="text-xs text-muted tabular-nums">{{ Num::num($row['count']) }}</span>
                        @else
                            <a href="{{ $search('works', ['f' => ['people' => $row['name']]]) }}" class="text-xs text-muted tabular-nums hover:text-cinnabar"
                               title="{{ __('جست‌وجوی این نام در کسان مرتبط با آثار') }}">{{ Num::num($row['count']) }}</a>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
        @if(count($ddCols) > 2)
            @php $ddSwitch = $ddEstimated && count($ddWithCols) > 2; @endphp
            <div x-data="{ estimates: {{ $ddSwitch ? 'true' : 'false' }} }" data-insights-dedication-centuries>
            <p class="mt-5 mb-2 text-xs font-semibold text-ink">{{ __('سهم آثار تقدیم‌شده یا سفارشی در هر سدۀ تألیف') }}</p>
            @if($ddSwitch)
                <label class="inline-flex items-center gap-2 text-xs text-ink mb-3 cursor-pointer">
                    <input type="checkbox" x-model="estimates" class="accent-cinnabar" data-insights-dedication-estimates>
                    <span>{{ __('با تاریخ‌های تخمینی (:n اثر)', ['n' => Num::num($dd['estimated_works'])]) }}</span>
                </label>
            @endif
            @foreach(array_filter([$ddSwitch ? [true, $ddWithCols, $ddWithMax] : null, [false, $ddCols, $ddMax]]) as [$with, $cols, $max])
                <div @if($ddSwitch) x-show="{{ $with ? 'estimates' : '! estimates' }}" @if(! $with) x-cloak @endif @endif>
                    <div class="flex items-end gap-1 sm:gap-2 h-28 border-b border-line-strong" role="list" aria-label="{{ __('سهم آثار تقدیم‌شده یا سفارشی در هر سدۀ تألیف') }}{{ $with ? '، ' . __('با تاریخ‌های تخمینی') : '' }}">
                        @foreach($cols as $col)
                            @php
                                $tip = __('سدۀ :n', ['n' => Num::digits($col['century'])]) . ': ' . __(':n از :works اثر (:pct)', ['n' => Num::num($col['count']), 'works' => Num::num($col['works']), 'pct' => $pct($col['share'])])
                                    . ($with ? ' · ' . __(':n اثر با تاریخ تخمینی، :m تقدیم‌شده', ['n' => Num::num($col['estimated_works']), 'm' => Num::num($col['estimated_count'])]) : '');
                            @endphp
                            <span role="listitem" class="flex-1 h-full flex flex-col justify-end items-center gap-1 min-w-0" data-tip="{{ $tip }}" aria-label="{{ $tip }}">
                                <span class="text-[10px] text-muted tabular-nums whitespace-nowrap">{{ $pct($col['share']) }}</span>
                                <span class="w-full max-w-10 bg-gold/70 rounded-t-[4px]" style="height: max({{ $col['count'] ? 2 : 0 }}px, {{ round($col['share'] * 100 / $max, 2) }}%)"></span>
                            </span>
                        @endforeach
                    </div>
                    <div class="flex gap-1 sm:gap-2 mt-1.5" aria-hidden="true">
                        @foreach($cols as $col)
                            <span class="flex-1 text-center text-[10px] text-ink tabular-nums">{{ Num::digits($col['century']) }}</span>
                        @endforeach
                    </div>
                </div>
            @endforeach
            </div>
        @endif
        @if(count($dd['courts']) > 1)
            @php $maxCourt = max([1, ...array_column($dd['courts'], 'count')]); @endphp
            <p class="mt-5 mb-2 text-xs font-semibold text-ink">{{ __('آثار تقدیم‌شده یا سفارشی به تفکیک دربار') }}</p>
            <ul class="space-y-2 text-sm" data-insights-courts>
                @foreach($dd['courts'] as $row)
                    <li>
                        <span class="flex items-baseline gap-2">
                            <span class="text-ink">{{ \App\Support\InsightsShown::name($row['name']) }}</span>
                            <span class="text-[11px] text-muted truncate min-w-0">{{ $row['people'] > 1 ? __(':n نام، بیش از همه', ['n' => Num::num($row['people'])]) . ' ' : '' }}{{ $row['first'] }}</span>
                            <span class="leader" aria-hidden="true"></span>
                            <span class="text-xs text-muted tabular-nums">{{ Num::num($row['count']) }}</span>
                        </span>
                        <span class="mt-1 block h-1 bg-line rounded-full overflow-hidden" aria-hidden="true">
                            <span class="block h-full bg-gold/70 rounded-full" style="width: max(2px, {{ round($row['count'] * 100 / $maxCourt, 2) }}%)"></span>
                        </span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 text-[11px] text-muted">{{ __('تنها پادشاهان، وزیران و عالمانِ دربار که نامشان به رکورد شخص پیوند خورده و دربارشان شناخته است؛ پس این شمار بخشی از تقدیم‌هاست.') }}</p>
        @endif
    </x-ui.card>
    <p class="mt-3 text-xs text-muted leading-relaxed">
        {{ __(':n اثر (:pct آثار این آمار) تقدیم‌نامه یا سفارش‌دهنده دارند، با :names نام.', ['n' => Num::num($dd['works']), 'pct' => $pct($dd['coverage']), 'names' => Num::num($dd['names'])]) }} {{ __(':n نامِ پیوندخورده به رکورد شخص، :works اثر از این آثار را دربر دارند.', ['n' => Num::num($dd['linked']), 'works' => Num::num($dd['linked_works'])]) }}
        {{ __('این داده از بند «اهدا / به درخواست» معرفی آثار است و با سفارش‌دهندۀ کتابت یک نسخه (بخش «سفارش‌دهندگان») فرق دارد.') }}
        {{ __('نام‌های پیوندخورده با همۀ صورت‌هایشان یک‌جا شمرده می‌شوند و به صفحۀ شخص می‌روند؛ نام‌های بی‌پیوند با صورت نوشتاری‌شان.') }}
        {{ __('سده‌ها، سدۀ آثاری است که کل بازۀ تاریخ تألیفشان در یک سده است؛') }}
        @if($ddEstimated){{ __('با نشان «با تاریخ‌های تخمینی»، :n اثر بی تاریخ هم که بازۀ تخمینی تألیفشان در یک سده است در شمار آثار هر سده می‌آیند؛', ['n' => Num::num($dd['estimated_works'])]) }}@endif {{ __('سده‌هایی که کمتر از :n اثر دارند، در نمودار نیامده‌اند.', ['n' => Num::num(config('insights.min_sample') * 10)]) }}
    </p>
    @include('insights.explain', ['note' => $notes['dedications'], 'tables' => $tables['dedications']])
</x-ui.section>
@endif
