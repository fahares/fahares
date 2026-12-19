@extends('layouts.admin')

@section('title', 'آمار جست‌وجو')
@section('page_title', 'آمار جست‌وجو')

@section('content')
@php
    use App\Http\Controllers\Admin\SearchStatsController as Stats;
    use App\Support\Fa;

    $periods = [];
    foreach (Stats::PERIODS as $d => $label) {
        $periods[] = ['label' => $label, 'url' => route('admin.search-stats.index', ['days' => $d]), 'active' => $days === $d];
    }
    $searches = (int) $totals->searches;
    $answered = (int) $totals->answered;
    $pct = fn ($part, $whole) => $whole ? Fa::digits(round(100 * $part / $whole)) . '٪' : '—';
    $tabLabels = ['works' => 'آثار', 'manuscripts' => 'نسخه‌ها', 'authors' => 'پدیدآوران', 'scribes' => 'کاتبان', 'sources' => 'منابع', 'people' => 'اشخاص (زبانۀ پیشین)', 'insights' => 'جدول بینش‌ها'];
    $scopeLabels = ['titles' => 'فقط عنوان', 'titles_names' => 'عنوان و نام', 'all' => 'همۀ اطلاعات'];
    $maxDay = max(1, ...array_column($daily, 'n'));
    // an export of an insights table (backlog item 204) has the table's key as its query: the way is to the page
    $searchUrl = fn ($row) => $row->type === 'insights' ? route('insights') : route('search', ['q' => $row->query, 'type' => $row->type]);
    $tiles = [
        ['جست‌وجو', Fa::num($searches), Fa::num((int) $totals->queries) . ' عبارت متفاوت'],
        ['بی‌نتیجه', $pct((int) $totals->empty, $searches), Fa::num((int) $totals->empty) . ' جست‌وجو'],
        ['نتیجه‌ای باز شد', $pct((int) $totals->clicked, $answered), 'از جست‌وجوهای نتیجه‌دار'],
        ['نتیجۀ اول باز شد', $pct((int) $totals->first_clicked, (int) $totals->clicked), $totals->avg_position ? 'میانگین رتبه ' . Fa::digits(round($totals->avg_position, 1)) : 'از نتیجه‌های بازشده'],
        ['کاربران واردشده', $pct((int) $totals->members, $searches), Fa::num((int) $totals->users) . ' کاربر یکتا با سابقۀ روشن'],
    ];
@endphp

<x-admin.tabs :options="$periods" />

<div class="space-y-6 text-[13px]">
    <x-admin.notice>
        جست‌وجوهای نخستین صفحۀ نتایج ثبت می‌شوند. جست‌وجوی مهمان بی‌نام است. جست‌وجوی کاربر واردشده با حسابش نگه داشته می‌شود، مگر آنکه در «حساب من» خاموشش کرده باشد؛ جست‌وجوهای هر کاربر در صفحۀ او در «کاربران» دیده می‌شود. ربات‌ها و جست‌وجوی فوری سربرگ شمرده نمی‌شوند.
        «باز شد» یعنی کاربر از همان صفحه نتیجه‌ای را گشود.
    </x-admin.notice>

    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
        @foreach($tiles as [$label, $value, $note])
            <x-ui.card class="!p-4">
                <div class="text-xs text-muted">{{ $label }}</div>
                <div class="text-2xl font-bold text-ink tabular-nums mt-1">{{ $value }}</div>
                <div class="text-[11px] text-muted mt-1">{{ $note }}</div>
            </x-ui.card>
        @endforeach
    </div>

    @if($searches === 0)
        <p class="py-10 text-center text-muted">در این بازه جست‌وجویی ثبت نشده است.</p>
    @else
        <x-ui.card class="space-y-3">
            <h2 class="rubric text-base">جست‌وجو در هر روز</h2>
            {{-- One series: the day's searches; the tooltip also gives the ones that found nothing --}}
            <div class="flex items-end gap-[2px] h-32 border-b border-line-strong" role="img" aria-label="شمار جست‌وجو در هر روز">
                @foreach($daily as $d)
                    <div class="flex-1 min-w-[1px] h-full flex items-end group relative" title="@jdate($d['day'], 'date'): {{ Fa::num($d['n']) }} جست‌وجو، {{ Fa::num($d['empty']) }} بی‌نتیجه">
                        <div class="w-full rounded-t-[4px] bg-cinnabar/80 group-hover:bg-cinnabar transition" style="height: {{ $d['n'] ? max(2, round(100 * $d['n'] / $maxDay)) : 0 }}%"></div>
                    </div>
                @endforeach
            </div>
            <div class="flex justify-between text-[11px] text-muted tabular-nums">
                <span>@jdate($daily[0]['day'], 'date')</span>
                <span>بیشترین: {{ Fa::num($maxDay) }} در روز</span>
                <span>@jdate(end($daily)['day'], 'date')</span>
            </div>
        </x-ui.card>

        @foreach([
            ['پرتکرارترین جست‌وجوها', $top, 'جست‌وجویی ثبت نشده است.'],
            ['جست‌وجوهای بی‌نتیجه', $empty, 'همۀ جست‌وجوها نتیجه داشته‌اند.'],
            ['با واژه‌های کمتر پاسخ داده شد', $relaxed, 'جست‌وجویی به سست‌کردن نیاز نداشت.'],
            ['نتیجه‌دار ولی بی‌کلیک', $unopened, 'جست‌وجوی تکراری بی‌کلیکی نیست.'],
        ] as [$title, $rows, $none])
            <section class="space-y-2">
                <h2 class="rubric text-base">{{ $title }}</h2>
                @if($title === 'جست‌وجوهای بی‌نتیجه')
                    <p class="text-xs text-muted">فقط جست‌وجوهای بی‌صافی: عبارتی که با صافی‌ها (مثلاً سده یا موضوعی خاص) به هیچ رسیده، اینجا شمرده نمی‌شود.</p>
                @endif
                @if($title === 'با واژه‌های کمتر پاسخ داده شد')
                    <p class="text-xs text-muted">با همۀ واژه‌ها چیزی پیدا نشد و صفحه نتیجه‌های جست‌وجوی سست‌ترش را نشان داد: بی گیومه، با جدا کردن «و» یا عدد، بی واژه‌هایی چون «کتاب» و «نسخه»، یا با بخشی از واژه‌ها. «میانگین نتیجه» شمار همین نتیجه‌هاست.</p>
                @endif
                @if($title === 'نتیجه‌دار ولی بی‌کلیک')
                    <p class="text-xs text-muted">دست‌کم دو بار جست‌وجو شده و نتیجه داشته، ولی هیچ نتیجه‌ای باز نشده است: احتمالاً نتیجه‌ها آن چیزی نبوده که کاربر می‌خواست.</p>
                @endif
                <x-admin.table :is-empty="$rows->isEmpty()" :empty="$none">
                    <x-slot:head>
                        <x-admin.th>عبارت</x-admin.th>
                        <x-admin.th>دفعات</x-admin.th>
                        <x-admin.th>میانگین نتیجه</x-admin.th>
                        <x-admin.th>باز شد</x-admin.th>
                        <x-admin.th>تب</x-admin.th>
                        <x-admin.th>آخرین بار</x-admin.th>
                    </x-slot:head>
                    @foreach($rows as $row)
                        <x-admin.row>
                            <x-admin.cell main><a href="{{ $searchUrl($row) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $row->query }}</a>@if($row->relaxed ?? null) <span class="text-[11px] text-muted">({{ \App\Models\SearchLog::RELAXED[$row->relaxed] ?? $row->relaxed }})</span>@endif</x-admin.cell>
                            <x-admin.cell label="دفعات" class="tabular-nums">{{ Fa::num($row->n) }}</x-admin.cell>
                            <x-admin.cell label="میانگین نتیجه" class="tabular-nums">{{ Fa::num((int) $row->results) }}</x-admin.cell>
                            <x-admin.cell label="باز شد" class="tabular-nums">{{ $pct((int) $row->clicks, (int) $row->n) }}</x-admin.cell>
                            <x-admin.cell label="تب">{{ $tabLabels[$row->type] ?? $row->type }}</x-admin.cell>
                            <x-admin.cell label="آخرین بار" class="text-muted whitespace-nowrap">@jdate(\Illuminate\Support\Carbon::parse($row->last_at), 'date')</x-admin.cell>
                        </x-admin.row>
                    @endforeach
                </x-admin.table>
            </section>
        @endforeach

        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            @foreach([
                ['تب جست‌وجو', $tabs->mapWithKeys(fn ($n, $k) => [$tabLabels[$k] ?? $k => $n])],
                ['دامنۀ جست‌وجو', $scopes->mapWithKeys(fn ($n, $k) => [$scopeLabels[$k] ?? $k => $n])],
                ['فیلترهای به‌کاررفته', $filters->mapWithKeys(fn ($n, $k) => [Stats::FILTER_LABELS[$k] ?? $k => $n])],
                ['نمونه‌های صفحۀ خانه (جدا از جست‌وجوها)', $examples->pluck('n', 'query')],
                ['رتبۀ نتیجۀ بازشده', collect([1 => 'اول', 2 => 'دوم', 3 => 'سوم', 4 => '۴ تا ۱۰', 11 => 'پس از ۱۰'])->mapWithKeys(fn ($l, $b) => [$l => $positions[$b] ?? 0])],
            ] as [$title, $counts])
                <x-ui.card class="space-y-2">
                    <h2 class="rubric text-base">{{ $title }}</h2>
                    @php $sum = max(1, $counts->sum()); @endphp
                    @forelse($counts->filter() as $label => $n)
                        <div>
                            <div class="flex items-baseline gap-2">
                                <span class="text-ink">{{ $label }}</span>
                                <span class="leader"></span>
                                <span class="tabular-nums text-muted">{{ Fa::num($n) }} <span class="text-[11px]">({{ $pct($n, $sum) }})</span></span>
                            </div>
                            <div class="h-1 mt-1 bg-line rounded-full overflow-hidden"><div class="h-full bg-cinnabar/80 rounded-full" style="width: {{ round(100 * $n / $sum) }}%"></div></div>
                        </div>
                    @empty
                        <p class="text-xs text-muted">موردی نیست.</p>
                    @endforelse
                </x-ui.card>
            @endforeach
        </div>
    @endif

    {{-- Downloads of the results as files (backlog item 85) --}}
    <section class="space-y-3">
        <h2 class="rubric text-base">خروجی‌های اکسل و CSV</h2>
        @if($exports['total'] === 0)
            <p class="text-xs text-muted">در این بازه خروجی‌ای گرفته نشده است.</p>
        @else
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                @foreach([
                    ['خروجی', Fa::num($exports['total']), ''],
                    ['اکسل / CSV', Fa::num((int) ($exports['formats']['xlsx'] ?? 0)) . ' / ' . Fa::num((int) ($exports['formats']['csv'] ?? 0)), ''],
                    ['بیش از سقف ردیف', Fa::num($exports['capped']), Fa::num($exports['queued']) . ' بار فایل کامل در صف ساخته شد'],
                    ['تب‌ها', collect($exports['tabs'])->map(fn ($n, $t) => ($tabLabels[$t] ?? $t) . ' ' . Fa::num($n))->implode('، '), ''],
                ] as [$label, $value, $note])
                    <x-ui.card class="!p-4">
                        <div class="text-xs text-muted">{{ $label }}</div>
                        <div class="text-lg font-bold text-ink tabular-nums mt-1">{{ $value }}</div>
                        @if($note)<div class="text-[11px] text-muted mt-1">{{ $note }}</div>@endif
                    </x-ui.card>
                @endforeach
            </div>
            <x-admin.table :is-empty="$exports['top']->isEmpty()" empty="">
                <x-slot:head>
                    <x-admin.th>جست‌وجوی خروجی‌گرفته</x-admin.th>
                    <x-admin.th>دفعات</x-admin.th>
                    <x-admin.th>بیشترین نتیجه</x-admin.th>
                    <x-admin.th>تب</x-admin.th>
                    <x-admin.th>آخرین بار</x-admin.th>
                </x-slot:head>
                @foreach($exports['top'] as $row)
                    <x-admin.row>
                        <x-admin.cell main>@if($row->query !== '')<a href="{{ $searchUrl($row) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $row->query }}</a>@else<span class="text-muted">فقط فیلتر یا همه</span>@endif</x-admin.cell>
                        <x-admin.cell label="دفعات" class="tabular-nums">{{ Fa::num($row->n) }}</x-admin.cell>
                        <x-admin.cell label="بیشترین نتیجه" class="tabular-nums">{{ Fa::num((int) $row->results) }}</x-admin.cell>
                        <x-admin.cell label="تب">{{ $tabLabels[$row->type] ?? $row->type }}</x-admin.cell>
                        <x-admin.cell label="آخرین بار" class="text-muted whitespace-nowrap">@jdate(\Illuminate\Support\Carbon::parse($row->last_at), 'date')</x-admin.cell>
                    </x-admin.row>
                @endforeach
            </x-admin.table>
        @endif
    </section>
</div>
@endsection
