@extends('layouts.admin')

@section('title', 'آمار میز کار')
@section('page_title', 'آمار میز کار')

@section('content')
@php
    use App\Http\Controllers\Admin\DeskStatsController as Stats;
    use App\Support\DeskUsage;
    use App\Support\Fa;

    $url = fn (array $with) => route('admin.desk-stats.index', array_filter($with + ['days' => $days, 'staff' => $staff ? 1 : null]));
    $periods = [];
    foreach (Stats::PERIODS as $d => $label) {
        $periods[] = ['label' => $label, 'url' => $url(['days' => $d]), 'active' => $days === $d];
    }
    $pct = fn ($part, $whole) => $whole ? Fa::digits(round(100 * $part / $whole)) . '٪' : '—';
    $tiles = [
        ['اعضای فعال', Fa::num($active), 'دست‌کم یک صفحه از سایت را باز کردند'],
        ['میز کار را باز کردند', Fa::num($visited), $pct($visited, $active) . ' از اعضای فعال'],
        ['دست‌کم یک امکان را به کار بردند', Fa::num($users), $pct($users, $active) . ' از اعضای فعال'],
        ['بیش از یک امکان', Fa::num($depth['2'] + $depth['3']), 'دو امکان: ' . Fa::num($depth['2']) . '، سه یا بیشتر: ' . Fa::num($depth['3'])],
    ];
    $signals = collect([
        ['یادداشتی که نوشته شد و ذخیره‌نشده بسته شد', $left, 'شاید دکمۀ ذخیره دیده نمی‌شود یا جای یادداشت کوچک است.'],
        ['جست‌وجو یا فیلتر بی‌نتیجه در میز کار', $notFound, 'از ' . Fa::num($found['times']) . ' بار جست‌وجو. شاید جست‌وجو همۀ فیلدها را نمی‌بیند.'],
    ]);
    foreach ($tabs as $tab) {
        $signals->push(['برگۀ خالی «' . $tab['label'] . '»', $tab['empty'], 'از ' . Fa::num($tab['seen']['times']) . ' بار باز شدن. عضو آمد و چیزی نداشت؛ راهنمای همان برگه باید راه شروع را نشان دهد.']);
    }
    foreach ($tools as $tool) {
        $signals->push(['کار ناموفق: ' . $tool['label'], $tool['failed'], 'کاری که عضو خواست و سایت نپذیرفت یا نتوانست ذخیره کند.']);
    }
    $signals = $signals->filter(fn ($s) => $s[1]['times'] > 0)->sortByDesc(fn ($s) => $s[1]['members']);
@endphp

<div class="flex flex-wrap items-start justify-between gap-x-6">
    <x-admin.tabs :options="$periods" />
    <x-admin.tabs :options="[
        ['label' => 'بی مدیران و ویراستاران', 'url' => $url(['staff' => null]), 'active' => ! $staff],
        ['label' => 'با آنان', 'url' => $url(['staff' => 1]), 'active' => $staff],
    ]" />
</div>

<div class="space-y-6 text-[13px]">
    <x-admin.notice>
        از هر عضو فقط نوع کار و شمار آن در هر روز ثبت می‌شود؛ نه رکورد، نه نشانی و نه متن یادداشت. این صفحه هم نام کسی را نشان نمی‌دهد.
        @if($firstEvent)
            رفتار اعضا از @jdate(\Illuminate\Support\Carbon::parse($firstEvent), 'date') ثبت می‌شود؛ «مانده در میز کار» و جدول هفتگی از آغاز میز کارند.
        @else
            هنوز رفتاری ثبت نشده است؛ «مانده در میز کار» و جدول هفتگی از آغاز میز کارند.
        @endif
        شمار کاربران هنوز کم است: به شمار اعضا نگاه کنید، نه به درصدها، و پیش از هر تغییر بزرگ با چند نفرشان گفت‌وگو کنید.
        <a href="{{ route('admin.member-stats.index', ['days' => $days]) }}" class="font-bold text-cinnabar hover:underline">اعضا و سلامت سایت</a>
    </x-admin.notice>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        @foreach($tiles as [$label, $value, $note])
            <x-ui.card class="!p-4">
                <div class="text-xs text-muted">{{ $label }}</div>
                <div class="text-2xl font-bold text-ink tabular-nums mt-1">{{ $value }}</div>
                <div class="text-[11px] text-muted mt-1">{{ $note }}</div>
            </x-ui.card>
        @endforeach
    </div>

    <section class="space-y-2" data-desk-tools>
        <h2 class="rubric text-base">هر امکان تا کجا پیش می‌رود</h2>
        <ul class="text-[11px] text-muted leading-6 list-disc ps-4">
            <li>کم دیده می‌شود: امکان پنهان است؛ جای آن یا معرفی‌اش را عوض کنید.</li>
            <li>باز می‌کنند و به کار نمی‌برند: رابط روشن نیست یا آن چیزی نیست که می‌خواستند.</li>
            <li>یک بار به کار می‌برند و برنمی‌گردند: خود امکان گرهی از کارشان باز نکرده است.</li>
        </ul>
        <x-admin.table>
            <x-slot:head>
                <x-admin.th>امکان</x-admin.th>
                <x-admin.th>برگه‌اش را دیدند</x-admin.th>
                <x-admin.th>بازش کردند</x-admin.th>
                <x-admin.th>به کار بردند</x-admin.th>
                <x-admin.th>در روز دیگری هم</x-admin.th>
                <x-admin.th>مانده در میز کار</x-admin.th>
            </x-slot:head>
            @foreach($tools as $key => $tool)
                <x-admin.row data-tool="{{ $key }}">
                    <x-admin.cell main>{{ $tool['label'] }}</x-admin.cell>
                    <x-admin.cell label="برگه‌اش را دیدند" class="tabular-nums">{{ Fa::num($tool['seen']['members']) }} عضو</x-admin.cell>
                    <x-admin.cell label="بازش کردند" class="tabular-nums">{{ $tool['opened'] ? Fa::num($tool['opened']['members']) . ' عضو' : '—' }}</x-admin.cell>
                    <x-admin.cell label="به کار بردند" class="tabular-nums">{{ Fa::num($tool['used']['members']) }} عضو <span class="text-[11px] text-muted">({{ Fa::num($tool['used']['times']) }} بار)</span></x-admin.cell>
                    <x-admin.cell label="در روز دیگری هم" class="tabular-nums">{{ Fa::num($tool['again']) }} عضو</x-admin.cell>
                    <x-admin.cell label="مانده در میز کار" class="tabular-nums">{{ Fa::num($tool['kept']['n']) }} <span class="text-[11px] text-muted">از {{ Fa::num($tool['kept']['members']) }} عضو</span></x-admin.cell>
                </x-admin.row>
            @endforeach
        </x-admin.table>
        <p class="text-[11px] text-muted">نشان، یادداشت و صف خواندن را از صفحۀ خود رکورد هم می‌شود به کار برد، پس «به کار بردند» می‌تواند از «دیدند» بیشتر باشد. دنبال کردن و جست‌وجوی ذخیره‌شده یک برگه دارند.</p>
    </section>

    <section class="space-y-2" data-desk-signals>
        <h2 class="rubric text-base">کجا گیر می‌کنند</h2>
        <x-admin.table :is-empty="$signals->isEmpty()" empty="در این بازه نشانه‌ای ثبت نشده است.">
            <x-slot:head>
                <x-admin.th>نشانه</x-admin.th>
                <x-admin.th>عضو</x-admin.th>
                <x-admin.th>بار</x-admin.th>
                <x-admin.th>چه می‌گوید</x-admin.th>
            </x-slot:head>
            @foreach($signals as [$label, $count, $why])
                <x-admin.row>
                    <x-admin.cell main>{{ $label }}</x-admin.cell>
                    <x-admin.cell label="عضو" class="tabular-nums">{{ Fa::num($count['members']) }}</x-admin.cell>
                    <x-admin.cell label="بار" class="tabular-nums">{{ Fa::num($count['times']) }}</x-admin.cell>
                    <x-admin.cell label="چه می‌گوید" class="text-[12px] text-muted">{{ $why }}</x-admin.cell>
                </x-admin.row>
            @endforeach
        </x-admin.table>
    </section>

    <section class="space-y-2" data-desk-feedback>
        <h2 class="rubric text-base">آنچه خودشان نوشته‌اند <span class="font-sans text-xs font-normal text-muted">{{ Fa::num($feedbackTotal) }} پیام</span></h2>
        <p class="text-[11px] text-muted">پاسخ‌ها به پرسش پایین میز کار: «چه چیزی در میز کار کم است یا کار را سخت می‌کند؟» هر پاسخ یک بازخورد سایت است و از همان‌جا می‌توان جواب داد.</p>
        @if($feedback->isNotEmpty())
            <ul class="bg-surface border border-line divide-y divide-line">
                @foreach($feedback as $message)
                    <li class="px-4 py-3">
                        <a href="{{ route('admin.suggestions.show', $message) }}" class="block hover:text-cinnabar">
                            <span class="whitespace-pre-line" dir="auto">{{ \Illuminate\Support\Str::limit($message->suggested_value, 400) }}</span>
                            <span class="block mt-1 text-[11px] text-muted">@jdate($message->created_at, 'date')</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="space-y-2" data-desk-weeks>
        <h2 class="rubric text-base">هر هفته چه ساخته شد</h2>
        <p class="text-[11px] text-muted">از شنبه؛ شمار چیزها و در پرانتز شمار اعضا. آنچه بعداً حذف شده در این جدول نیست.</p>
        <x-admin.table :is-empty="$weeks === []" empty="هنوز چیزی در میز کار نیست.">
            <x-slot:head>
                <x-admin.th>هفته</x-admin.th>
                @foreach(DeskUsage::TOOLS as $tool)<x-admin.th>{{ $tool['label'] }}</x-admin.th>@endforeach
            </x-slot:head>
            @foreach($weeks as $week => $made)
                <x-admin.row>
                    <x-admin.cell main>@jdate(\Illuminate\Support\Carbon::parse($week), 'date')</x-admin.cell>
                    @foreach(DeskUsage::TOOLS as $key => $tool)
                        <x-admin.cell :label="$tool['label']" class="tabular-nums">
                            @isset($made[$key]){{ Fa::num($made[$key]['n']) }} <span class="text-[11px] text-muted">({{ Fa::num($made[$key]['members']) }})</span>@else<span class="text-muted">—</span>@endisset
                        </x-admin.cell>
                    @endforeach
                </x-admin.row>
            @endforeach
        </x-admin.table>
    </section>

    <div class="grid lg:grid-cols-2 gap-6 items-start">
        <x-admin.visits.bars title="چه چیزی را نشان می‌گذارند" :bars="$marks" note="همۀ نشان‌های مانده، از آغاز میز کار." empty="هنوز نشانی نیست." />
        <x-ui.card class="space-y-2" data-desk-events>
            <h2 class="rubric text-base">همۀ کارها در این بازه</h2>
            @forelse($done as $event)
                <div class="flex items-baseline justify-between gap-2">
                    <span>{{ $event['label'] }}</span>
                    <span class="tabular-nums whitespace-nowrap">{{ Fa::num($event['times']) }} بار <span class="text-[11px] text-muted">({{ Fa::num($event['members']) }} عضو)</span></span>
                </div>
            @empty
                <p class="text-xs text-muted">کاری ثبت نشده است.</p>
            @endforelse
        </x-ui.card>
    </div>
</div>
@endsection
