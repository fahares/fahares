@props([
    // What the machine did, shown on hover, focus or tap
    'text' => __('این داده را هوشواره به‌طور خودکار استخراج کرده و هنوز به دست انسان بازبینی نشده است.'),
    // The detail of the `suggest-field` event that opens the suggestion desk of a record page; null hides the link
    'report' => null,
    'reportLabel' => __('گزارش نادرستی'),
    // Review on the page (backlog item 59): ['key' => one name for every badge and element of the same datum,
    // 'verify' => url, 'reject' => url]. Only users with catalog_refs.review see «درست است» and «نادرست است»;
    // elements marked data-machine-item="{key}" are dimmed after a rejection, then hidden. See resources/js/machine-review.js.
    'review' => null,
])
@php $review = $review && auth()->user()?->can('catalog_refs.review') ? $review + ['csrf' => csrf_token()] : null; @endphp
{{-- ⓘ beside data produced automatically and not yet reviewed (backlog item 51): references matched by shelfmark,
     and later the bibliography links and related works. The note opens under the badge toward the page's start, moved
     back inside the screen where the badge sits near an edge (x, from the badge's own left edge). Hover, focus or a tap shows the note (a tap also fires mouseenter, so it never toggles); a tap or click outside, or Esc, hides it. --}}
<span x-data="{ open: false, timer: null, x: 0, show() { clearTimeout(this.timer); const r = this.$el.getBoundingClientRect(), w = Math.min(256, innerWidth * 0.8); this.x = Math.min(Math.max(r.right - w, 8), innerWidth - 8 - w) - r.left; this.open = true }, hide() { this.timer = setTimeout(() => this.open = false, 150) } }"
    @if($review) x-show="$store.machineReview.awaiting(@js($review['key']))" data-machine-badge="{{ $review['key'] }}" @endif
    @mouseenter="show()" @mouseleave="hide()" @keydown.escape.stop="open = false" @click.outside="open = false" @focusout="$el.contains($event.relatedTarget) || hide()"
    {{ $attributes->class('relative inline-flex align-middle') }}>
    <button type="button" @click="show()" @focus="show()" :aria-expanded="open.toString()"
        class="inline-flex items-center justify-center w-5 h-5 rounded-full text-sky-700 dark:text-sky-300 hover:bg-sky-50 dark:hover:bg-sky-950/40 transition cursor-pointer"
        aria-label="{{ __('استخراج خودکار، بازبینی‌نشده') }}">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke-width="2"/><path stroke-linecap="round" stroke-width="2" d="M12 11v5M12 8h.01"/></svg>
    </button>
    <span x-show="open" x-cloak x-transition.opacity role="tooltip" :style="{ left: x + 'px' }"
        class="absolute z-30 top-full mt-1 w-64 max-w-[80vw] p-3 rounded-lg border border-sky-200 dark:border-sky-800 bg-surface shadow-lg text-xs leading-6 text-ink font-normal text-right whitespace-normal">
        {{ $text }}
        @if($review)
            <span class="flex gap-2 mt-2" data-machine-review>
                <button type="button" @click="open = false; $store.machineReview.send(@js($review), 'verify')" :disabled="$store.machineReview.busy"
                    class="flex-1 px-2 py-1 rounded-md border border-emerald-600/40 bg-emerald-50 dark:bg-emerald-950/40 text-emerald-800 dark:text-emerald-300 font-bold hover:bg-emerald-100 dark:hover:bg-emerald-900/50 disabled:opacity-50 cursor-pointer">{{ __('درست است') }}</button>
                <button type="button" @click="open = false; $store.machineReview.send(@js($review), 'reject')" :disabled="$store.machineReview.busy"
                    class="flex-1 px-2 py-1 rounded-md border border-red-600/40 bg-red-50 dark:bg-red-950/40 text-red-800 dark:text-red-300 font-bold hover:bg-red-100 dark:hover:bg-red-900/50 disabled:opacity-50 cursor-pointer">{{ __('نادرست است') }}</button>
            </span>
        @endif
        @if($report)
            <button type="button" @click="open = false; $dispatch('suggest-field', @js($report))"
                class="block mt-1.5 font-bold text-cinnabar hover:underline cursor-pointer">{{ $reportLabel }}</button>
        @endif
    </span>
</span>
