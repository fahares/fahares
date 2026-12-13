@props(['path', 'title', 'qrTitle' => null])
{{-- The short permanent link of a record (/w/…, /m/…, /p/…) with a copy button, and a QR button when the page has its
     own QR dialog (qrTitle given; the button calls the page's openQrModal()). Shared by the pages of a work, a copy and a
     person (step 14.668). --}}
@php $url = url($path); @endphp
<div class="inline-flex items-center gap-1 p-1 ps-2.5 rounded-sm bg-surface border border-line text-xs" data-permalink
    x-data="{
        copied: false,
        copy() {
            const done = () => { this.copied = true; setTimeout(() => { this.copied = false; }, 2500); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(@js($url)).then(done);
            } else {
                const ta = document.createElement('textarea');
                ta.value = @js($url);
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                done();
            }
        },
    }">
    <span class="text-muted select-none hidden sm:inline">{{ __('پیوند کوتاه:') }}</span>
    <a href="{{ $url }}" class="font-mono text-[11px] font-bold text-ink px-1.5 hover:text-cinnabar transition" dir="ltr" title="{{ $title }}">{{ $path }}</a>
    <button type="button" @click="copy()"
        class="relative p-1.5 rounded-sm text-muted hover:text-cinnabar transition cursor-pointer" title="{{ __('رونوشت پیوند کوتاه') }}">
        <svg x-show="! copied" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" /></svg>
        <svg x-show="copied" x-cloak class="w-3.5 h-3.5 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" /></svg>
        <span x-show="copied" x-cloak x-transition class="absolute -bottom-8 left-1/2 -translate-x-1/2 whitespace-nowrap px-2 py-0.5 rounded-sm bg-ink text-paper text-[10px] font-bold z-30 pointer-events-none">{{ __('رونوشت شد') }}</span>
    </button>
    @if($qrTitle)
        <button type="button" @click="openQrModal()" class="p-1.5 rounded-sm text-muted hover:text-cinnabar transition cursor-pointer" title="{{ $qrTitle }}">
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z" /></svg>
        </button>
    @endif
</div>
