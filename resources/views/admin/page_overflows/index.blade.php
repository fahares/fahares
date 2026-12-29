@extends('layouts.admin')

@section('title', 'اسکرول افقی')
@section('page_title', 'اسکرول افقی')

@section('content')
@php
    use App\Support\Fa;

    $day = fn ($time) => \Illuminate\Support\Carbon::parse($time, 'UTC')->setTimezone('Asia/Tehran');
@endphp

<x-admin.tabs :options="[
    ['label' => 'باز', 'url' => route('admin.page-overflows.index'), 'active' => ! $mended, 'count' => $counts['open']],
    ['label' => 'برطرف‌شده', 'url' => route('admin.page-overflows.index', ['show' => 'mended']), 'active' => $mended, 'count' => $counts['mended']],
]" />

<div class="space-y-4 text-[13px]">
    <x-admin.notice>
        هر ردیف عنصری است که در موبایل یا تبلت از پهنای صفحه بیرون زده و صفحۀ سایت یا پنل را به اسکرول افقی انداخته است. نام بازدیدکننده ثبت نمی‌شود. در صفحه‌های شخصی اعضا فقط نوع صفحه و عنصر نگه داشته می‌شود، نه نشانی و متن.
        موردی که {{ Fa::num($keepDays) }} روز دیده نشود پاک می‌شود.
    </x-admin.notice>

    <x-admin.table :paginator="$rows" :is-empty="$rows->isEmpty()" :empty="$mended ? 'موردی برطرف‌شده علامت نخورده است.' : 'صفحه‌ای با اسکرول افقی گزارش نشده است.'">
        <x-slot:head>
            <x-admin.th>صفحه و عنصر</x-admin.th>
            <x-admin.th>بار</x-admin.th>
            <x-admin.th>بیرون‌زدگی</x-admin.th>
            <x-admin.th>پهنای صفحه</x-admin.th>
            <x-admin.th>آخرین بار</x-admin.th>
            <x-admin.th></x-admin.th>
        </x-slot:head>
        @foreach($rows as $row)
            <x-admin.row>
                <x-admin.cell main class="space-y-1">
                    <div dir="ltr" class="text-left font-bold [overflow-wrap:anywhere]">
                        @if($row->path !== '')
                            <a href="{{ implode('/', array_map('rawurlencode', explode('/', $row->path))) }}" target="_blank" class="text-cinnabar hover:underline">{{ $row->path }}</a>
                        @else
                            {{ $row->route }}
                        @endif
                    </div>
                    @if($row->sample !== '')
                        <div dir="auto" class="[overflow-wrap:anywhere]">{{ $row->sample }}</div>
                    @endif
                    <div dir="ltr" class="text-left font-mono text-[11px] text-muted [overflow-wrap:anywhere]">
                        <code>{{ $row->element ?: '?' }}</code>
                        @if($row->container !== '')
                            <br><code>in {{ $row->container }}</code>
                        @endif
                    </div>
                </x-admin.cell>
                <x-admin.cell label="بار" class="tabular-nums">{{ Fa::num($row->hits) }}</x-admin.cell>
                <x-admin.cell label="بیرون‌زدگی" class="tabular-nums whitespace-nowrap">{{ Fa::num($row->over) }} پیکسل</x-admin.cell>
                <x-admin.cell label="پهنای صفحه" class="tabular-nums whitespace-nowrap">{{ Fa::num($row->width) }} پیکسل</x-admin.cell>
                <x-admin.cell label="آخرین بار" class="text-muted whitespace-nowrap">@jdate($day($row->last_at), 'date')</x-admin.cell>
                <x-admin.cell actions>
                    @unless($mended)
                        <form action="{{ route('admin.page-overflows.mend', $row->id) }}" method="POST">
                            @csrf
                            <x-ui.btn type="submit" size="sm">برطرف شد</x-ui.btn>
                        </form>
                    @endunless
                </x-admin.cell>
            </x-admin.row>
        @endforeach
    </x-admin.table>
</div>
@endsection
