@php use App\Support\Fa; use App\Support\Referrers; @endphp
<x-admin.visits.chart title="ورود به سایت در هر روز" :chart="$entriesChart"
    :note="Fa::num($entries['total']) . ' ورود از بیرون سایت؛ ' . Fa::num($entries['internal']) . ' بازدید دیگر با کلیک درون خود سایت یا بازگشت از ورود با حساب Google بوده است.'" />

<div class="grid gap-4 lg:grid-cols-2 items-start">
    <x-admin.visits.bars title="سهم هر راه ورود" :bars="$entryBars" />
    <x-admin.visits.bars title="سایت‌ها و برنامه‌های ارجاع‌دهنده" :bars="$siteBars" note="فقط دامنه، یا نام برنامه در اندروید، ثبت می‌شود." />
</div>

<section class="space-y-2">
    <x-admin.tabs class="!mb-0" :options="collect(['' => 'همۀ راه‌ها'] + array_diff_key(Referrers::GROUPS, ['direct' => 1]))
        ->map(fn ($label, $key) => ['label' => $label, 'url' => $link(['group' => $key ?: null]), 'active' => (string) $group === (string) $key])->values()->all()" />
    <x-admin.visits.pages title="صفحه‌های فرود" :pages="$landing" :report="$link" groups
        note="صفحه‌هایی که خواننده از بیرون سایت به آن‌ها رسیده است. ورود مستقیم (بی ارجاع‌دهنده) در این فهرست نیست." />
</section>

<x-ui.card class="space-y-2">
    <h2 class="rubric text-base">پیوندهای نشان‌دار</h2>
    <p class="text-[11px] text-muted">پیوندی که با <bdi dir="ltr">?utm_source=telegram&amp;utm_campaign=nowruz</bdi> پخش شود اینجا جدا شمرده می‌شود.</p>
    @forelse($campaigns as $name => $n)
        <div class="flex gap-3"><bdi class="text-ink">{{ $name }}</bdi><span class="ms-auto tabular-nums">{{ Fa::num($n) }}</span></div>
    @empty
        <p class="text-xs text-muted">در این بازه بازدیدی از پیوند نشان‌دار نبوده است.</p>
    @endforelse
</x-ui.card>
