@props(['type' => null])
{{-- The one way into contributing on a record page (step 14.156): «مشارکت در این صفحه» opens the suggestion window,
     which asks what the reader wants to say: fix a value (suggestion mode: every ✎ strong, the empty fields shown), add a
     note or a source, or say something about the whole record (step 14.603, <x-suggest.desk>). Guests use it like anyone;
     the sign-in comes when the form is sent. Once the button scrolls away, a round copy floats in the corner; the first
     visit also shows a hint that goes by itself (backlog item 92). $type: the record's type --}}
<span x-data="suggestToggle" class="relative inline-flex">
    <button x-ref="inline"
        @click="contribute()" type="button" aria-haspopup="dialog"
        :class="$store.suggest.on ? 'bg-cinnabar text-on-cinnabar border-gold' : 'border-line-strong text-ink/80 hover:border-gold hover:text-cinnabar hover:bg-white dark:hover:bg-surface'"
        {{ $attributes->merge(['class' => 'px-3.5 py-2 rounded-xl border font-semibold text-xs transition duration-200 inline-flex items-center gap-1.5 shadow-2xs cursor-pointer']) }}>
        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
        </svg>
        <span x-text="$store.suggest.on ? '{{ __('پایان اصلاح فیلدها') }}' : '{{ __('مشارکت در این صفحه') }}'">{{ __('مشارکت در این صفحه') }}</span>
    </button>

    <!-- One-time hint, remembered in localStorage once closed or gone by itself -->
    <span x-show="hint" x-cloak x-transition.opacity role="note"
        class="absolute top-full start-0 mt-2 z-30 w-64 p-3 pe-8 rounded-sm bg-[#221C17] text-[#F3EAD6] border border-gold/50 shadow-xl text-xs leading-relaxed">
        {{ __('هر جا ✎ می‌بینید، می‌توانید همان فیلد را اصلاح کنید. راه‌های دیگر مشارکت زیر همین دکمه است.') }}
        <button type="button" @click="dismissHint()" class="absolute top-1.5 end-1.5 w-6 h-6 inline-flex items-center justify-center rounded-sm hover:bg-white/10 cursor-pointer" title="{{ __('بستن') }}" aria-label="{{ __('بستن راهنما') }}">✕</button>
    </span>

    <!-- Floating copy while the button is out of view; the suggestion-mode banner of the desk replaces it -->
    <template x-teleport="body">
        <span x-show="away && !$store.suggest.on" x-cloak x-transition.opacity class="fixed bottom-4 end-4 z-30">
            <button type="button" @click="contribute()" aria-haspopup="dialog"
                class="w-12 h-12 rounded-full bg-cinnabar text-on-cinnabar border border-gold shadow-xl inline-flex items-center justify-center cursor-pointer hover:opacity-90 transition"
                title="{{ __('مشارکت در این صفحه') }}" aria-label="{{ __('مشارکت در این صفحه') }}">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
            </button>
        </span>
    </template>
</span>
