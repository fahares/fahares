@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 5a. How far the copies stand on their libraries' own printed catalogues (step 14.256) --}}
@if($coverage ?? null)
<x-ui.section title="{{ __('نسخه‌هایی که بر فهرست چاپی کتابخانه استوارند') }}" id="firsthand">
    <x-ui.card>
        <p class="text-sm text-ink leading-loose" data-firsthand-total>
            {!! __('شناسه‌های اصلی :n نسخه (:pct همۀ نسخه‌های فهارس) با فهرست چاپی کتابخانۀ خودشان سنجیده و تأیید شده است.', ['n' => '<span class="font-bold tabular-nums">' . e(Num::num($coverage['complete'])) . '</span>', 'pct' => e($pct(\App\Support\FirsthandCoverage::share($coverage['complete'], $coverage['copies'])))]) !!}
            {{ __('تاکنون :n نسخه با فهرست چاپی کتابخانه‌شان سنجیده شده است.', ['n' => Num::num($coverage['read'])]) }}
        </p>
        <p class="text-xs text-muted mt-4 mb-3">{{ __('سهم این نسخه‌ها از همۀ نسخه‌های هر کتابخانه:') }}</p>
        <ul class="space-y-2.5 text-sm">
            @foreach($coverage['libraries'] as $row)
                <li data-firsthand-library="{{ $row['id'] }}">
                    <span class="flex items-baseline gap-2">
                        <a href="{{ route('libraries.show', $row['key']) }}" class="text-ink hover:text-cinnabar truncate min-w-0">{{ \App\Support\InsightsShown::name($row['name']) }}</a>
                        <span class="text-xs text-muted">{{ \App\Support\InsightsShown::name($row['city']) }}</span>
                        <span class="leader" aria-hidden="true"></span>
                        <span class="text-xs text-muted tabular-nums whitespace-nowrap" data-tip="{{ __(':n نسخه از :m؛ :r نسخه سنجیده شده', ['n' => Num::num($row['complete']), 'm' => Num::num($row['copies']), 'r' => Num::num($row['read'])]) }}">{{ $pct($row['share']) }}</span>
                    </span>
                    <span class="mt-1 block h-1.5 bg-line rounded-full overflow-hidden" aria-hidden="true">
                        <span class="block h-full bg-gold/80 rounded-full" style="width: max(2px, {{ $row['share'] }}%)"></span>
                    </span>
                </li>
            @endforeach
            @if($coverage['more'] > 0)
                <li class="text-xs text-muted">{{ __('و :n کتابخانۀ دیگر.', ['n' => Num::num($coverage['more'])]) }}</li>
            @endif
        </ul>
        <p class="mt-4 text-xs text-muted leading-relaxed">
            {{ __('شناسه‌های اصلی یک نسخه شمارۀ آن در کتابخانه، شمار برگ‌ها، تاریخ کتابت و نام کاتب است.') }}
            {{ __('نسخه‌ای در این شمار آمده که وصفش در فهرست چاپی کتابخانه خوانده شده و هر یک از این شناسه‌ها که در فهارس دارد، با آن وصف یکی است یا اختلافش بررسی و روشن شده است.') }}
            {{ __('فهرست‌های چاپی کتابخانه‌ها یکی‌یکی خوانده می‌شوند و این ارقام هر شب از نو سنجیده می‌شود') }}@if($coverage['measured_at'])؛ {{ __('آخرین بار :date', ['date' => LocalDate::format(\Illuminate\Support\Carbon::parse($coverage['measured_at']), 'long')]) }}@endif.
        </p>
        @include('insights.data-table', ['tables' => \App\Support\InsightsTables::firsthand($coverage)])
    </x-ui.card>
</x-ui.section>
@endif
