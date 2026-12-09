@props(['context' => 'settings'])
{{-- Browser notifications (backlog item 25): on the settings page a switch for this browser; elsewhere a soft invite
     that never asks the browser by itself and does not return once closed. Nothing renders without VAPID keys. --}}
@if(config('webpush.vapid.public_key'))
<div x-data="webPush(@js($context))" x-cloak>
    @if($context === 'settings')
        <div class="bg-surface rounded-sm border border-line p-4 text-sm space-y-2">
            <template x-if="needsHomeScreen">
                <p class="text-muted">{{ __('در آیفون و آیپد، اعلان مرورگر فقط وقتی کار می‌کند که فهارس را با «Share ← Add to Home Screen» به صفحۀ اصلی بیفزایید و از همان‌جا باز کنید.') }}</p>
            </template>
            <template x-if="!needsHomeScreen && !supported">
                <p class="text-muted">{{ __('این مرورگر اعلان مرورگر را پشتیبانی نمی‌کند.') }}</p>
            </template>
            <template x-if="supported && !needsHomeScreen">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-ink" x-text="subscribed ? '{{ __('اعلان مرورگر در این مرورگر فعال است. ستون «مرورگر» در جدول زیر تعیین می‌کند کدام اعلان‌ها بیاید.') }}' : (permission === 'denied' ? '{{ __('این مرورگر اجازۀ اعلان را برای فهارس بسته است؛ از تنظیمات سایت در مرورگر بازش کنید.') }}' : '{{ __('اعلان مرورگر هنوز در این مرورگر فعال نیست. تیک ستون «مرورگر» فقط پس از زدن این دکمه اثر دارد.') }}')"></p>
                    <button type="button" x-show="subscribed" @click="test()" :disabled="busy"
                        class="px-4 py-2 rounded-sm text-sm font-bold border border-line hover:bg-paper transition">{{ __('اعلان آزمایشی') }}</button>
                    <button type="button" x-show="permission !== 'denied' || subscribed" @click="subscribed ? disable() : enable()" :disabled="busy"
                        class="px-4 py-2 rounded-sm text-sm font-bold border border-line hover:bg-paper transition" x-text="subscribed ? '{{ __('خاموش‌کردن در این مرورگر') }}' : '{{ __('فعال‌سازی در این مرورگر') }}'"></button>
                </div>
            </template>
            <p x-show="message" class="text-xs text-muted" x-text="message"></p>
        </div>
    @else
        <div x-show="invite || message" class="flex items-start gap-3 p-3 rounded-sm border border-line bg-paper text-sm">
            <p class="flex-1 text-ink" x-text="message || @js($context === 'suggest' ? __('می‌خواهید وقتی پیشنهادتان داوری شد، در همین مرورگر خبردار شوید؟') : __('اعلان مرورگر: پیشنهادهای تازه را بی‌آنکه پنل باز باشد، در همین مرورگر ببینید.'))"></p>
            <button type="button" x-show="invite" @click="enable()" :disabled="busy" class="px-3 py-1.5 bg-cinnabar text-on-cinnabar rounded-sm text-xs font-bold hover:opacity-90">{{ __('بله، خبرم کنید') }}</button>
            <button type="button" x-show="invite" @click="dismiss()" class="text-muted hover:text-ink text-lg leading-none" aria-label="{{ __('بستن') }}">&times;</button>
        </div>
    @endif
</div>
@endif
