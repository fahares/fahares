@props(['s', 'value' => null, 'tag' => null, 'tone' => 'stone', 'chosen' => false])
{{-- One approved reading in <x-suggest.readings>: value, who holds it, when, the evidence and the reviewer's public note --}}
@php
    $tones = [
        'emerald' => 'bg-emerald-50 dark:bg-emerald-950/30 text-emerald-800 dark:text-emerald-300 border-emerald-200 dark:border-emerald-900/60',
        'sky' => 'bg-sky-50 dark:bg-sky-950/30 text-sky-800 dark:text-sky-300 border-sky-200 dark:border-sky-900/60',
        'stone' => 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong',
    ];
    // a yes/no flag is kept as «بله» / «خیر»: the page says it in its language
    $isFlag = ($s->fieldDefinition()['input'] ?? null) === 'boolean';
    $said = fn (?string $v) => $isFlag && $v !== null ? __($v) : $s->shownValue($v);
    $linkify = fn (string $text) => preg_replace('~https?://[^\s<]+~u', '<a href="$0" target="_blank" rel="nofollow noopener" class="text-cinnabar hover:underline break-all" dir="ltr">$0</a>', e(\App\Support\Bidi::isolateCodes($text)));
@endphp
{{-- The evidence is open from the start; the button closes it (step 14.409) --}}
<div x-data="{ open: true }" class="space-y-1.5">
    <div class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
        @if($chosen)
            <span class="inline-block size-2.5 rounded-full bg-emerald-500 shrink-0 self-center" title="{{ __('مقدار منتخب') }}" aria-label="{{ __('مقدار منتخب') }}" role="img"></span>
        @else
            <span class="px-2 py-0.5 rounded-md border text-[10px] font-bold {{ $tones[$tone] }}">{{ $tag }}</span>
        @endif
        <span class="font-bold text-ink whitespace-pre-line">{{ $said($value ?? $s->display_value) }}</span>
    </div>
    <div class="flex flex-wrap items-baseline gap-x-2 gap-y-1 text-[11px] text-muted">
        <span>{!! __($s->standing === 'edit' ? 'ویرایش به پیشنهاد :name' : 'قائل: :name', ['name' => '<strong class="text-ink">' . e($s->credit_name ?: __('یکی از پژوهشگران')) . '</strong>']) !!}</span>
        @if($s->reviewed_at)
            <span>· @jdate($s->reviewed_at, 'long')</span>
        @endif
        @if($s->rationale_citation)
            <button type="button" @click="open = !open" class="font-bold text-cinnabar hover:underline cursor-pointer" x-text="open ? '{{ __('بستن مستند') }}' : '{{ __('مستند') }}'">{{ __('بستن مستند') }}</button>
        @endif
    </div>
    @if($s->rationale_citation)
        <p x-show="open" class="p-3 rounded-xl bg-paper text-xs text-ink/80 leading-loose whitespace-pre-line break-words">{!! $linkify($s->groundsShown()) !!}</p>
    @endif
    {{-- An edit is the value the record shows now, so its line in the history says what it replaced (step 14.422) --}}
    @if($s->standing === 'edit' && filled($s->current_value) && trim((string) $s->current_value) !== trim((string) $s->display_value))
        <p class="text-xs text-ink/80 leading-relaxed whitespace-pre-line break-words" data-before-edit><span class="font-bold text-muted">{{ __('پیش از ویرایش:') }}</span> {{ $said($s->current_value) }}</p>
    @endif
    @if($s->standing === 'superseded' && $s->supersededBy)
        <p class="text-[11px] text-muted">{{ __('جای خود را به قول «:value» داد.', ['value' => \Illuminate\Support\Str::limit($said($s->supersededBy->display_value), 80)]) }}</p>
    @endif
    @if($s->public_note)
        <p class="text-xs text-ink/80 leading-relaxed whitespace-pre-line break-words"><span class="font-bold text-muted">{{ __('یادداشت داور:') }}</span> {!! $linkify($s->public_note) !!}</p>
    @endif
</div>
