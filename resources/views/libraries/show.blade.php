@extends('layouts.app')

@section('title', __(':name | کتابخانه‌ها در فهارس', ['name' => $library->display_name]))
@section('meta_description', \App\Support\Seo::libraryDescription($library))
@if($library->logo_url)@section('og_image', $library->logo_url)@endif

@section('content')
@php use App\Support\Num; @endphp
<div x-data class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

    <!-- Breadcrumb -->
    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('libraries.index') }}" class="hover:text-cinnabar">{{ __('کتابخانه‌ها') }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold truncate">{{ $library->display_name }}</span>
    </nav>

    <!-- LIBRARY HEADER -->
    <header class="text-center grid justify-items-center gap-2 pb-6">
        @php $editLibrary = fn (array $columns, ?string $label = null) => \App\Support\EditMode::editor('library', $library, $columns, $label); @endphp
        {{-- the logo and the other names, in place in the edit mode (step 14.476) --}}
        <div data-edit-block class="inline-flex items-start gap-1.5 mb-2">
            <x-library-logo :library="$library" size="lg" />
            @unless($library->logo_url)<span class="text-xs text-muted" x-show="$store.edit.on" x-cloak>{{ __('نشان: ثبت نشده') }}</span>@endunless
            <x-edit.pencil :editor="$editLibrary(['logo', 'logo_on_dark'], __('نشان کتابخانه'))" />
        </div>
        <p class="text-xs font-bold text-cinnabar">{{ __('کتابخانه و مرکز نگهداری') }}</p>
        <h1 class="font-naskh text-[26px] sm:text-[38px] font-bold leading-[1.6] text-ink text-balance">
            <x-suggest.centered name="full_name">{{ $library->display_name }}</x-suggest.centered>
        </h1>
        <p class="text-sm text-ink">
            {{-- the city and the country, each with its own field (the city since step 14.689) --}}
            <x-suggest.centered name="city">{{ \App\Support\Vocab::term($library->city) ?? __('ایران') }}@if($library->country && $library->country !== 'ایران')، {{ \App\Support\Vocab::term($library->country) }}@endif <x-suggest.field name="country" x-show="$store.suggest.on" x-cloak title="{{ __('پیشنهاد اصلاح کشور') }}" aria-label="{{ __('پیشنهاد اصلاح کشور') }}" class="!border-line-strong !bg-surface !text-muted" /></x-suggest.centered>
        </p>
        <a href="#manuscripts" class="text-sm text-muted hover:text-cinnabar transition">
            {!! trans_choice(':count نسخۀ ثبت‌شده', $library->manuscripts_count, ['count' => '<span class="font-bold text-cinnabar tabular-nums">' . e(Num::num($library->manuscripts_count)) . '</span>']) !!}
        </a>
        @if($coverage ?? null)
            <p class="text-xs text-muted max-w-[60ch] leading-relaxed" data-library-firsthand>
                {!! __('شناسه‌های اصلی :count نسخه (:share٪ نسخه‌ها) با فهرست چاپی کتابخانه سنجیده و تأیید شده است.', ['count' => '<span class="font-bold text-ink tabular-nums">' . e(Num::num($coverage['complete'])) . '</span>', 'share' => e(Num::digits(str_replace('.', '٫', (string) $coverage['share'])))]) !!}
                <a href="{{ route('insights.topic', 'libraries') }}#firsthand" class="text-cinnabar hover:underline">{{ __('دربارۀ این رقم') }}</a>
            </p>
        @endif
        @php $namesEditor = $editLibrary(['name', 'aliases'], __('نام کوتاه و نام‌های دیگر')); @endphp
        {{-- the short name is corrected by the relation «نام این کتابخانه تغییر کرده», the other names by their field
             (step 14.689); with neither, the row shows in the suggestion and the edit mode --}}
        <div data-edit-block class="suggest-row flex flex-wrap justify-center items-center gap-1.5 mt-1" @unless($library->full_name || $library->aliases) x-show="$store.edit.on || $store.suggest.on" x-cloak @endunless data-library-names>
            @if($library->full_name)<x-ui.chip title="{{ __('نام کوتاه در فهرست‌ها') }}">{{ $library->short_name }}</x-ui.chip>@endif
            <x-suggest.relation relation="renamed" hint="{{ __('پیشنهاد اصلاح نام کتابخانه') }}" />
            @foreach($library->aliases ?? [] as $alias)
                <x-ui.chip title="{{ __('نام دیگر') }}">{{ $alias }}</x-ui.chip>
            @endforeach
            @unless($library->aliases)<span class="text-xs text-muted" x-show="$store.edit.on || $store.suggest.on" x-cloak>{{ __('نام دیگری ثبت نشده') }}</span>@endunless
            <x-suggest.field name="aliases" title="{{ __('پیشنهاد اصلاح نام‌های دیگر') }}" aria-label="{{ __('پیشنهاد اصلاح نام‌های دیگر') }}" />
            <x-edit.pencil :editor="$namesEditor" />
        </div>
        {{-- the website and the portal of digital copies (step 14.482, backlog items 180 and 7) --}}
        <x-external-links :record="$library" :editor="$editLibrary(['links'], __('پیوندهای کتابخانه'))" suggest class="mt-1" />
        <x-bookmark :record="$library" class="mt-2" />
    </header>

    <div class="jadval" aria-hidden="true"></div>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-suggest.toggle type="library" />
        <span class="text-xs text-muted">{{ __('شناسۀ فهارس:') }} <span class="font-mono text-ink font-bold">#{{ $library->id }}</span></span>
    </div>

    <div class="min-w-0 space-y-10">
        <div @unless($library->description) x-show="$store.suggest.on" x-cloak @endunless>
            <x-ui.section title="{{ __('معرفی کتابخانه') }}" field="description">
                @if($library->description)
                    <p class="text-sm sm:text-[15px] text-ink leading-loose whitespace-pre-line max-w-[72ch]">{{ $library->description }}</p>
                @else
                    <p class="text-sm text-muted">{{ __('معرفی‌ای ثبت نشده است.') }}</p>
                @endif
            </x-ui.section>
        </div>

        @if($catalogues->isNotEmpty() || $parts->isNotEmpty())
            <x-ui.section title="{{ __('فهرست‌های چاپی') }}" :count="$catalogues->count() + $parts->count()">
                <ul class="space-y-1 text-sm" data-library-catalogues>
                    @foreach($catalogues as $catalogue)
                        <li class="flex gap-2.5 leading-relaxed">
                            <span class="mt-2.5 w-1.5 h-1.5 shrink-0 rotate-45 bg-gold" aria-hidden="true"></span>
                            @if($catalogue->isUnpublished() && $catalogue->editions->isNotEmpty())
                                {{-- an unprinted catalogue comes after the printed one of the library (step 14.240) --}}
                                <span>@foreach($catalogue->editions as $edition)<a href="{{ route('sources.show', $edition->code) }}" class="text-cinnabar hover:underline">{{ $edition->title }}</a>@if($edition->edition_label)<span class="text-muted"> ({{ Num::digits($edition->edition_label) }})</span>@endif<span class="text-muted">، </span>@endforeach<a href="{{ route('sources.show', $catalogue->code) }}" class="text-cinnabar hover:underline" data-library-unprinted>{{ __('فهرست چاپ‌نشده') }}</a>
                                </span>
                            @else
                            <span><a href="{{ route('sources.show', $catalogue->code) }}" class="text-cinnabar hover:underline">{{ $catalogue->title }}</a>
                                @foreach($catalogue->editions as $edition)<span class="text-muted">، </span><a href="{{ route('sources.show', $edition->code) }}" class="text-cinnabar hover:underline">{{ Num::digits($edition->edition_label ?: $edition->title) }}</a>@endforeach
                            </span>
                            @endif
                        </li>
                    @endforeach
                    {{-- a part of a volume that holds several libraries' catalogues (step 14.50) --}}
                    @foreach($parts as $part)
                        @php($volume = $part->sourceVolume)
                        <li class="flex gap-2.5 leading-relaxed" data-library-part>
                            <span class="mt-2.5 w-1.5 h-1.5 shrink-0 rotate-45 bg-gold" aria-hidden="true"></span>
                            <span><a href="{{ route('sources.show', $volume->source->code) }}" class="text-cinnabar hover:underline">{{ $volume->source->title }}</a>@if($volume->volume_number)<span class="text-muted">، {{ __('جلد :volume', ['volume' => Num::num($volume->volume_number)]) }}</span>@endif
                                <span class="text-muted">— {{ collect([__('بخش «:title»', ['title' => $part->title]), $part->page_first ? Num::digits($part->pages_text) : null,
                                    $part->catalogers->map->tr('name')->implode('، ') ?: null, $part->manuscripts_count ? trans_choice(':count نسخه', $part->manuscripts_count, ['count' => Num::num($part->manuscripts_count)]) : null])->filter()->implode('، ') }}</span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </x-ui.section>
        @endif

        {{-- the library's places in the sources, as a copy's or a work's (backlog item 170, step 14.405) --}}
        @php($libraryCards = $library->sources()->cards())
        @if($libraryCards->isNotEmpty())
            <x-ui.section title="{{ __('در منابع') }}" :count="$libraryCards->count()">
                <div class="space-y-4" data-library-sources>
                    @foreach($libraryCards as $entry)
                        <x-source.page-card :entry="$entry" :record="$library" />
                    @endforeach
                </div>
            </x-ui.section>
        @endif

        <!-- MANUSCRIPTS TABLE -->
        <x-ui.section id="manuscripts" title="{{ __('نسخه‌ها') }}" :count="$library->manuscripts_count">
            <x-slot:actions><x-list-stats.button param="library" :id="$library->id" /></x-slot:actions>
            <x-list-stats.summary param="library" :id="$library->id" />
            <x-search.list-tools :params="['type' => 'manuscripts', 'library_id' => $library->id]" :total="$library->manuscripts_count" placeholder="{{ __('عنوان، پدیدآور، کاتب یا شماره در این کتابخانه…') }}" />
            <div class="bg-surface border border-line">
                <div class="overflow-x-auto">
                    <table class="w-full text-start text-xs sm:text-[13px] min-w-[640px]">
                        <thead class="text-muted border-b border-gold">
                            <tr>
                                <th class="py-3 px-3 font-semibold">{{ __('اثر') }}</th>
                                <th class="py-3 px-3 font-semibold">{{ __('پدیدآور') }}</th>
                                <th class="py-3 px-3 font-semibold">{{ __('شماره') }}</th>
                                <th class="py-3 px-3 font-semibold">{{ __('کاتب') }}</th>
                                <th class="py-3 px-3 font-semibold">{{ __('تاریخ کتابت') }}</th>
                                <th class="py-3 px-3 font-semibold">{{ __('خط') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line text-ink tabular-nums">
                            @forelse($manuscripts as $ms)
                                <tr onclick="if (!window.getSelection().toString()) { if (event.ctrlKey || event.metaKey) { window.open('{{ route('manuscripts.show', $ms) }}', '_blank'); } else { window.location.href = '{{ route('manuscripts.show', $ms) }}'; } }"
                                    onauxclick="if (event.button === 1) { window.open('{{ route('manuscripts.show', $ms) }}', '_blank'); }"
                                    class="hover:bg-paper cursor-pointer transition">
                                    <td class="py-2.5 px-3">
                                        <a href="{{ route('manuscripts.show', $ms) }}" class="font-semibold hover:text-cinnabar" onclick="event.stopPropagation()">{{ $ms->work?->primary_title ?? __('نسخۀ بی‌عنوان') }}</a>
                                    </td>
                                    <td class="py-2.5 px-3">{{ $ms->work?->effective_author?->tr('name') ?? $ms->work?->effective_author_name ?? '—' }}</td>
                                    <td class="py-2.5 px-3 font-semibold">@if($ms->shelfmark)<span dir="ltr">{{ Num::digits($ms->shelfmark) }}</span><x-series-mark :manuscript="$ms" />@else {{ __('بی‌شماره') }} @endif</td>
                                    <td class="py-2.5 px-3">
                                        @if($ms->scribe_name)
                                            {{ $ms->scribe_label }}
                                        @elseif($ms->is_autograph)
                                            <span class="text-emerald-700 dark:text-emerald-300">{{ __('مؤلف') }}</span>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="py-2.5 px-3">{{ $ms->copy_date_raw ? Num::digits($ms->copy_date_raw) : '—' }}</td>
                                    <td class="py-2.5 px-3">{{ \App\Support\Vocab::terms($ms->script_names) ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="py-8 text-center text-muted">{{ __('نسخه‌ای در این مرکز ثبت نشده است.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($manuscripts->hasPages())
                    <div class="p-4 border-t border-line">{{ $manuscripts->links() }}</div>
                @endif
            </div>
        </x-ui.section>

        <!-- MENTIONS: al-Dhari'a's library tags linked to it (step 13.145), a page at a time (backlog item 113) -->
        @php([$mentions, $mentionsPages] = \App\Support\SourceMentions::paginate($library))
        <x-source.mentions id="mentions" :mentions="$mentions" :paginator="$mentionsPages" title="{{ __('یادکرد در الذریعة') }}"
            note="{{ __('این یادکردها برچسب‌های کتابخانۀ نگهدارنده در متن الذریعة‌اند که ماشین به این کتابخانه پیوند داده است، و ممکن است خطا داشته باشند.') }}" />

        <x-source.reader-links :record="$library" />

        <!-- READINGS: adopted, alternative and superseded readings from researchers -->
        <x-suggest.readings />

        <!-- RESEARCH NOTES: published notes and the invitation to add one -->
        <x-suggest.notes type="library" />

        <!-- CONTRIBUTE: the empty sections above, as invitations in one box (step 14.132) -->
        <x-suggest.contribute type="library" />

        <!-- CORRECTION HISTORY: approved suggestions that changed this record (backlog item 39) -->
        <x-record-history :record="$library" />
    </div>

    <!-- SUGGESTION DESK: per-field and general correction suggestions -->
    <x-suggest.desk type="library" :record="$library" />

</div>
@endsection

@push('structured_data')
<x-seo.json-ld :data="\App\Support\Seo::librarySchema($library)" />
<x-seo.json-ld :data="\App\Support\Seo::breadcrumbs([[__('کتابخانه‌ها'), route('libraries.index')], [$library->display_name, null]])" />
@endpush
