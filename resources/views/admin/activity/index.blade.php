@extends('layouts.admin')

@section('title', 'فعالیت کاربران')
@section('page_title', 'فعالیت کاربران')

@section('content')
@php
    $num = fn ($v) => \App\Support\Fa::num($v);
    $periodLabel = \App\Http\Controllers\Admin\AuditLogController::PERIODS[$period];
    // a number of the table, opening that user's work of that kind in the audit log
    $cell = fn ($row, $kind) => $row[$kind]
        ? '<a href="' . e(route('admin.audit-logs.index', array_filter(['user' => $row['user']->id, 'period' => $period, 'decision' => $kind]))) . '" class="font-bold text-ink hover:text-cinnabar tabular-nums">' . e($num($row[$kind])) . '</a>'
        : '<span class="text-muted">—</span>';
@endphp

<x-admin.filters :action="route('admin.activity.index')">
    <select name="period" aria-label="بازۀ زمانی" class="admin-field">
        @foreach(\App\Http\Controllers\Admin\AuditLogController::PERIODS as $days => $label)
            <option value="{{ $days }}" @selected($period === (string) $days)>{{ $label }}</option>
        @endforeach
    </select>
    <span class="ms-auto text-xs text-muted">کار {{ $num($activity->count()) }} کاربر در {{ $periodLabel }}</span>
</x-admin.filters>

<p class="mb-3 text-xs text-muted">تأییدها، ردها و دیگر تصمیم‌های هر کاربر در صف‌های داوری، و دیگر تغییرهایی که در رکوردها داده است. کار سامانه و به‌روزرسانی از پیکره شمرده نمی‌شود. هر عدد فهرست همان کارها را در لاگ ممیزی باز می‌کند.</p>

<x-admin.table :is-empty="$activity->isEmpty()" empty="در این بازه کاربری کاری نکرده است.">
    <x-slot:head>
        <x-admin.th>کاربر</x-admin.th>
        @foreach(\App\Models\AuditLog::DECISION_LABELS as $label)
            <x-admin.th>{{ $label }}</x-admin.th>
        @endforeach
        <x-admin.th>دیگر تغییرها</x-admin.th>
        <x-admin.th>آخرین کار</x-admin.th>
    </x-slot:head>
    @foreach($activity as $row)
        <x-admin.row>
            <x-admin.cell main>
                <a href="{{ route('admin.audit-logs.index', ['user' => $row['user']->id, 'period' => $period]) }}" class="font-bold text-ink hover:text-cinnabar">{{ $row['user']->name }}</a>
                @can('users.manage')
                    <span class="block text-xs text-muted" dir="ltr">{{ $row['user']->email }}</span>
                @endcan
            </x-admin.cell>
            @foreach(\App\Models\AuditLog::DECISION_LABELS as $kind => $label)
                <x-admin.cell :label="$label">{!! $cell($row, $kind) !!}</x-admin.cell>
            @endforeach
            <x-admin.cell label="دیگر تغییرها">
                @if($row['other'])
                    <a href="{{ route('admin.audit-logs.index', ['user' => $row['user']->id, 'period' => $period]) }}" class="tabular-nums hover:text-cinnabar">{{ $num($row['other']) }}</a>
                @else
                    <span class="text-muted">—</span>
                @endif
            </x-admin.cell>
            <x-admin.cell label="آخرین کار" class="text-muted whitespace-nowrap">@jdate(\Illuminate\Support\Carbon::parse($row['last_at']), 'long')</x-admin.cell>
        </x-admin.row>
    @endforeach
</x-admin.table>
@endsection
