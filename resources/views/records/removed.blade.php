{{-- The former address of a record deleted as redundant (see RecordRemover); served with status 410 --}}
@extends('layouts.app')

@section('title', __(__('رکورد حذف شده است | فهارس')))
@section('meta_description', __(__('این رکورد پس از بررسی هیئت علمی فهارس زائد شناخته و حذف شده است.')))

@section('content')
<div class="max-w-2xl mx-auto px-4 sm:px-6 py-16">
    <div class="bg-surface rounded-3xl p-8 border border-line shadow-md space-y-4 text-center">
        <h1 class="text-xl font-black text-ink">{{ __('این :label حذف شده است', ['label' => $label]) }}</h1>
        <p class="text-sm text-ink/80 leading-loose">
            {{ __('رکورد «:title» پس از بررسی هیئت علمی فهارس زائد شناخته شد و از پایگاه داده حذف شده است؛', ['title' => $title]) }}
            {{ __('برای نمونه، توضیح یا سرعنوانی بوده که هنگام استخراج از فهرست، به‌اشتباه :label ثبت شده بود.', ['label' => $label]) }}
        </p>
        <a href="{{ route('home') }}" class="inline-block px-5 py-2.5 rounded-xl bg-cinnabar hover:opacity-90 text-on-cinnabar text-sm font-bold">{{ __('بازگشت به صفحۀ اصلی') }}</a>
    </div>
</div>
@endsection
