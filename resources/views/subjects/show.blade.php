@extends('layouts.app')

@section('title', __('موضوع :name | آثار و نسخه‌های خطی فهارس', ['name' => $subject->tr('name')]))
@section('meta_description', __('شناسنامه و فهرست کامل آثار و نسخه‌های خطی کهن در موضوع :name مشتمل بر :count اثر شناسایی‌شده.', ['name' => $subject->tr('name'), 'count' => \App\Support\Num::num($subject->works_count)]))

@section('content')
@php use App\Support\Num; @endphp
<div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('subjects.index') }}" class="hover:text-cinnabar">{{ __('موضوعات') }}</a>
        @if($subject->parent)
            <span aria-hidden="true">/</span>
            <a href="{{ route('subjects.show', $subject->parent) }}" class="hover:text-cinnabar">{{ $subject->parent->tr('name') }}</a>
        @endif
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold">{{ $subject->tr('name') }}</span>
    </nav>

    <header class="text-center grid justify-items-center gap-2 pb-6">
        <p class="text-xs font-bold text-cinnabar">
            @if($subject->parent)
                {!! __('زیرشاخۀ :parent', ['parent' => '<a href="' . e(route('subjects.show', $subject->parent)) . '" class="underline decoration-cinnabar/40 hover:decoration-cinnabar">' . e($subject->parent->tr('name')) . '</a>']) !!}
            @else
                {{ __('ردۀ اصلی') }}
            @endif
        </p>
        {{-- the edit mode's ✎ of the name (backlog item 67, phase 3), and the suggestion's (step 14.689) --}}
        <h1 class="font-naskh text-[28px] sm:text-[40px] font-bold leading-[1.6] text-ink">
            <x-suggest.centered name="name">{{ $subject->tr('name') }} <x-edit.pencil :editor="\App\Support\EditMode::editor('subject', $subject, ['name'])" /></x-suggest.centered>
        </h1>
        <p class="text-sm text-muted">
            {!! trans_choice(':count اثر', $subject->works_count, ['count' => '<span class="text-ink font-semibold tabular-nums">' . Num::num($subject->works_count) . '</span>']) !!}
            · {!! trans_choice(':count نسخه', $totalManuscripts, ['count' => '<span class="text-ink font-semibold tabular-nums">' . Num::num($totalManuscripts) . '</span>']) !!}
            @if($hasChildren) · {{ trans_choice(':count زیرشاخه', $subject->children->count(), ['count' => Num::num($subject->children->count())]) }} @endif
        </p>
        {{-- the subject's description, written in the panel or in the edit mode (step 14.462); a suggestion takes it too,
             and with none the line shows in the suggestion mode (step 14.689) --}}
        @php
            $descriptionEditor = \App\Support\EditMode::editor('subject', $subject, ['description']);
        @endphp
        <p class="suggest-row max-w-3xl mt-1 text-sm leading-loose whitespace-pre-line {{ $subject->description ? 'text-ink' : 'text-muted' }}" @unless($subject->description) x-show="$store.edit.on || $store.suggest.on" x-cloak @endunless data-edit-block data-subject-description>{{ $subject->description ? Num::digits($subject->description) : __('توضیحی ثبت نشده است.') }} <x-edit.pencil :editor="$descriptionEditor" /> <x-suggest.field name="description" /></p>
        @if($topLanguages->isNotEmpty())
            <div class="flex flex-wrap justify-center gap-1.5 mt-1">
                @foreach($topLanguages as $lang)
                    <x-ui.chip>{{ $lang->name }} <span class="text-muted tabular-nums">{{ Num::num($lang->count) }}</span></x-ui.chip>
                @endforeach
            </div>
        @endif
    </header>

    <div class="jadval" aria-hidden="true"></div>

    {{-- the way into contributing on this page (step 14.689, backlog item 193) --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-suggest.toggle type="subject" />
        <span class="text-xs text-muted">{{ __('شناسۀ فهارس:') }} <span class="font-mono text-ink font-bold">#{{ $subject->id }}</span></span>
    </div>

    @if($hasChildren)
        <x-ui.section title="{{ __('زیرشاخه‌ها') }}" :count="$subject->children->count()">
            <ul class="grid sm:grid-cols-2 lg:grid-cols-3 gap-x-10 text-sm">
                @foreach($subject->children as $child)
                    <li>
                        <a href="{{ route('subjects.show', $child) }}" class="flex items-baseline gap-2 py-1.5 group">
                            <span class="text-ink group-hover:text-cinnabar transition">{{ $child->tr('name') }}</span>
                            <span class="leader" aria-hidden="true"></span>
                            <span class="text-xs text-muted tabular-nums">{{ Num::num($child->works_count) }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </x-ui.section>
    @endif

    <x-ui.section title="{{ __('آثار') }}" :count="$works->total()">
        <x-slot:actions>
            <x-list-stats.button param="subject" :id="$subject->id" />
            <x-ui.btn size="sm" :href="route('search', ['type' => 'works', 'subject_id' => $subject->id])">{{ __('جست‌وجوی پیشرفته در این موضوع') }}</x-ui.btn>
            {{-- the subject's works with its branches, as the search has them (backlog item 202) --}}
            <x-export-menu :params="['type' => 'works', 'subject_id' => $subject->id]" :total="$subject->works_count" :note="trans_choice(':count اثر نخست این موضوع و زیرشاخه‌هایش.', min(auth()->check() ? \App\Support\SearchExport::MEMBER_LIMIT : \App\Support\SearchExport::GUEST_LIMIT, $subject->works_count), ['count' => \App\Support\Num::num(min(auth()->check() ? \App\Support\SearchExport::MEMBER_LIMIT : \App\Support\SearchExport::GUEST_LIMIT, $subject->works_count))])" />
        </x-slot:actions>
        {{-- The copies of the subject's works and of its branches (backlog item 106) --}}
        <x-list-stats.summary param="subject" :id="$subject->id" />

        <form action="{{ route('subjects.show', $subject) }}" method="GET" class="flex flex-col lg:flex-row items-stretch lg:items-center gap-2 mb-4">
            @if($hasChildren)
                <div class="inline-flex border border-line-strong rounded-sm overflow-hidden text-xs shrink-0">
                    <button type="submit" name="scope" value="cumulative" class="px-3 py-2 transition cursor-pointer {{ $isCumulative ? 'bg-ink text-paper' : 'text-muted hover:text-ink' }}">{{ __('با زیرشاخه‌ها') }}</button>
                    <button type="submit" name="scope" value="direct" class="px-3 py-2 transition cursor-pointer border-s border-line-strong {{ ! $isCumulative ? 'bg-ink text-paper' : 'text-muted hover:text-ink' }}">{{ __('فقط همین موضوع') }}</button>
                </div>
            @else
                <input type="hidden" name="scope" value="direct">
            @endif
            <div class="flex-1 relative">
                <label for="subject-q" class="sr-only">{{ __('جست‌وجو در آثار این موضوع') }}</label>
                <input id="subject-q" type="text" name="q" value="{{ $search }}" placeholder="{{ __('عنوان یا پدیدآور') }}"
                    class="w-full ps-10 pe-4 py-2 bg-surface rounded-sm border border-line-strong text-sm text-ink placeholder:text-muted focus:border-cinnabar focus:ring-4 focus:ring-cinnabar/15 outline-none">
                <svg class="absolute start-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-muted pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <label for="subject-sort" class="sr-only">{{ __('ترتیب') }}</label>
                <select id="subject-sort" name="sort" onchange="this.form.submit()" class="px-3 py-2 bg-surface rounded-sm border border-line-strong text-sm text-ink">
                    <option value="copies" {{ $sort === 'copies' ? 'selected' : '' }}>{{ __('بیشترین نسخه') }}</option>
                    <option value="title" {{ $sort === 'title' ? 'selected' : '' }}>{{ __('عنوان (الفبایی)') }}</option>
                    <option value="date" {{ $sort === 'date' ? 'selected' : '' }}>{{ __('کهن‌ترین تألیف') }}</option>
                </select>
                <button type="submit" class="px-4 py-2 bg-cinnabar text-on-cinnabar font-semibold rounded-sm text-sm hover:opacity-90 transition cursor-pointer">{{ __('پالایش') }}</button>
                @if($search !== '' || $sort !== 'copies' || ($hasChildren && ! $isCumulative))
                    <a href="{{ route('subjects.show', $subject) }}" class="px-3 py-2 text-sm text-muted hover:text-cinnabar" title="{{ __('برداشتن پالایه‌ها') }}">✕</a>
                @endif
            </div>
        </form>

        @if($works->count() > 0)
            <ul class="divide-y divide-line border-y border-line">
                @foreach($works as $work)
                    <li class="py-3.5 space-y-1">
                        <div class="flex items-baseline gap-2">
                            <a href="{{ route('works.show', $work) }}" class="font-naskh text-lg font-bold text-ink hover:text-cinnabar transition leading-relaxed">{{ $work->primary_title }}</a>
                            <span class="leader hidden sm:block" aria-hidden="true"></span>
                            <span class="ms-auto sm:ms-0 text-xs text-muted tabular-nums whitespace-nowrap">{{ trans_choice(':count نسخه', $work->manuscripts_count, ['count' => Num::num($work->manuscripts_count)]) }}</span>
                        </div>
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[13px] text-ink/80">
                            @if($work->effective_author)
                                <span>{{ __('از') }} <a href="{{ route('people.show', $work->effective_author) }}" class="font-semibold text-ink hover:text-cinnabar">{{ $work->effective_author->tr('name') }}</a> <x-ui.life :person="$work->effective_author" /></span>
                            @elseif($work->effective_author_name)
                                <span>{{ __('از') }} <span class="font-semibold text-ink">{{ $work->effective_author_name }}</span></span>
                            @else
                                <span class="text-muted">{{ __('پدیدآور ناشناخته') }}</span>
                            @endif
                            @if($work->effective_composition_year)<span>{{ __('تألیف :year ق', ['year' => Num::digits($work->effective_composition_year)]) }}</span>@endif
                            @if($work->work_form)<span>{{ $work->work_form_label }}</span>@endif
                            @if($work->has_autograph)<x-ui.chip tone="good" class="!text-[11px] !py-0">{{ __('دستخط مؤلف') }}</x-ui.chip>@endif
                        </div>
                        @php $otherTags = $work->subjects->toBase()->where('id', '!=', $subject->id)->map(fn ($s) => $s->tr('name'))->merge($work->languages->map(fn ($l) => $l->tr('name'))); @endphp
                        @if($otherTags->isNotEmpty())
                            <div class="text-xs text-muted">{{ $otherTags->implode(' · ') }}</div>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if($works->hasPages())
                <div class="pt-4">{{ $works->links() }}</div>
            @endif
        @else
            <div class="py-10 text-center space-y-2">
                <p class="text-sm text-muted">{{ __('اثری با این مشخصات در این موضوع پیدا نشد.') }}</p>
                @if($search !== '')
                    <a href="{{ route('subjects.show', $subject) }}" class="text-sm text-cinnabar hover:underline">{{ __('برداشتن جست‌وجو') }}</a>
                @endif
            </div>
        @endif
    </x-ui.section>

    <!-- MENTIONS: al-Dhari'a's subject tags linked to it (step 13.145), a page at a time (backlog item 113) -->
    @php([$mentions, $mentionsPages] = \App\Support\SourceMentions::paginate($subject))
    <x-source.mentions id="mentions" :mentions="$mentions" :paginator="$mentionsPages" title="{{ __('یادکرد در الذریعة') }}"
        note="{{ __('این یادکردها برچسب‌های موضوع در متن الذریعة‌اند که ماشین به این موضوع پیوند داده است، و ممکن است خطا داشته باشند.') }}" />

    <!-- READINGS, RESEARCH NOTES, CONTRIBUTE and CORRECTION HISTORY, as on the other record pages (step 14.689) -->
    <x-suggest.readings />
    <x-suggest.notes type="subject" />
    <x-suggest.contribute type="subject" />
    <x-record-history :record="$subject" />

</div>

<!-- SUGGESTION DESK: per-field and general correction suggestions -->
<x-suggest.desk type="subject" :record="$subject" />
@endsection
