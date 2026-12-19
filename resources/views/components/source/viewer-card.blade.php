@props(['vp'])
{{-- A page the work's bibliography cites that the page viewer shows: its heading, its image and its text (step 14.761
     moved it here from works/show, for a union catalogue's page shown under the second-hand heading). --}}
@php
    // a page a page map placed (Sezgin's German pages, step 14.527): the cited page, and the image's beside it
    $vpRef = \App\Support\Num::digits(__('ج :volume، :unit :page', ['volume' => $vp['volume'], 'unit' => __(config("bibliography.sources.{$vp['catalog']}.unit", 'ص')), 'page' => ($vp['cited'] ?? $vp['page'])])
        . (isset($vp['printed']) ? " ({$vp['printed']})" : ''));
    $vpField = \App\Suggestions\SuggestionRegistry::bibliographyPageName($vp);
    $vpThumb = asset('storage/catalogs/' . $vp['catalog'] . '/v' . str_pad($vp['volume'], 2, '0', STR_PAD_LEFT) . '/p' . str_pad($vp['page'], 4, '0', STR_PAD_LEFT) . '.webp');
@endphp
<div class="space-y-2 pb-4 border-b border-line" data-viewer-card>
    <div class="text-sm font-bold text-ink">{{ $vp['catalogName'] }}، {{ $vpRef }} @if(\App\Suggestions\SuggestionRegistry::bibliographyPageField($vpField))<x-suggest.field :name="$vpField" class="ms-1" />@endif</div>
    <button type="button" @click="$dispatch('open-catalog-viewer', @js($vp))" class="block w-full group cursor-pointer" title="{{ __('دیدن برگه در :source', ['source' => $vp['catalogName']]) }}">
        <div class="aspect-[16/9] lg:aspect-[4/3] overflow-hidden border border-line bg-white">
            <img src="{{ $vpThumb }}" alt="{{ __('برگۀ :ref در :source', ['ref' => $vpRef, 'source' => $vp['catalogName']]) }}" loading="lazy" class="w-full h-full object-cover object-top group-hover:opacity-90 transition" onerror="this.closest('[data-viewer-card]').remove()">
        </div>
        <span class="block mt-1.5 text-xs font-semibold text-cinnabar">{{ __('دیدن برگه در :source', ['source' => $vp['catalogName']]) }}</span>
    </button>
    @if($vpText = \App\Support\PrintedPage::urlForViewer($vp))
        <a href="{{ $vpText }}" class="inline-block text-xs text-muted hover:text-cinnabar" data-page-text>{{ __('متن صفحه ←') }}</a>
    @endif
</div>
