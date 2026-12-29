{{-- The desk's own question to its user (step 14.876): sent as site feedback of the kind «idea», marked with the
     desk's section, so the answers stand together in the panel's desk report. --}}
<section class="bg-surface p-4 sm:p-5 rounded-sm border border-line shadow-sm space-y-2" data-desk-question
     x-data="{
        message: '', busy: false, done: '', error: '',
        async submit() {
            if (this.busy || ! this.message.trim()) return;
            this.busy = true; this.error = '';
            const res = await fetch(@js(route('feedback.store')), { method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) },
                body: JSON.stringify({ category: 'idea', section: @js(\App\Support\DeskUsage::FEEDBACK_SECTION), message: this.message,
                    page_url: location.pathname + location.search, page_title: document.title }) }).catch(() => null);
            const data = await res?.json().catch(() => null);
            if (res?.ok) { this.done = data?.message ?? ''; this.message = ''; }
            else this.error = data?.errors?.message?.[0] ?? '{{ __('ارسال نشد؛ دوباره بکوشید.') }}';
            this.busy = false;
        },
     }">
    <label for="desk-question" class="block text-sm font-bold text-ink">{{ __('چه چیزی در میز کار کم است یا کار را سخت می‌کند؟') }}</label>
    <form x-show="! done" @submit.prevent="submit()" class="space-y-2">
        <textarea id="desk-question" x-model="message" rows="2" maxlength="5000" placeholder="{{ __('با یک یا دو جمله بنویسید؛ پاسخ شما را مدیر سایت می‌خواند.') }}"
                  class="w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-sm text-ink leading-relaxed"></textarea>
        <div class="flex items-center gap-3" x-show="message.trim()" x-cloak>
            <button :disabled="busy" class="px-4 py-1.5 rounded-full bg-cinnabar text-white text-xs font-bold disabled:opacity-50">{{ __('ارسال') }}</button>
        </div>
        <p x-show="error" x-cloak x-text="error" class="text-xs text-red-600" role="alert"></p>
    </form>
    <p x-show="done" x-cloak x-text="done" class="text-sm text-emerald-700" role="status"></p>
</section>
