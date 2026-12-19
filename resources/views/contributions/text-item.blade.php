{{-- A reader's note on a source's text, or an accepted correction of it, in «اصلاحات و تعلیقات» (step 14.753) --}}
<article class="bg-surface p-4 sm:p-5 rounded-sm border border-line space-y-2.5 text-xs sm:text-sm" data-contribution-{{ $item['entry'] }}="{{ $item['id'] }}">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-3 min-w-0">
            <x-ui.avatar :user="$c['user']" :name="$c['name']" :kind="$c['kind']" size="lg" />
            @if($c['url'] && ! $researcher)
                <a href="{{ $c['url'] }}" class="font-bold text-ink hover:text-cinnabar truncate">{{ $c['name'] }}</a>
            @else
                <span class="font-bold {{ $c['kind'] === 'credited' ? 'text-ink' : 'text-muted' }} truncate">{{ $c['name'] }}</span>
            @endif
        </div>
        <time datetime="{{ $item['date']?->toIso8601String() }}" class="text-[11px] text-muted shrink-0">{{ \App\Support\LocalDate::format($item['date'], 'long') }}</time>
    </div>

    <div class="flex flex-wrap items-center gap-1.5">
        <x-ui.chip>{{ __('منبع') }}</x-ui.chip>
        <x-ui.chip tone="accent">{{ $item['action'] }}</x-ui.chip>
    </div>

    @if($item['place'])
        <p class="m-0 font-bold leading-7 break-words">
            <a href="{{ $item['place']['url'] }}" class="text-ink hover:text-cinnabar">{{ $item['place']['label'] }}</a>
        </p>
    @endif

    @if($item['entry'] === 'correction')
        {{-- the piece as the text had it and as it was corrected --}}
        <div class="grid gap-1.5 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] sm:items-center">
            <div class="p-2.5 rounded-sm border leading-7 break-words bg-paper border-line text-muted font-naskh"@datalang($item['place']['lang'] ?? null)>
                <span class="block text-[10px] font-bold text-muted font-sans">{{ __('پیشین') }}</span>
                {{ $item['quote'] }}
            </div>
            <svg class="hidden sm:block w-4 h-4 text-muted rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
            <div class="p-2.5 rounded-sm border leading-7 break-words bg-emerald-600/5 border-emerald-600/25 text-ink font-naskh"@datalang($item['place']['lang'] ?? null)>
                <span class="block text-[10px] font-bold text-emerald-700 dark:text-emerald-300 font-sans">{{ __('تازه') }}</span>
                {{ $item['replacement'] }}
            </div>
        </div>
    @else
        {{-- the piece of the source's text the note is on, in the source's own words --}}
        @if($item['quote'])
            <blockquote class="m-0 ps-3 border-s-2 border-cinnabar/40 text-muted font-naskh leading-7 break-words"@datalang($item['place']['lang'] ?? null) data-contribution-quote>«{{ $item['quote'] }}»</blockquote>
        @endif
    @endif

    @if($item['title'] || $item['text'])
        <div class="p-3 rounded-sm bg-paper text-xs text-ink/80 leading-loose break-words" data-contribution-evidence>
            <span class="block text-[10px] font-bold text-muted">{{ $item['entry'] === 'note' ? __('تعلیق') : __('توضیح پژوهشگر') }}</span>
            @if($item['title'])<p class="m-0 font-bold text-ink">{{ $item['title'] }}</p>@endif
            @if($item['text'])<p class="m-0 whitespace-pre-line">{{ $item['text'] }}</p>@endif
            @if(! empty($item['outcome']))<p class="m-0 mt-1 text-[11px] {{ $item['outcome'] === 'rejected' ? 'text-muted' : 'text-ink' }}" data-note-outcome="{{ $item['outcome'] }}">{{ \App\Suggestions\NoteOutcomes::label($item['outcome']) }}</p>@endif
        </div>
    @endif
</article>
