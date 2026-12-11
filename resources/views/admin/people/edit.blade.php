@extends('layouts.admin')

@php $fa = fn ($v) => \App\Support\Fa::digits($v); @endphp

@section('title', 'ویرایش ' . $person->name)
@section('page_title', $person->name)
@section('breadcrumb')
    <a href="{{ route('admin.people.index') }}" class="hover:text-cinnabar">اشخاص</a>
    <span>/</span>
    <span>ویرایش #{{ $fa($person->id) }}</span>
@endsection
@section('page_actions')
    @can('structure.direct')
        <x-ui.btn :href="route('admin.structure.show', ['person', $person->id])" size="sm" title="تفکیک، حذف رکورد زائد یا نام دیگر، با پیش‌نمایش">ابزارهای ساختاری</x-ui.btn>
    @endcan
    @can('people.merge')
        <x-ui.btn :href="route('admin.people.merge', ['source_id' => $person->id])" size="sm" title="ادغام این شخص در شخص دیگر">ادغام با شخص دیگر</x-ui.btn>
    @endcan
    <x-ui.btn :href="route('people.show', $person)" target="_blank" size="sm">صفحه در سایت ↗</x-ui.btn>
@endsection

@section('content')
<x-ui.card class="max-w-3xl space-y-5 text-[13px]">
    <ul class="flex flex-wrap gap-x-6 gap-y-1 text-muted">
        <li>آثار: <b class="text-ink tabular-nums">{{ \App\Support\Fa::num($person->works_count) }}</b></li>
        <li>نسخه‌های کتابت: <b class="text-ink tabular-nums">{{ \App\Support\Fa::num($person->manuscripts_count) }}</b></li>
    </ul>

    <form action="{{ route('admin.people.update', $person) }}" method="POST" class="space-y-5">
        @csrf
        @method('PUT')

        <x-admin.field label="نام کامل و شهرت معیار" for="name" error="name">
            <input type="text" name="name" id="name" value="{{ old('name', $person->name) }}" required class="admin-field w-full font-bold">
        </x-admin.field>

        <x-admin.field label="نام به عربی (برای صفحه‌های عربی و جست‌وجو)" for="name_ar" error="name_ar">
            <input type="text" name="name_ar" id="name_ar" value="{{ old('name_ar', $person->name_ar) }}" lang="ar" class="admin-field w-full">
            <span class="block text-xs text-muted mt-1">
                @if ($person->name_ar_source === \App\Models\Person::NAME_MANUAL) دستی نوشته شده است و پیش‌نویس خودکار جای آن را نمی‌گیرد.
                @elseif ($person->name_ar) پیش‌نویس خودکار ({{ $person->name_ar_source === \App\Models\Person::NAME_MODEL ? 'مدل زبانی' : 'قاعده' }}) است؛ با هر تغییر شما دستی می‌شود.
                @else هنوز نام عربی ندارد؛ در صفحۀ عربی نام فارسی نشان داده می‌شود.
                @endif
            </span>
        </x-admin.field>

        <x-admin.field label="نام‌های دیگر به عربی (هر سطر: نام فارسی = نام عربی)" for="aliases_ar" error="aliases_ar">
            <textarea name="aliases_ar" id="aliases_ar" rows="3" class="admin-field w-full leading-7">{{ old('aliases_ar', implode("\n", array_map(fn ($fa, $ar) => $fa . ' = ' . $ar, array_keys((array) $person->aliases_ar), array_values((array) $person->aliases_ar)))) }}</textarea>
        </x-admin.field>

        <x-admin.field label="نویسه‌گردانی لاتین" for="transliteration">
            <input type="text" name="transliteration" id="transliteration" value="{{ old('transliteration', $person->transliteration) }}" dir="ltr" class="admin-field w-full text-left">
        </x-admin.field>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <x-admin.field label="نام‌های دیگر (شهرت، لقب، کنیه؛ هر نام در یک سطر؛ آوانگاری پس از «|»: «مجنون مشهدی | majnūn-e mašhadī»)" for="aliases">
                <textarea name="aliases" id="aliases" rows="4" class="admin-field w-full leading-7">{{ old('aliases', implode("\n", array_map(fn ($a) => $a['name'] . ($a['transliteration'] ? ' | ' . $a['transliteration'] : ''), $person->aliasItems()))) }}</textarea>
            </x-admin.field>
            <x-admin.field label="صورت‌های نادرست (فقط برای جست‌وجو؛ هر نام در یک سطر)" for="wrong_names">
                <textarea name="wrong_names" id="wrong_names" rows="4" class="admin-field w-full leading-7">{{ old('wrong_names', implode("\n", (array) ($person->wrong_names ?? []))) }}</textarea>
                <span class="block text-xs text-muted mt-1">در صفحۀ شخص فقط در یک سطر کم‌رنگ «در برخی منابع به صورت … آمده است» می‌آیند. برای عوض کردن نوع یک نام، آن را از یک کادر به دیگری ببرید.</span>
            </x-admin.field>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
            <x-admin.field label="ولادت (قمری)" for="birth_year_hijri">
                <input type="number" name="birth_year_hijri" id="birth_year_hijri" value="{{ old('birth_year_hijri', $person->birth_year_hijri) }}" class="admin-field w-full tabular-nums">
            </x-admin.field>
            <x-admin.field label="درگذشت (قمری)" for="death_year_hijri">
                <input type="number" name="death_year_hijri" id="death_year_hijri" value="{{ old('death_year_hijri', $person->death_year_hijri) }}" class="admin-field w-full tabular-nums">
            </x-admin.field>
            <x-admin.field label="قرن (قمری)" for="century_hijri">
                <input type="number" name="century_hijri" id="century_hijri" min="1" max="15" value="{{ old('century_hijri', $person->century_hijri) }}" class="admin-field w-full tabular-nums">
            </x-admin.field>
            <x-admin.field label="نخستین سدۀ زندگی" for="century_from">
                <input type="number" name="century_from" id="century_from" min="1" max="15" value="{{ old('century_from', $person->century_from) }}" class="admin-field w-full tabular-nums"
                       title="برای کسی که در دو سده زیسته و سال ولادتش دانسته نیست. با سال ولادت، از همان به دست می‌آید.">
            </x-admin.field>
            <x-admin.field label="درگذشت (میلادی)" for="death_year_gregorian">
                <input type="number" name="death_year_gregorian" id="death_year_gregorian" value="{{ old('death_year_gregorian', $person->death_year_gregorian) }}" class="admin-field w-full tabular-nums">
            </x-admin.field>
        </div>

        {{-- The roles follow the person's works and copies (step 14.153); they are not set by hand --}}
        <p class="flex flex-wrap items-center gap-2 text-sm text-muted">
            <span>نقش:</span>
            @if($person->is_author)<x-ui.chip>مؤلف ({{ \App\Support\Fa::num($person->works_count) }} اثر)</x-ui.chip>@endif
            @if($person->is_scribe)<x-ui.chip>کاتب ({{ \App\Support\Fa::num($person->manuscripts_count) }} نسخه)</x-ui.chip>@endif
            @unless($person->is_author || $person->is_scribe)<span>بی اثر و بی نسخه</span>@endunless
            <span class="text-xs">از روی آثار و نسخه‌های شخص تعیین می‌شود.</span>
        </p>

        <x-admin.field label="زیست‌نامه و یادداشت‌های پژوهشی" for="bio_notes">
            <textarea name="bio_notes" id="bio_notes" rows="5" class="admin-field w-full leading-7">{{ old('bio_notes', $person->bio_notes) }}</textarea>
        </x-admin.field>

        <x-admin.form-actions :cancel="route('admin.people.index')" />
    </form>
</x-ui.card>
@endsection
