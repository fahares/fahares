@props(['record', 'property'])

{{-- Under a row of the record's page: the sources of its value, and the other sayings of the sources (step 14.919,
     App\Statements\Sayings). Nothing while the property is not live, and nothing where the one source is the entry the
     record was made from: every row of the page is from it. --}}
@php
    $sayings = \App\Statements\Sayings::of($record, $property);
    $sources = $sayings['sources'] ?? [];
    $told = $sayings && ($sayings['others'] || $sayings['judged'] || count($sources) > 1
        || collect($sources)->contains(fn ($s) => $s['via'] || ! $s['primary'] || filled($s['wording'] ?? null)));
    $link = fn (array $s) => ($s['url'] ? '<a href="' . e($s['url']) . '" class="hover:text-cinnabar hover:underline">' . e($s['label']) . '</a>' : e($s['label']));
    // what the source itself wrote, where the sources do not word the value alike (step 14.955)
    $cite = fn (array $s) => filled($s['wording'] ?? null)
        ? __(':source: «:wording»', ['source' => $link($s), 'wording' => '<span class="text-ink/80">' . e($s['wording']) . '</span>']) : $link($s);
    $line = fn (array $list) => collect($list)->map(fn ($s) => $s['via'] ? __(':source (به نقل :via)', ['source' => $cite($s), 'via' => e($s['via'])]) : $cite($s))->implode(' · ');
@endphp
@if($told)
    <div class="mt-1 space-y-1 text-[11px] leading-5 text-muted" data-statement-sayings="{{ $property }}">
        <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
            @if($sayings['judged'])
                <span class="px-1.5 rounded border border-line text-[10px] font-bold text-ink/80">{{ __('داوری‌شده') }}</span>
            @elseif($sayings['others'])
                <span class="px-1.5 rounded border border-amber-300 dark:border-amber-800 text-[10px] font-bold text-amber-800 dark:text-amber-300">{{ __('اختلاف منابع') }} · {{ trans_choice(':count قول', count($sayings['others']) + 1, ['count' => \App\Support\Num::num(count($sayings['others']) + 1)]) }}</span>
            @elseif($sayings['independent'] > 1)
                <span class="px-1.5 rounded border border-line text-[10px] font-bold text-ink/80">{{ trans_choice(':count مأخذ', $sayings['independent'], ['count' => \App\Support\Num::num($sayings['independent'])]) }}</span>
            @endif
            @if($sources)<span>{!! $line($sources) !!}</span>@endif
        </div>
        {{-- a name a source wrote and the decision did not take: no «قول دیگر», but the source's own words (step 14.977) --}}
        @if($sayings['written'] ?? [])
            <div>{!! __('در مأخذ: :sources', ['sources' => $line($sayings['written'])]) !!}</div>
        @endif
        @foreach($sayings['others'] as $other)
            @php
                $value = match (true) {
                    $other['absent'] => e(__('بی‌کا')),
                    $other['others'] => e(__('و دیگران')),
                    (bool) $other['person'] => '<a href="' . e(route('people.show', $other['person'])) . '" class="text-ink/80 hover:text-cinnabar hover:underline">' . e($other['text']) . '</a>',
                    default => '<span class="text-ink/80">' . e($other['text']) . '</span>',
                } . ($other['hedge'] ? ' (' . e($other['hedge']) . ')' : '');
            @endphp
            <div class="ps-2 border-s-2 border-line">{!! __('قول دیگر: :value', ['value' => $value]) !!}@if($other['sources']) · {!! $line($other['sources']) !!}@endif</div>
        @endforeach
    </div>
@endif
