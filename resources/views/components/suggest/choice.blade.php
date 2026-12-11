@props(['key', 'icon', 'title', 'example' => '', 'main' => false, 'other' => false])
{{-- One answer of the suggestion window's «چه می‌خواهید بگویید؟» (step 14.603): a short title and an example under it --}}
<button type="button" @click="pickCard(@js($key))" data-choice="{{ $key }}"
    {{ $attributes->class([
        'flex items-start gap-3 w-full text-start px-3 py-2.5 rounded-sm border transition cursor-pointer',
        'border-gold/70 bg-amber-50/60 dark:bg-amber-950/20 hover:border-cinnabar' => $main,
        'border-dashed border-line-strong hover:border-gold hover:bg-paper' => $other,
        'border-line-strong bg-white dark:bg-paper hover:border-gold hover:bg-amber-50/40 dark:hover:bg-amber-950/20' => ! $main && ! $other,
    ]) }}>
    <span @class([
        'shrink-0 w-8 h-8 mt-0.5 rounded-sm inline-flex items-center justify-center',
        'bg-cinnabar text-on-cinnabar' => $main,
        'bg-amber-50 dark:bg-amber-950/40 text-cinnabar' => ! $main,
    ])><x-suggest.icon :name="$icon" /></span>
    <span class="min-w-0">
        <span class="block font-bold text-ink leading-relaxed">{{ $title }}</span>
        @if($example !== '')
            <span class="block mt-0.5 text-xs text-muted leading-relaxed">{{ $example }}</span>
        @endif
    </span>
</button>
