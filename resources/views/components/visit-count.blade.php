@props(['type', 'id'])
{{-- The record's views so far, for those who see the visit stats (backlog item 103) --}}
@can('visits.stats')
    <a href="{{ route('admin.visit-stats.index', ['page' => "$type|$id"]) }}" class="text-muted hover:text-cinnabar" title="{{ __('بازدید این صفحه از آغاز آمار بازدید') }}">{{ __(':n بازدید', ['n' => \App\Support\Num::num(\App\Support\PageViews::total($type, (string) $id))]) }}</a>
    <span class="text-line-strong">·</span>
@endcan
