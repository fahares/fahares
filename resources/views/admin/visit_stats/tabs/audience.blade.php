@php
    use App\Support\Fa;
    $most = max(1, ...array_map('max', $hours));
    $timed = array_sum(array_map('array_sum', $hours));
    $week = App\Http\Controllers\Admin\VisitStatsController::WEEK;
    $later = 'از انتشار این نسخه ثبت می‌شود و هنوز داده‌ای ندارد.';
@endphp
<x-admin.visits.map :views="$mapViews" :link="$link" :chosen="$filter->country" :note="$mapNote" />

<div class="grid gap-4 lg:grid-cols-2 items-start">
    <x-admin.visits.bars title="کشور بازدیدکننده" :bars="$countryBars"
        :note="'از روی نشانی IP، با پایگاه DB-IP روی سرور' . ($geoipVersion ? ' (نسخۀ ' . Fa::digits($geoipVersion) . ')' : '') . '. بازدیدهای پیش از آغاز ثبت کشور «نامعلوم»اند.' . ($geoipVersion === null ? ' پایگاه اکنون در دسترس نیست.' : '')">
        {{-- the attribution DB-IP's licence (CC BY 4.0) asks for --}}
        <p class="text-[11px] text-muted" dir="ltr"><a href="https://db-ip.com" class="underline" rel="noopener" target="_blank">IP Geolocation by DB-IP</a></p>
    </x-admin.visits.bars>
    <div class="space-y-4">
        <x-admin.visits.bars title="دستگاه" :bars="$deviceBars" />
        <x-admin.visits.bars title="عضو و مهمان" :bars="$memberBars" />
        @if($localeBars)<x-admin.visits.bars title="زبان صفحه" :bars="$localeBars" />@endif
        <x-admin.visits.bars title="ساعت ایران با IP خارجی" :bars="$vpnBars"
            :empty="$clocks['known'] ? 'در این بازه بازدیدی با IP خارجی و ساعت ایران نیست.' : $later">
            @if($clocks['abroad'])
                <p class="text-ink">از {{ Fa::num($clocks['abroad']) }} بازدید با IP خارجی، <b>{{ Fa::digits((int) round(100 * $clocks['iranian'] / $clocks['abroad'])) }}٪</b> از دستگاهی با ساعت ایران بوده است (به احتمال زیاد با VPN).</p>
            @endif
            @if($clocks['known'])
                <p class="text-[11px] text-muted" data-visit-clocks>بازدید ایران از روی IP: {{ Fa::num($clocks['byAddress']) }}، از روی ساعت دستگاه: {{ Fa::num($clocks['byClock']) }}؛ از {{ Fa::num($clocks['known']) }} بازدیدی که ساعت دستگاهشان ثبت شده است. ساعت دستگاه تنظیم کاربر است و گاهی با جای او نمی‌خواند؛ نقشه و فهرست کشورها فقط بر پایۀ IP است.</p>
            @endif
        </x-admin.visits.bars>
        <x-ui.card class="space-y-2">
            <h2 class="rubric text-base">خوانندۀ تازه و بازگشتی</h2>
            @if($readers['all'])
                <p class="text-ink">از {{ Fa::num($readers['all']) }} مرورگر در این بازه، <b>{{ Fa::num($readers['returning']) }}</b> تا ({{ Fa::digits((int) round(100 * $readers['returning'] / $readers['all'])) }}٪) در بیش از یک روز به سایت آمده‌اند.</p>
                <div class="h-1.5 bg-line/60 rounded-full overflow-hidden"><div class="h-full bg-cinnabar/80 rounded-full" style="width: {{ round(100 * $readers['returning'] / $readers['all'], 1) }}%"></div></div>
                <p class="text-[11px] text-muted">هر مرورگر یک خواننده شمرده می‌شود؛ کسی که با موبایل و رایانه بیاید دو تاست.</p>
            @else
                <p class="text-xs text-muted">{{ $later }}</p>
            @endif
        </x-ui.card>
    </div>
</div>

<x-ui.card class="space-y-3" data-visit-hours>
    <h2 class="rubric text-base">ساعت و روز هفته</h2>
    <p class="text-[11px] text-muted">بازدید در هر ساعت، به وقت تهران. ساعت بازدیدها از ۴ دی ۱۴۰۵ ثبت شده است.</p>
    @if($timed)
        <div class="overflow-x-auto">
            <table class="w-full table-fixed min-w-[720px] border-separate border-spacing-[2px] text-[10px] text-center tabular-nums">
                <thead class="text-muted"><tr><th class="w-16"></th>@for($h = 0; $h < 24; $h++)<th class="font-normal">{{ Fa::digits($h) }}</th>@endfor</tr></thead>
                <tbody>
                    @foreach($week as $d => $name)
                        <tr>
                            <th class="text-right font-normal text-muted text-[11px] pe-2 whitespace-nowrap">{{ $name }}</th>
                            @foreach($hours[$d] as $h => $n)
                                @php $deep = (int) round(85 * $n / $most); @endphp
                                <td class="h-6 rounded-[2px] {{ $deep > 50 ? 'text-paper' : 'text-ink' }}" title="{{ $name }}، ساعت {{ Fa::digits($h) }}: {{ Fa::num($n) }} بازدید"
                                    style="background: color-mix(in srgb, var(--cinnabar) {{ $n ? $deep + 5 : 0 }}%, var(--paper))">{{ $n ? Fa::num($n) : '' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="text-xs text-muted">در این بازه ساعت بازدیدها ثبت نشده است.</p>
    @endif
</x-ui.card>

<div class="grid gap-4 lg:grid-cols-2 items-start">
    <x-admin.visits.bars title="مرورگر" :bars="$browserBars" :empty="$later" />
    <x-admin.visits.bars title="سیستم‌عامل" :bars="$osBars" :empty="$later" />
</div>
