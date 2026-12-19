@props(['entry', 'text'])

{{-- The readers' notes and corrections on the printed text an entry shows on a record's page (backlog item 205, step
     14.758): each with its piece of the text, its words, its writer and the way to it on the source's page. --}}
@php
    $items = \App\Suggestions\TextContributions::forEntry($entry, $text);
    $lang = $entry->source?->language;
    // Fahares' marks on this entry from the record's adopted corrections (step 14.762)
    $marks = \App\Models\TextMark::with(['suggestion', 'entry'])->where('source_entry_id', $entry->id)->orderBy('id')->get();
@endphp
@if($marks->isNotEmpty())
    <div class="mt-2 space-y-2" data-text-marks>
        @foreach($marks as $mark)
            <div class="p-3 rounded-sm bg-gold/10 border border-gold/40 text-xs leading-loose break-words space-y-1" data-text-mark="{{ $mark->kind }}">
                @if($mark->kind === \App\Models\TextMark::CORRECTED)
                    <div class="text-muted"><span class="font-naskh"@datalang($lang)>«{{ $mark->quote }}»</span></div>
                @endif
                <p class="m-0 text-ink">{{ $mark->sentence() }}</p>
                <div class="text-[11px] text-muted">{{ __('به پیشنهاد :name', ['name' => $mark->creditName()]) }}</div>
            </div>
        @endforeach
    </div>
@endif
@if($items)
    <div class="mt-2 space-y-2" data-reader-notes>
        <div class="text-xs font-bold text-muted">{{ __('تعلیق و اصلاح خوانندگان بر این متن') }}</div>
        @foreach($items as $item)
            <div class="p-3 rounded-sm bg-paper border border-line text-xs leading-loose break-words space-y-1" data-reader-{{ $item['entry'] }}="{{ $item['id'] }}">
                <div class="text-muted">
                    <span class="font-naskh"@datalang($lang)>«{{ $item['quote'] }}»</span>
                    @if($item['entry'] === 'correction')
                        <span aria-hidden="true">←</span> <span class="font-naskh text-ink"@datalang($lang)>«{{ $item['replacement'] }}»</span>
                    @endif
                </div>
                @if($item['title'])<p class="m-0 font-bold text-ink">{{ $item['title'] }}</p>@endif
                @if($item['text'])<p class="m-0 text-ink/85 whitespace-pre-line">{{ $item['text'] }}</p>@endif
            @if(! empty($item['outcome']))<p class="m-0 mt-1 text-[11px] {{ $item['outcome'] === 'rejected' ? 'text-muted' : 'text-ink' }}" data-note-outcome="{{ $item['outcome'] }}">{{ \App\Suggestions\NoteOutcomes::label($item['outcome']) }}</p>@endif
                <div class="flex flex-wrap items-center gap-x-2 text-[11px] text-muted">
                    @if($item['contributor']['url'])
                        <a href="{{ $item['contributor']['url'] }}" class="font-semibold text-ink hover:text-cinnabar">{{ $item['contributor']['name'] }}</a>
                    @else
                        <span class="font-semibold">{{ $item['contributor']['name'] }}</span>
                    @endif
                    <span>{{ $item['action'] }}</span>
                    @if($item['place'])
                        <a href="{{ $item['place']['url'] }}" class="text-cinnabar hover:underline">{{ __('در صفحۀ منبع') }} ←</a>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
@endif
