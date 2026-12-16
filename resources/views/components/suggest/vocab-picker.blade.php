@props(['inputClass', 'tone' => 'amber'])
{{-- Names from one of the site's lists (a work's subjects and languages, a copy's scripts), chosen rather than typed;
     one the list lacks may be proposed as new (step 14.682). Inside <x-suggest.desk>: reads `field.vocab` and binds the
     form's `value` (resources/js/vocab-picker.js). --}}
@php
    $hover = $tone === 'emerald' ? 'bg-emerald-50 dark:bg-emerald-950/40' : 'bg-amber-50 dark:bg-amber-950/40';
@endphp
<div x-data="vocabPicker()" x-modelable="text" x-model="value" @click.outside="open = false" class="relative space-y-2" data-vocab-picker>
    <div class="flex flex-wrap gap-1.5" x-show="chosen.length">
        <template x-for="(name, i) in chosen" :key="name">
            <span class="inline-flex items-center gap-1 ps-2.5 pe-1 py-0.5 rounded-sm border text-[14px]"
                :class="isNew(name) ? 'border-dashed border-amber-500 bg-amber-50 dark:bg-amber-950/40' : 'border-line-strong bg-paper'" data-vocab-chosen>
                <span class="font-bold text-ink" x-text="label(name)"></span>
                <span x-show="isNew(name)" class="text-[11px] text-amber-700 dark:text-amber-400">{{ __('(تازه)') }}</span>
                <button type="button" @click="remove(i)" class="inline-flex items-center justify-center w-5 h-5 rounded-sm text-muted hover:text-cinnabar hover:bg-cinnabar/10 cursor-pointer"
                    :aria-label="'{{ __('برداشتن «:name»') }}'.replace(':name', label(name))">×</button>
            </span>
        </template>
    </div>
    <input type="text" x-ref="search" x-model="query" autocomplete="off" role="combobox" :aria-expanded="open"
        @focus="open = true" @input="open = true; active = 0"
        @keydown.enter.prevent="enter()" @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)"
        @keydown.backspace="query === '' && chosen.length && remove(chosen.length - 1)"
        @keydown.escape="if (open) { open = false; $event.stopPropagation() }"
        class="{{ $inputClass }}" placeholder="{{ __('بنویسید تا در فهرست بیابید، یا از فهرست برگزینید') }}">
    <ul x-show="open && (matches.length || canPropose)" x-cloak role="listbox"
        class="absolute z-10 inset-x-0 mt-1 max-h-64 overflow-y-auto rounded-sm border border-line-strong bg-white dark:bg-paper shadow-xl">
        <template x-for="(item, i) in matches" :key="item.name">
            <li><button type="button" @click="add(item.name)" @mouseenter="active = i" role="option" :aria-selected="active === i"
                class="w-full text-start px-3 py-2 flex justify-between gap-2 cursor-pointer" :class="active === i && '{{ $hover }}'">
                <span class="font-bold text-ink" x-text="item.label"></span>
                <span class="text-muted text-[12px] shrink-0" x-show="item.hint" x-text="item.hint"></span>
            </button></li>
        </template>
        <li x-show="canPropose"><button type="button" @click="add(query.trim())" data-vocab-propose
            class="w-full text-start px-3 py-2 border-t border-line text-cinnabar font-bold hover:bg-amber-50 dark:hover:bg-amber-950/40 cursor-pointer"
            x-text="'{{ __('«:name» در فهرست نیست؛ آن را تازه پیشنهاد می‌کنم') }}'.replace(':name', query.trim())"></button></li>
    </ul>
    <p class="text-xs text-muted">
        @if($tone === 'emerald' && app()->getLocale() === config('locales.default'))
            {{-- the reviewer's own edit in place: a new name is added to the list at once --}}
            {{ __('از فهرست برگزینید. نامی که در فهرست نیست، با ذخیره به فهرست سایت افزوده می‌شود.') }}
        @elseif($tone === 'emerald')
            {{-- ...but not on a page of another language, since the list keeps the Persian name --}}
            {{ __('از فهرست برگزینید. نام تازه را در صفحۀ فارسی بیفزایید، چون فهرست سایت نام فارسی را نگه می‌دارد.') }}
        @else
            {{ __('از فهرست برگزینید. اگر آنچه می‌خواهید در فهرست نیست، نامش را بنویسید و پیشنهادش کنید؛ داور دربارۀ افزودنش تصمیم می‌گیرد.') }}
        @endif
    </p>
</div>
