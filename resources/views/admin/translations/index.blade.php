@extends('layouts.admin')

@section('title', 'ترجمۀ واژگان')
@section('page_title', 'ترجمۀ واژگان')

@section('content')
@php
    $fieldLabels = ['name' => 'نام', 'full_name' => 'نام کامل', 'title' => 'عنوان', 'short_name' => 'نام کوتاه'];
    $query = fn (array $change) => route('admin.translations.index', array_filter($change + ['kind' => $kind, 'locale' => $locale, 'missing' => $missing ? 1 : null, 'q' => $search ?: null]));
@endphp
<p class="text-sm text-muted leading-7 mb-4">
    نام هر رکورد در صفحه‌های زبان دیگر: اگر این‌جا نوشته شود همان می‌آید؛ وگرنه پیش‌نویس پروندۀ واژگان (خاکستری، درون خانه)، و اگر آن هم نباشد نام فارسی.
    خانۀ خالی یعنی ترجمۀ نوشته‌شده برداشته شود.
</p>

<nav class="flex flex-wrap items-center gap-2 mb-4 text-sm" aria-label="گونۀ واژگان">
    @foreach($kinds as $key => [$class, $label])
        <a href="{{ $query(['kind' => $key, 'q' => null]) }}" @class(['px-3 py-1.5 border rounded-sm', 'border-cinnabar text-cinnabar font-bold' => $key === $kind, 'border-line text-ink hover:border-cinnabar' => $key !== $kind])>{{ $label }}</a>
    @endforeach
    @if(count($locales) > 1)
        <span class="text-muted ms-3">زبان:</span>
        @foreach($locales as $code)
            <a href="{{ $query(['locale' => $code]) }}" @class(['px-3 py-1.5 border rounded-sm', 'border-cinnabar text-cinnabar font-bold' => $code === $locale, 'border-line text-ink' => $code !== $locale])>{{ config("locales.supported.$code.name") }}</a>
        @endforeach
    @endif
</nav>

<x-admin.filters :action="route('admin.translations.index')" :reset="($search || $missing) ? $query(['q' => null, 'missing' => null]) : null" :total="$rows->count()" noun="رکورد">
    <input type="hidden" name="kind" value="{{ $kind }}">
    <input type="hidden" name="locale" value="{{ $locale }}">
    <input type="search" name="q" value="{{ $search }}" placeholder="نام فارسی" aria-label="جست‌وجوی نام" class="admin-field flex-1 basis-48">
    <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="missing" value="1" @checked($missing)> تنها ناقص‌ها ({{ \App\Support\Fa::num($missingCount) }} از {{ \App\Support\Fa::num($total) }})</label>
</x-admin.filters>

<form method="POST" action="{{ route('admin.translations.update') }}" data-translations>
    @csrf
    @method('PUT')
    <input type="hidden" name="kind" value="{{ $kind }}">
    <input type="hidden" name="locale" value="{{ $locale }}">
    <x-admin.table :is-empty="$rows->isEmpty()" empty="رکوردی با این مشخصات نیست.">
        <x-slot:head>
            <x-admin.th>فارسی</x-admin.th>
            <x-admin.th>{{ config("locales.supported.$locale.name") }}</x-admin.th>
        </x-slot:head>
        @foreach($rows as $row)
            @foreach($row['fields'] as $field => $f)
                <x-admin.row>
                    <x-admin.cell main>
                        <span class="font-bold text-ink">{{ $f['value'] }}</span>
                        @if(count($row['fields']) > 1)<span class="text-xs text-muted">{{ $fieldLabels[$field] ?? $field }}</span>@endif
                        <span class="text-xs text-muted tabular-nums">#{{ \App\Support\Fa::digits($row['record']->id) }}</span>
                    </x-admin.cell>
                    <x-admin.cell :label="config('locales.supported.' . $locale . '.name')">
                        <input type="text" name="values[{{ $row['record']->id }}][{{ $field }}]" value="{{ $f['written'] }}" placeholder="{{ $f['draft'] ?? 'ترجمه ندارد' }}"
                            lang="{{ $locale }}" dir="{{ config("locales.supported.$locale.dir") }}" aria-label="{{ $f['value'] }}" class="admin-field w-full md:min-w-80">
                    </x-admin.cell>
                </x-admin.row>
            @endforeach
        @endforeach
    </x-admin.table>
    @if($rows->isNotEmpty())
        <div class="mt-4"><x-ui.btn type="submit" variant="primary">ذخیرۀ ترجمه‌ها</x-ui.btn></div>
    @endif
</form>
@endsection
