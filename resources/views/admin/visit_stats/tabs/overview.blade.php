@if($views === 0)
    <p class="py-10 text-center text-muted">در این بازه بازدیدی ثبت نشده است.</p>
@else
    <div class="grid grid-cols-2 md:grid-cols-3 2xl:grid-cols-6 gap-3">
        @foreach($tiles as $tile)
            <x-ui.card class="!p-4 flex flex-col gap-1">
                <div class="text-xs text-muted">{{ $tile['label'] }}</div>
                <div class="flex flex-wrap items-baseline gap-x-2">
                    <span class="text-2xl font-bold text-ink tabular-nums">{{ $tile['value'] }}</span>
                    <x-admin.visits.change :change="$tile['change']" short />
                </div>
                <div class="text-[11px] text-muted">{{ $tile['note'] }}</div>
                <div class="mt-auto pt-1"><x-admin.visits.spark :line="$tile['line']" /></div>
            </x-ui.card>
        @endforeach
    </div>

    <x-admin.visits.chart title="بازدید در هر روز" :chart="$trend" />

    <div class="grid gap-4 lg:grid-cols-2">
        <x-admin.visits.bars title="ورود به سایت" :bars="$entryBars" :more="$link(['tab' => 'sources'])" />
        <x-admin.visits.bars title="کشور بازدیدکننده" :bars="$countryBars" :more="$link(['tab' => 'audience'])" />
        <x-admin.visits.pages title="پربازدیدترین صفحه‌ها" :pages="$pages" :more="$link(['tab' => 'content'])" />
        <x-admin.visits.pages title="صفحه‌های فرود" :pages="$landing" :more="$link(['tab' => 'sources'])" note="صفحه‌هایی که خواننده از بیرون سایت به آن‌ها رسیده است." />
    </div>
@endif
