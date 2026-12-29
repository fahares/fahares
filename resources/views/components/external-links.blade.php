@props(['record', 'editor' => null, 'suggest' => false])

{{-- A record's external links on its page (step 14.482, backlog items 180 and 7): a chip each, opening in a new tab,
     with the edit mode's ✎; with no link the row shows only in the edit mode --}}
@php $links = \App\Support\ExternalLinks::of($record); @endphp
{{-- suggest: the page takes a suggestion on its links (a library's or a source's, step 14.689) --}}
@if($links || $editor || $suggest)
    <div data-edit-block data-external-links {{ $attributes->class('flex flex-wrap justify-center items-center gap-1.5') }} @unless($links) x-show="$store.edit.on{{ $suggest ? ' || $store.suggest.on' : '' }}" x-cloak @endunless>
        @foreach($links as $link)
            <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer external" title="{{ $link['host'] }}" data-external-link="{{ $link['kind'] }}"
                class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full border text-xs leading-5 transition hover:border-cinnabar hover:text-cinnabar {{ $link['kind'] === 'portal' ? 'border-cinnabar/40 text-cinnabar bg-cinnabar/5' : 'border-line bg-surface text-ink' }}">
                {{ \App\Support\Vocab::term($link['label']) }}
                <svg class="w-3 h-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
            </a>
        @endforeach
        @unless($links)<span class="text-xs text-muted" x-show="$store.edit.on" x-cloak>{{ __('پیوندی ثبت نشده') }}</span>@endunless
        <x-edit.pencil :editor="$editor" />
        @if($suggest)<x-suggest.field name="links" />@endif
    </div>
@endif
