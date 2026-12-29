@props(['downloads'])
@php use App\Support\Fa; @endphp
{{-- The clicks on the download links of the «دادۀ باز» page (step 14.903, App\Support\DownloadClicks) --}}
<section class="space-y-2" data-download-clicks>
    <h2 class="rubric text-base">دانلود دادۀ باز</h2>
    <p class="text-xs text-muted leading-6">{{ Fa::num($downloads['files']) }} کلیک روی پرونده‌ها، از حدود {{ Fa::num($downloads['people']) }} نفر. ثبت از دی ۱۴۰۵؛ دانلود مستقیم از گیت‌هاب در این شمار نیست و پالایه‌ها بر آن اثر ندارند.</p>
    <div class="grid gap-4 lg:grid-cols-2 items-start">
        <x-admin.visits.bars title="کلیک روی هر پیوند" :bars="$downloads['itemBars']" note="هر بار باز شدن صفحه، برای هر پیوند یک بار." />
        <x-admin.visits.bars title="کشور دانلودکنندگان" :bars="$downloads['countryBars']" note="شمار افراد، تنها برای پرونده‌ها." />
    </div>
</section>
