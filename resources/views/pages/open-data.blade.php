{{-- «دادۀ باز فهارس» (backlog item 203, step 14.700): where the open-data releases are, what they hold and how to
     cite them. The release, its DOI, counts and files come from config/open-data.php. --}}
@extends('layouts.app')
@use('App\Support\Num')
@use('App\Support\LocalDate')

@section('title', __('دادۀ باز فهارس') . ' | ' . __('فهارس'))
@section('meta_description', __('همۀ دادۀ قابل انتشار فهارس، یکجا و رایگان، در قالب‌های CSV، اکسل، JSON Lines و SQLite، با پروانۀ CC BY 4.0.'))

@section('content')
@php
    $od = config('open-data');
    $doiUrl = 'https://doi.org/' . $od['doi'];
    $releaseUrl = $od['releases'] . '/tag/' . $od['release'];
    $released = \Illuminate\Support\Carbon::parse($od['released_at']);
    $formats = [
        'csv' => ['CSV', __('یک پرونده برای هر جدول، با UTF-8؛ در اکسل، LibreOffice و هر زبان برنامه‌نویسی باز می‌شود.')],
        'xlsx' => [__('اکسل (XLSX)'), __('یک پرونده برای هر جدول، راست‌به‌چپ؛ جدول‌های بیش از یک میلیون ردیف در چند برگه آمده‌اند.')],
        'jsonl' => ['JSON Lines', __('هر ردیف یک شیء JSON در یک سطر؛ برای برنامه‌نویسی.')],
        'parquet' => ['Parquet', __('یک پرونده برای هر جدول، فشرده و با نوع هر ستون؛ برای pandas، R و DuckDB.')],
        'sqlite' => ['SQLite', __('همۀ جدول‌ها در یک پایگاه، با نمایه روی شناسه‌ها؛ برای پرس‌وجو با SQL.')],
    ];
@endphp
<article class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-8" data-open-data>

    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold truncate">{{ __('دادۀ باز فهارس') }}</span>
    </nav>

    <header class="text-center space-y-3">
        <h1 class="font-naskh text-[26px] sm:text-[36px] font-bold leading-[1.6] text-ink">{{ __('دادۀ باز فهارس') }}</h1>
        <p class="text-muted leading-8 max-w-2xl mx-auto">{{ __('همۀ دادۀ قابل انتشار فهارس، یکجا و رایگان، برای پژوهش و هر استفادۀ دیگر. هر ماه انتشاری تازه بیرون می‌آید و در Zenodo بایگانی می‌شود.') }}</p>
    </header>

    <div class="jadval" aria-hidden="true"></div>

    <section class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-center">
        <div class="p-3 bg-surface border border-line rounded-sm">
            <div class="text-xl font-bold text-ink">{{ Num::num($od['counts']['manuscripts']) }}</div>
            <div class="text-xs text-muted">{{ __('نسخه‌ها') }}</div>
        </div>
        <div class="p-3 bg-surface border border-line rounded-sm">
            <div class="text-xl font-bold text-ink">{{ Num::num($od['counts']['works']) }}</div>
            <div class="text-xs text-muted">{{ __('آثار') }}</div>
        </div>
        <div class="p-3 bg-surface border border-line rounded-sm">
            <div class="text-xl font-bold text-ink">{{ Num::num($od['counts']['people']) }}</div>
            <div class="text-xs text-muted">{{ __('اشخاص') }}</div>
        </div>
        <div class="p-3 bg-surface border border-line rounded-sm">
            <div class="text-xl font-bold text-ink">{{ Num::num($od['counts']['tables']) }}</div>
            <div class="text-xs text-muted">{{ __('جدول‌ها') }}</div>
        </div>
        <p class="col-span-2 sm:col-span-4 m-0 text-xs text-muted">{{ trans_choice(':count ردیف در همۀ جدول‌ها', $od['counts']['rows'], ['count' => Num::num($od['counts']['rows'])]) }}</p>
    </section>

    <section class="space-y-4">
        <h2 class="font-naskh text-xl font-bold text-ink">{{ __('دریافت') }}</h2>
        <p class="text-sm text-muted leading-7">{!! __('تازه‌ترین انتشار: :release، ساخته‌شده در :date.', ['release' => '<b class="text-ink" dir="ltr">' . e(Num::digits($od['release'])) . '</b>', 'date' => e(LocalDate::format($released, 'long'))]) !!}</p>
        <div class="flex flex-wrap gap-3">
            <a href="{{ $releaseUrl }}" target="_blank" rel="noopener" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-cinnabar hover:opacity-90 text-on-cinnabar font-bold text-sm" data-open-data-release data-download="github">{{ __('دریافت از گیت‌هاب') }}</a>
            <a href="{{ $doiUrl }}" data-download="zenodo" target="_blank" rel="noopener" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-line hover:border-cinnabar text-ink font-bold text-sm">{{ __('رکورد در Zenodo') }}</a>
            <a href="{{ $od['repository'] }}" target="_blank" rel="noopener" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-line hover:border-cinnabar text-ink font-bold text-sm">{{ __('مخزن: راهنما، شرح ستون‌ها و نمونه') }}</a>
        </div>
        <ul class="p-0 list-none divide-y divide-line border border-line rounded-sm bg-surface">
            @foreach($od['files'] as $key => [$file, $bytes])
                <li class="p-3 flex flex-wrap items-baseline gap-x-3 gap-y-1">
                    <b class="text-ink">{{ $formats[$key][0] }}</b>
                    <span class="text-xs text-muted">{{ __(':size مگابایت', ['size' => Num::num((int) round($bytes / 1048576))]) }}</span>
                    <span class="text-xs text-muted basis-full">{{ $formats[$key][1] }}</span>
                    <a href="{{ $od['releases'] }}/download/{{ $od['release'] }}/{{ $file }}" data-download="{{ $key }}" class="text-xs text-cinnabar hover:underline" dir="ltr">{{ $file }}</a>
                </li>
            @endforeach
        </ul>
        <p class="text-xs text-muted leading-6">{{ __('هر بسته راهنما، شرح همۀ ستون‌ها (datapackage.json) و متن استناد را هم دارد. شمار ردیف‌ها و هش هر پرونده در manifest.json و SHA256SUMS همان انتشار آمده است.') }}</p>
    </section>

    <section class="space-y-3">
        <h2 class="font-naskh text-xl font-bold text-ink">{{ __('چه چیزی در آن هست') }}</h2>
        <ul class="list-disc ps-5 space-y-1.5 text-sm leading-7">
            <li>{{ __('نسخه‌ها، آثار، اشخاص، کتابخانه‌ها و مجموعه‌ها، موضوع‌ها، زبان‌ها و خط‌ها، با پیوندهای میان آن‌ها: پدیدآور، کاتب، شارح، شرح و حاشیه و ترجمه.') }}</li>
            <li>{{ __('منابع (فهرست‌ها و کتاب‌شناسی‌ها) و جلدهای آن‌ها، فهرست‌نگاران، و نشانی هر نسخه و اثر در منابع با جلد و صفحه.') }}</li>
            <li>{{ __('نشانی صفحۀ هر رکورد در فهارس، تا هر ردیف به صفحه‌اش در سایت برسد.') }}</li>
            <li>{{ __('دورۀ زندگی اشخاص، یادداشت‌های نسخه‌ها، و تاریخ‌هایی که فهارس تخمین زده است؛ تخمین‌ها در جدولی جدا و با همین نام آمده‌اند.') }}</li>
            <li>{{ __('نام عربی اشخاص، با منشأ هر نام: قاعده، مدل زبانی یا ویرایش دستی.') }}</li>
        </ul>
        <h2 class="font-naskh text-xl font-bold text-ink pt-2">{{ __('چه چیزی در آن نیست') }}</h2>
        <ul class="list-disc ps-5 space-y-1.5 text-sm leading-7">
            <li>{{ __('متن منابع و تصویر برگه‌ها.') }}</li>
            <li>{{ __('ترجمه‌های ماشینی.') }}</li>
            <li>{{ __('اطلاعات حساب‌های کاربران و پیشنهادهایی که هنوز داوری نشده‌اند.') }}</li>
        </ul>
        <p class="text-sm text-muted leading-7">{!! __('برای فهرستی کوچک، مثلاً نسخه‌های یک کتابخانه، خروجی اکسل همان :link کافی است.', ['link' => '<a href="' . e(route('search', ['type' => 'manuscripts'])) . '" class="text-cinnabar hover:underline">' . e(__('جست‌وجو')) . '</a>']) !!}</p>
    </section>

    <section class="space-y-3">
        <h2 class="font-naskh text-xl font-bold text-ink">{{ __('شرط استفاده و شیوۀ استناد') }}</h2>
        <p class="text-sm leading-7">{!! __('این داده با پروانۀ :license منتشر می‌شود. در هر استفاده سه چیز را بیاورید: نام فهارس، نسخۀ انتشار یا DOI آن، و پیوند به فهارس.', ['license' => '<a href="https://creativecommons.org/licenses/by/4.0/" target="_blank" rel="noopener" class="text-cinnabar hover:underline" dir="ltr">CC BY 4.0</a>']) !!}</p>
        <blockquote class="m-0 p-4 bg-surface border-s-4 border-cinnabar text-sm leading-7" data-open-data-citation>
            {!! __('فهارس: پایگاه نسخه‌های خطی جهان اسلام، دادۀ باز، انتشار :release.', ['release' => '<span dir="ltr">' . e(Num::digits($od['release'])) . '</span>']) !!}
            <span class="block text-end" dir="ltr">https://doi.org/{{ $od['doi'] }}</span>
            <span class="block text-end" dir="ltr">https://fahares.net</span>
        </blockquote>
        <p class="text-xs text-muted leading-6">{!! __('DOI بالا به تازه‌ترین انتشار می‌رسد. هر انتشار DOI خودش را هم دارد؛ DOI انتشار :release این است: :doi.', ['release' => '<span dir="ltr">' . e(Num::digits($od['release'])) . '</span>', 'doi' => '<a href="https://doi.org/' . e($od['release_doi']) . '" class="text-cinnabar hover:underline" dir="ltr">' . e($od['release_doi']) . '</a>']) !!}</p>
    </section>
</article>
<x-seo.json-ld :data="\App\Support\Seo::datasetSchema()" />
@endsection
