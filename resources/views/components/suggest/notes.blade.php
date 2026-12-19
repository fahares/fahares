@props(['type'])
{{-- Published research notes of the record, grouped by note type, with an invitation to add one (shared by the record page, see AppServiceProvider) --}}
@php
    $notes = $researchNotes ?? collect();
    $types = \App\Suggestions\NoteTypes::forRecord($type, true);
    // What to invite, matched to the note types each record offers (NoteTypes::BY_RECORD)
    $invitation = match ($type) {
        'work' => __('اگر دربارۀ این اثر نکته‌ای می‌دانید که در شناسنامه نیامده، یا چاپ، پژوهش یا نسخه دیگری از آن سراغ دارید.'),
        'manuscript' => __('اگر دربارۀ این نسخه نکته‌ای می‌دانید که در شناسنامه نیامده، یا چاپ، پژوهش، فهرست دیگر یا تصویری از آن سراغ دارید.'),
        'person' => __('اگر دربارۀ این شخص نکته‌ای می‌دانید که در شناسنامه نیامده، یا پژوهش، منبع یا تصویری دربارۀ او سراغ دارید.'),
        'library' => __('اگر دربارۀ این کتابخانه نکته‌ای می‌دانید، یا پیوند مخزن دیجیتال، فهرست برخط یا پژوهشی دربارۀ آن سراغ دارید.'),
        'subject' => __('اگر دربارۀ این موضوع نکته‌ای می‌دانید، یا پژوهش یا منبعی دربارۀ آن سراغ دارید.'),
        'cataloger' => __('اگر دربارۀ این فهرست‌نگار نکته‌ای می‌دانید، یا پژوهش یا منبعی دربارۀ او و کارش سراغ دارید.'),
        'source' => __('اگر دربارۀ این منبع نکته‌ای می‌دانید، یا نسخۀ برخط، چاپ دیگر یا پژوهشی دربارۀ آن سراغ دارید.'),
        default => __('اگر دربارۀ این :type نکته‌ای می‌دانید که در شناسنامه نیامده.', ['type' => __(\App\Suggestions\SuggestionRegistry::typeLabel($type))]),
    };
    $link = fn (?string $url, ?string $label = null) => $url ? '<a href="' . e($url) . '" target="_blank" rel="nofollow noopener" class="text-cinnabar hover:underline font-bold">' . e($label ?? __('پیوند')) . ' ↗</a>' : '';
@endphp
{{-- Empty: a row of the contribution box instead of an empty heading (step 14.132) --}}
@if($types && $notes->isEmpty())
    <x-suggest.contribute-item title="{{ __('یادداشت‌ها و منابع پژوهشی') }}" label="{{ __('افزودن یادداشت یا منبع') }}" :payload="['note' => true]" :hint="$invitation" />
@elseif($types)
<x-ui.section id="research-notes" x-data title="{{ __('یادداشت‌ها و منابع پژوهشی') }}">
    <x-slot:actions>
        <button type="button" @click="$dispatch('suggest-field', { note: true })"
            class="font-bold text-cinnabar hover:underline cursor-pointer">{{ __('+ افزودن یادداشت یا منبع') }}</button>
    </x-slot:actions>
    <div class="space-y-5">

    @foreach($types as $key => $definition)
        @php $group = $notes->where('field_name', $key); @endphp
        @continue($group->isEmpty())
        <section class="space-y-3">
            <h3 class="text-xs font-bold text-muted">{{ $definition['label'] }}</h3>
            <ul class="space-y-6 text-sm">
                @foreach($group as $n)
                    @php
                        $p = $n->payload ?? [];
                        $c = \App\Suggestions\Contributions::contributor($n);
                        $who = $c['url'] ? '<a href="' . e($c['url']) . '" class="hover:text-cinnabar">' . e($c['name']) . '</a>' : e($c['name']);
                    @endphp
                    {{-- the picture in a column of its own, the researcher's name «…:» and the text in the column beside it (steps 14.672, 14.674) --}}
                    <li class="flex items-start gap-3 sm:gap-4" data-note="{{ $n->id }}">
                        <x-ui.avatar :user="$c['user']" :name="$c['name']" :kind="$c['kind'] === 'machine' ? null : $c['kind']" size="2xl" class="!w-16 !h-16 sm:!w-24 sm:!h-24 !text-2xl sm:!text-4xl" />
                        <div class="min-w-0 flex-1 space-y-1.5">
                        <p class="m-0 font-bold text-ink">{!! $who !!}:</p>
                        @switch($key)
                            @case('observation')
                                <p class="text-ink leading-relaxed whitespace-pre-line break-words">{{ $p['text'] ?? '' }}</p>
                                @if(! empty($p['location']))<p class="text-[11px] text-muted">{{ __('جای آن در نسخه:') }} {{ $p['location'] }}</p>@endif
                                @break
                            @case('image')
                                @if(! empty($p['files']))
                                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                                        @foreach($p['files'] as $i => $path)
                                            <a href="{{ route('notes.file', [$n, $i]) }}" target="_blank"><img src="{{ route('notes.file', [$n, $i]) }}" alt="{{ $p['caption'] ?? __('تصویر') }}" loading="lazy" class="w-full h-32 object-cover border border-line hover:opacity-90"></a>
                                        @endforeach
                                    </div>
                                @endif
                                <p class="text-ink">{{ $p['caption'] ?? '' }} {!! $link($p['url'] ?? null, __('مشاهدۀ تصویر در مخزن')) !!}</p>
                                @break
                            @default
                                @php
                                    // Citation order: author, title, publication, publisher, place, year, volume, pages
                                    $tail = array_filter([$p['publication'] ?? null, $p['publisher'] ?? null, $p['place'] ?? null, $p['year'] ?? null,
                                        isset($p['volume']) ? __('ج') . ' ' . $p['volume'] : null, isset($p['page']) ? __('ص') . ' ' . $p['page'] : null, isset($p['pages']) ? __('ص') . ' ' . $p['pages'] : null]);
                                @endphp
                                <p class="text-ink leading-relaxed">@if(! empty($p['author'])){{ $p['author'] }}، @endif<strong>{{ $p['title'] ?? '' }}</strong>@if($tail)، {{ implode('، ', $tail) }}@endif {!! $link($p['url'] ?? null) !!}</p>
                                @if(! empty($p['text']))<p class="text-xs text-ink/80 leading-relaxed whitespace-pre-line break-words">{{ $p['text'] }}</p>@endif
                        @endswitch
                        @if($n->reviewed_at)
                            <p class="text-[11px] text-muted"><time datetime="{{ $n->reviewed_at->toIso8601String() }}">@jdate($n->reviewed_at, 'long')</time></p>
                        @endif
                        @if($n->public_note)
                            <p class="text-xs text-ink/80 whitespace-pre-line"><span class="font-bold text-muted">{{ __('یادداشت داور:') }}</span> {{ \App\Support\Bidi::isolateCodes($n->public_note) }}</p>
                        @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach
    </div>
</x-ui.section>
@endif
