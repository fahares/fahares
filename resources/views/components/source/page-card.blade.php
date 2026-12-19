@props(['entry', 'record', 'grouped' => false])

{{-- One place of the record in a source on its side card (step 13.4): the source and address, the page image when the
     volume has one, and the address field. Every source alike; their order is their rank. --}}
@php
    $label = $entry->cardLabel($record);
    $viewer = $entry->viewer();
    $field = $entry->suggestionField();
@endphp
<div class="suggest-row space-y-2 pb-4 border-b border-line last:border-b-0 last:pb-0" data-source-card data-machine-item="{{ $entry->reviewKey() }}">
    <div class="flex items-start gap-1">
        <div class="min-w-0">
            {{-- in a group of pages of one volume the group's heading names the source; each card its page --}}
            <div class="text-sm font-bold text-ink leading-6">{{ $grouped ? $entry->placeLabel() : $label }}</div>
            @if($entry->sourceItem)
                {{-- the printed entry on the site: its heading, and «یاد شده» when the work is only named in it --}}
                <a href="{{ $entry->sourceItem->url() }}" class="text-xs font-semibold text-cinnabar hover:underline">
                    {{ $entry->isMention() ? __('یاد شده ذیل') : __('مدخل') }} «{{ $entry->sourceItem->title }}»
                </a>
            @endif
        </div>
        @if($entry->isAwaitingReview() && ($field || $entry->source_item_id))
            <x-ui.machine-badge class="shrink-0 mt-0.5" :text="$entry->machineNote()"
                report-label="{{ __('گزارش نشانی نادرست') }}"
                :report="$field ? ['field' => $field] : null" :review="$entry->badgeReview()" />
        @endif
        @if($field)<x-suggest.field :name="$field" class="shrink-0" />@endif
    </div>
    @if($viewer)
        <button type="button" @click="$dispatch('open-catalog-viewer', {{ \Illuminate\Support\Js::from($viewer) }})" class="block w-full group cursor-pointer" title="{{ __('دیدن برگه') }}">
            <div class="aspect-[16/9] lg:aspect-[4/3] overflow-hidden border border-line bg-white">
                <img src="{{ $entry->thumbUrl() }}" alt="{{ __('برگۀ :label', ['label' => $label]) }}" loading="lazy" class="w-full h-full object-cover object-top group-hover:opacity-90 transition" onerror="this.closest('button').remove()">
            </div>
            <span class="block mt-1.5 text-xs font-semibold text-cinnabar">{{ __('دیدن برگه') }}</span>
        </button>
    @endif
    @if($recordUrl = $entry->recordUrl())
        {{-- a catalogue on the web: the record there is the place (step 14.498) --}}
        <a href="{{ $recordUrl }}" target="_blank" rel="nofollow noopener" class="inline-block text-xs font-bold text-cinnabar hover:underline" data-record-link>{{ __('دیدن رکورد در :source', ['source' => $entry->shownSourceName()]) }} ↗</a>
    @endif
    @if($pageText = $entry->pageTextUrl())
        <a href="{{ $pageText }}" class="inline-block text-xs text-muted hover:text-cinnabar" data-page-text>{{ __('متن صفحه ←') }}</a>
    @endif
</div>
