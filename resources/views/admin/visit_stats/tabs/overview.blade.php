@if($views === 0)
    <p class="py-10 text-center text-muted">در این بازه بازدیدی ثبت نشده است.</p>
@else
    <div class="grid grid-cols-2 md:grid-cols-3 2xl:grid-cols-6 gap-3">
        <x-admin.visits.tiles :tiles="$tiles" />
    </div>

    <x-admin.visits.chart title="بازدید در هر روز" :chart="$trend" />

    <div class="grid gap-4 lg:grid-cols-2">
        <x-admin.visits.bars title="ورود به سایت" :bars="$entryBars" :more="$link(['tab' => 'sources'])" />
        <x-admin.visits.bars title="کشور بازدیدکننده" :bars="$countryBars" :more="$link(['tab' => 'audience'])" />
        <x-admin.visits.pages title="پربازدیدترین صفحه‌ها" :pages="$pages" :report="$link" :more="$link(['tab' => 'content'])" />
        <x-admin.visits.pages title="صفحه‌های فرود" :pages="$landing" :report="$link" :more="$link(['tab' => 'sources'])" note="صفحه‌هایی که خواننده از بیرون سایت به آن‌ها رسیده است." />
    </div>
@endif
