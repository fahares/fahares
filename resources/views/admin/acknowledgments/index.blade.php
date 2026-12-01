@extends('layouts.admin')

@section('title', 'سپاس‌گزاری')
@section('page_title', 'سپاس‌گزاری')
@section('page_actions')
    <x-ui.btn :href="route('admin.pages.edit', $page)" size="sm">ویرایش متن آغاز صفحه</x-ui.btn>
    <x-ui.btn :href="route('thanks')" target="_blank" size="sm">دیدن در سایت ↗</x-ui.btn>
@endsection

@php
    $box = 'bg-surface border border-line';
    $btn = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-sm text-xs font-semibold border border-line-strong bg-surface text-ink hover:border-cinnabar hover:text-cinnabar transition cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed';
@endphp

@section('content')
<div class="space-y-6 text-[13px]">

    <p class="text-muted max-w-3xl leading-7">کسانی که در صفحۀ سپاس‌گزاری از ایشان یاد می‌شود. هر نام تا وقتی «نمایش در سایت» تیک نخورده پنهان می‌ماند؛ نام کسی را بی اجازۀ خودش نمایش ندهید. تازه‌ها بالای دستۀ خود می‌نشینند و ترتیب را با ↑ و ↓ می‌شود عوض کرد. هر تغییر در لاگ ممیزی ثبت می‌شود.</p>

    @if($errors->any())
        <x-admin.notice tone="error" class="space-y-1">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </x-admin.notice>
    @endif

    <section id="new" class="{{ $box }} p-4 sm:p-5 scroll-mt-24">
        <details {{ $groups->isEmpty() || $errors->any() ? 'open' : '' }}>
            <summary class="cursor-pointer font-bold text-cinnabar">+ افزودن نام</summary>
            <div class="mt-4">
                @include('admin.acknowledgments.partials.form', ['item' => null])
            </div>
        </details>
    </section>

    @foreach(\App\Models\Acknowledgment::CATEGORIES as $category => $categoryLabel)
        @php $list = $groups->get($category, collect()); @endphp
        @continue($list->isEmpty())
        <section id="{{ $category }}" class="{{ $box }} p-4 sm:p-5 space-y-4 scroll-mt-24">
            <h2 class="rubric text-lg">{{ $categoryLabel }}</h2>

            @foreach($list as $item)
                <div class="border-t border-line pt-4 space-y-3 {{ $item->is_visible ? '' : 'opacity-70' }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="font-bold text-ink">{{ $item->name }}</p>
                        @unless($item->is_visible)
                            <span class="text-xs px-2 py-0.5 rounded-sm bg-amber-100 text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">پنهان</span>
                        @endunless
                        <div class="ms-auto flex gap-1.5">
                            <form action="{{ route('admin.acknowledgments.move', $item) }}" method="POST">@csrf<input type="hidden" name="direction" value="up"><button class="{{ $btn }}" title="بالاتر" {{ $loop->first ? 'disabled' : '' }}>↑</button></form>
                            <form action="{{ route('admin.acknowledgments.move', $item) }}" method="POST">@csrf<input type="hidden" name="direction" value="down"><button class="{{ $btn }}" title="پایین‌تر" {{ $loop->last ? 'disabled' : '' }}>↓</button></form>
                            <form action="{{ route('admin.acknowledgments.destroy', $item) }}" method="POST" onsubmit="return confirm(@js('«' . $item->name . '» حذف شود؟'))">@csrf @method('DELETE')<button class="{{ $btn }}">حذف</button></form>
                        </div>
                    </div>
                    <details>
                        <summary class="cursor-pointer text-xs text-cinnabar">ویرایش</summary>
                        <div class="mt-3">
                            @include('admin.acknowledgments.partials.form', ['item' => $item])
                        </div>
                    </details>
                </div>
            @endforeach
        </section>
    @endforeach
</div>
@endsection
