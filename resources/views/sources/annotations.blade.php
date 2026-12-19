@extends('layouts.app')

@use('App\Support\Num')
@php
    $name = $source->shown_name;
    $title = __('تعلیق‌ها و اصلاح‌های خوانندگان بر :source', ['source' => $name]);
    $researcher = null;
    $place = null;
@endphp

@section('title', $title . ' | ' . __('فهارس'))
@section('meta_description', __('تعلیق‌ها و اصلاح‌هایی که خوانندگان بر متن :source نوشته‌اند، به ترتیب جلد و صفحه.', ['source' => $source->shown_title]))

@section('content')
{{-- The readers' notes and corrections on one source's text, in the order of its pages (backlog item 205, step 14.758) --}}
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6" data-source-annotations>
    <nav class="flex flex-wrap items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.index') }}" class="hover:text-cinnabar">{{ __('منابع و مراجع') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('sources.show', $source->code) }}" class="hover:text-cinnabar">{{ $name }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold">{{ __('تعلیق‌ها') }}</span>
    </nav>

    <x-ui.card framed class="space-y-2 sm:p-8">
        <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink leading-relaxed">{{ $title }}</h1>
        <p class="m-0 text-xs sm:text-sm text-muted leading-6" data-source-annotations-counts>
            @include('sources.annotations-count')
        </p>
        <p class="m-0 text-xs text-muted leading-6">
            {{ __('هر خواننده‌ای که در فهارس حساب دارد می‌تواند در صفحۀ متن منبع تکه‌ای را برگزیند و بر آن تعلیق بنویسد یا غلط آن را اصلاح کند.') }}
            <a href="{{ route('contributions.index', ['kind' => \App\Suggestions\TextContributions::KIND]) }}" class="text-cinnabar hover:underline whitespace-nowrap">{{ __(config('contributions.title')) }} ←</a>
        </p>
    </x-ui.card>

    <div class="space-y-3">
        @foreach($items as $item)
            @php $c = $item['contributor']; @endphp
            @if($place !== [$item['vol'], $item['pg']])
                @php $place = [$item['vol'], $item['pg']]; @endphp
                <h2 class="rubric text-base pt-2" data-annotations-page>{{ Num::digits(__('ج :volume، ص :page', ['volume' => $item['vol'], 'page' => $item['pg']])) }}</h2>
            @endif
            @include('contributions.text-item')
        @endforeach
    </div>

    {{ $items->links() }}
</div>
@endsection
