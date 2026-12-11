@props(['title', 'field' => null, 'count' => null, 'lang' => null, 'note' => null, 'noteTitle' => null])
@php
    // `lang`: the language of the section's data, which its own elements carry with @datalang (step 14.604)
    $langLabel = \App\Support\DataLang::label($lang);
@endphp

{{-- A page section with a rubric heading; optional suggestion button and actions on the other side --}}
{{-- .suggest-section: the heading's ✎ comes forward with the pointer anywhere on the section, not only on its heading --}}
{{-- data-edit-block: the part the edit mode puts back in place after an edit of the heading's field (backlog item 67) --}}
<section {{ $attributes->merge(['class' => 'scroll-mt-24' . ($field ? ' suggest-section' : '')]) }} @if($field) data-edit-block @endif>
    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 mb-3">
        <h2 class="rubric text-lg">
            <span>{{ $title }}</span>
            @if(! is_null($count))
                <span class="font-sans text-xs font-semibold text-muted tabular-nums">{{ \App\Support\Num::num($count) }}</span>
            @endif
            @if($field)
                <x-suggest.field :name="$field" />
            @endif
        </h2>
        @if($langLabel)
            {{-- the text below is data in another language, not a part left untranslated (step 14.604) --}}
            <span class="text-[11px] text-muted border border-line px-1.5 py-0.5" data-text-language>{{ $langLabel }}</span>
        @endif
        @if($note)
            {{-- what the text below is, when it is not the data itself: a translation (step 14.664) --}}
            <span class="text-[11px] text-muted border border-line px-1.5 py-0.5" data-text-note @if($noteTitle) title="{{ $noteTitle }}" @endif>{{ $note }}</span>
        @endif
        @isset($actions)
            <div class="flex flex-wrap items-center gap-2 text-xs">{{ $actions }}</div>
        @endisset
    </div>
    {{ $slot }}
</section>
