@extends('layouts.app')

@section('title', __(__('فهرست‌های پژوهشگران | فهارس')))
@section('meta_description', __(__('فهرست‌هایی از نسخه‌ها، آثار و منابع که پژوهشگران در میز کار فهارس گرد آورده و منتشر کرده‌اند')))

@section('content')
{{-- The desk projects their owners published (step 14.575), the latest first. --}}
@php
    use App\Support\Num;
@endphp
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6" data-lists>
    <header class="space-y-1">
        <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink">{{ __('فهرست‌های پژوهشگران') }}</h1>
        <p class="text-xs text-muted">{{ __('فهرست‌هایی از نسخه‌ها، آثار و منابع که پژوهشگران در «میز کار» خود گرد آورده و منتشر کرده‌اند. هر پروژۀ میز کار را می‌توان از صفحۀ خودش منتشر کرد.') }}</p>
    </header>
    @if($lists->isNotEmpty())
        <ul class="bg-surface rounded-sm border border-line divide-y divide-line">
            @foreach($lists as $list)
                <li class="px-4 py-3 space-y-0.5" data-list="{{ $list->id }}">
                    <a href="{{ route('lists.show', $list) }}" class="block font-naskh text-lg font-bold text-ink hover:text-cinnabar leading-relaxed">{{ $list->title }}</a>
                    <p class="text-xs text-muted">
                        {{ $list->public_name }} · {{ trans_choice(':count مورد', $list->share_notes ? $list->items_count : $list->bookmarks_count, ['count' => Num::num($list->share_notes ? $list->items_count : $list->bookmarks_count)]) }} · {{ \App\Support\LocalDate::format($list->published_at, 'long') }}
                    </p>
                    @if($list->description)<p class="text-sm text-muted line-clamp-2">{{ $list->description }}</p>@endif
                </li>
            @endforeach
        </ul>
        {{ $lists->links() }}
    @else
        <p class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">{{ __('هنوز فهرستی منتشر نشده است.') }}</p>
    @endif
</div>
@endsection
