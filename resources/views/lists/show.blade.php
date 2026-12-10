@extends('layouts.app')

@section('title', $project->title . ' | ' . __('فهرست‌های پژوهشگران | فهارس'))
@if($byLink)
    @section('robots', 'noindex, nofollow')
@endif
@section('meta_description', \Illuminate\Support\Str::limit($project->description ?: __('فهرستی از نسخه‌ها، آثار و منابع، گردآوردۀ :name در فهارس', ['name' => $project->public_name ?: __('یکی از پژوهشگران')]), 160))

@section('content')
{{-- A desk project as others see it (step 14.575): read only, in its owner's order; notes only where the owner lets
     them be shown, statuses never. Opened from /lists when published, or by its read-only link. --}}
@php
    use App\Support\Num;
@endphp
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6" data-shared-project>
    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        @unless($byLink)
            <span aria-hidden="true">/</span>
            <a href="{{ route('lists.index') }}" class="hover:text-cinnabar">{{ __('فهرست‌های پژوهشگران') }}</a>
        @endunless
    </nav>

    <header class="bg-surface p-6 rounded-sm border border-line shadow-sm space-y-3">
        <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink leading-relaxed">{{ $project->title }}</h1>
        <p class="text-xs text-muted">
            @if($project->public_name && ! $byLink){!! __('گردآوردۀ :name', ['name' => '<b class="text-ink">' . e($project->public_name) . '</b>']) !!} · @endif
            {{ trans_choice(':count مورد', count($rows), ['count' => Num::num(count($rows))]) }}
            @if($project->isPublic() && ! $byLink) · {{ \App\Support\LocalDate::format($project->published_at, 'long') }}@endif
        </p>
        @if($project->description)<p class="text-sm text-muted whitespace-pre-line leading-relaxed">{{ $project->description }}</p>@endif
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 pt-2 border-t border-line text-xs">
            <span class="text-muted">{{ __('فهرست منابع:') }}</span>
            <a href="{{ $bibliography('txt') }}" class="text-cinnabar hover:underline" rel="nofollow">{{ __('متن') }}</a>
            <a href="{{ $bibliography('bib') }}" class="text-cinnabar hover:underline" rel="nofollow">BibTeX</a>
            <a href="{{ $bibliography('ris') }}" class="text-cinnabar hover:underline" rel="nofollow">RIS</a>
            <a href="{{ $bibliography('json') }}" class="text-cinnabar hover:underline" rel="nofollow">CSL-JSON</a>
            @if($mine)<a href="{{ route('desk.projects.show', $project) }}" class="ms-auto text-muted hover:text-cinnabar">{{ __('ویرایش در میز کار ←') }}</a>@endif
        </div>
    </header>

    <ol class="space-y-2">
        @forelse($rows as $i => $r)
            <li class="flex items-stretch gap-3 bg-surface rounded-sm border border-line shadow-sm" data-shared-row>
                <span class="flex items-center px-3 border-e border-line text-[11px] text-muted">{{ Num::num($i + 1) }}</span>
                <div class="min-w-0 flex-1 py-3 pe-3 space-y-1">
                    @if($r['kind'] !== 'note')
                        <p class="text-[11px] font-bold text-cinnabar">{{ $r['type'] }}</p>
                        @if($r['url'])
                            <a href="{{ $r['url'] }}" class="block font-naskh text-lg font-bold text-ink hover:text-cinnabar leading-relaxed">{{ $r['title'] }}</a>
                        @else
                            <p class="font-naskh text-lg font-bold text-muted">{{ $r['title'] }}</p>
                        @endif
                        @if($r['sub'])<p class="text-sm text-muted">{{ $r['sub'] }}</p>@endif
                    @else
                        <p class="text-[11px] font-bold text-cinnabar">{{ __('یادداشت') }}</p>
                        @if($r['note']['title'])<h2 class="font-bold text-ink">{{ $r['note']['title'] }}</h2>@endif
                        @foreach(array_filter($r['note']['links'], fn ($l) => $l['quote']) as $l)
                            <blockquote class="border-s-2 border-gold ps-2 text-xs font-lotus leading-6 text-ink">«{{ \Illuminate\Support\Str::limit($l['quote'], 220) }}»</blockquote>
                        @endforeach
                        <div class="text-sm text-ink leading-loose break-words">{!! $r['note']['html'] !!}</div>
                    @endif
                </div>
            </li>
        @empty
            <li class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">{{ __('این فهرست هنوز خالی است.') }}</li>
        @endforelse
    </ol>
</div>
@endsection
