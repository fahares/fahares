@php
    use App\Support\Fa;
    use App\Support\PageViews;
    $time = fn (float $s) => $s >= 60 ? Fa::digits((int) floor($s / 60)) . ' دقیقه و ' . Fa::digits((int) $s % 60) . ' ثانیه' : Fa::digits((int) round($s)) . ' ثانیه';
    $decimal = fn (float $n) => Fa::digits(str_replace('.', '٫', (string) round($n, 1)));
@endphp
@if($visits['n'])
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3">
        @foreach([
            ['نشست', Fa::num($visits['n']), 'نیم ساعت بی صفحۀ تازه، نشست را می‌بندد'],
            ['صفحه در هر نشست', $decimal($visits['pages']), 'میانگین'],
            ['نشست تک‌صفحه‌ای', Fa::digits((int) round(100 * $visits['single'])) . '٪', 'خواننده تنها یک صفحه دیده است'],
            ['زمان خواندن در نشست', $time($visits['seconds']), 'میانگین؛ فقط وقتی صفحه جلوی چشم بوده است'],
            ['ژرفای خواندن', Fa::digits((int) round($visits['scroll'])) . '٪', 'میانگین بخشی از صفحه که دیده شده است'],
        ] as [$label, $value, $note])
            <x-ui.card class="!p-4">
                <div class="text-xs text-muted">{{ $label }}</div>
                <div class="text-xl font-bold text-ink tabular-nums mt-1">{{ $value }}</div>
                <div class="text-[11px] text-muted mt-1">{{ $note }}</div>
            </x-ui.card>
        @endforeach
    </div>
@else
    <x-admin.notice>نشست‌ها، زمان خواندن و ژرفای خواندن از انتشار این نسخه ثبت می‌شوند و در این بازه هنوز داده‌ای ندارند.</x-admin.notice>
@endif

@if($reading->isNotEmpty())
    <section class="space-y-2">
        <h2 class="rubric text-base">زمان خواندن هر گونه صفحه</h2>
        <x-admin.table>
            <x-slot:head><x-admin.th>گونه</x-admin.th><x-admin.th>میانگین زمان</x-admin.th><x-admin.th>ژرفا</x-admin.th><x-admin.th>بازدید سنجیده</x-admin.th></x-slot:head>
            @foreach($reading as $row)
                <x-admin.row>
                    <x-admin.cell main>{{ PageViews::TYPE_LABELS[$row->type] ?? $row->type }}</x-admin.cell>
                    <x-admin.cell label="میانگین زمان">{{ $time((float) $row->seconds) }}</x-admin.cell>
                    <x-admin.cell label="ژرفا">{{ Fa::digits((int) round((float) $row->scroll)) }}٪</x-admin.cell>
                    <x-admin.cell label="بازدید سنجیده" class="tabular-nums">{{ Fa::num($row->n) }}</x-admin.cell>
                </x-admin.row>
            @endforeach
        </x-admin.table>
    </section>
@endif

<section class="space-y-2" data-visit-networks>
    <h2 class="rubric text-base">بازه‌های IP پربازدید</h2>
    <p class="text-[11px] text-muted">در حداکثر ۳۰ روز پایانی بازه. بازه‌ای با نشانی‌های بسیار و یکی دو بازدید از هر کدام معمولاً ربات است.</p>
    <x-admin.table :is-empty="$networks->isEmpty()" empty="در این بازه نشانی‌ای ثبت نشده است.">
        <x-slot:head><x-admin.th>بازه</x-admin.th><x-admin.th>کشور</x-admin.th><x-admin.th>نشانی</x-admin.th><x-admin.th>بازدید</x-admin.th><x-admin.th>از اعضا</x-admin.th></x-slot:head>
        @foreach($networks as $network)
            <x-admin.row>
                <x-admin.cell main><span dir="ltr" class="tabular-nums">{{ $network->network }}</span></x-admin.cell>
                <x-admin.cell label="کشور">{{ $network->country }}</x-admin.cell>
                <x-admin.cell label="نشانی" class="tabular-nums">{{ Fa::num($network->ips) }}</x-admin.cell>
                <x-admin.cell label="بازدید" class="tabular-nums">{{ Fa::num($network->views) }}</x-admin.cell>
                <x-admin.cell label="از اعضا" class="tabular-nums">{{ Fa::num($network->members) }}</x-admin.cell>
            </x-admin.row>
        @endforeach
    </x-admin.table>
</section>
