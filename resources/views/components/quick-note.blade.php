{{-- «یادداشت سریع» (step 14.561): a signed-in reader's note from any page, by the round button or the key «n». On
     a record's page (`[data-desk-context]`, which `x-bookmark` writes) the note links to that record and the drawer
     lists the reader's earlier notes on it, fetched when it opens. Nothing is queried while it is closed. A draft
     not saved stays in the browser. --}}
<div x-data="{
        open: false, busy: false, saved: false, body: '', title: '', ctx: null, linkIt: true,
        earlier: null, count: 0, shown: null,
        csrf: @js(csrf_token()),
        init() {
            const el = document.querySelector('[data-desk-context]');
            if (el) this.ctx = { type: el.dataset.type, id: +el.dataset.id, page: +el.dataset.page || null, title: el.dataset.title };
            this.body = localStorage.getItem(this.draftKey()) ?? '';
            this.$watch('body', v => v ? localStorage.setItem(this.draftKey(), v) : localStorage.removeItem(this.draftKey()));
        },
        draftKey() { return 'fahares.quick-note' + (this.ctx ? ':' + this.ctx.type + ':' + this.ctx.id + ':' + (this.ctx.page || 0) : '') },
        key(e) {
            if (e.code !== 'KeyN') return;
            if (e.ctrlKey || e.metaKey || e.altKey || e.target.closest('input, textarea, select, [contenteditable]')) return;
            e.preventDefault(); this.show();
        },
        // what the server would not see, for the desk's use stats: only the kind of thing, no page and no text (step 14.876)
        used(event) {
            fetch(@js(route('desk.event')), { method: 'POST', keepalive: true, body: JSON.stringify({ event }),
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf } }).catch(() => null);
        },
        close() {
            if (! this.open) return;
            this.open = false;
            if (this.body.trim()) this.used('leave.note');
        },
        async show() {
            if (! this.open) this.used('open.note');
            this.open = true;
            this.$nextTick(() => this.$refs.body.focus());
            if (this.ctx && this.earlier === null) await this.loadEarlier();
        },
        async loadEarlier() {
            const q = new URLSearchParams({ type: this.ctx.type, id: this.ctx.id });
            if (this.ctx.page) q.set('page', this.ctx.page);
            const r = await fetch(@js(route('desk.notes.for')) + '?' + q, { headers: { Accept: 'application/json' } }).then(r => r.ok ? r.json() : null).catch(() => null);
            this.earlier = r?.notes ?? []; this.count = r?.count ?? 0;
        },
        async save() {
            if (this.busy || ! this.body.trim()) return;
            this.busy = true;
            try {
                const payload = { body: this.body, title: this.title };
                if (this.ctx && this.linkIt) payload.link = { type: this.ctx.type, id: this.ctx.id, page: this.ctx.page };
                const res = await fetch(@js(route('desk.notes.store')), { method: 'POST', body: JSON.stringify(payload),
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf } });
                if (! res.ok) throw new Error(res.status);
                const note = await res.json();
                this.body = ''; this.title = ''; this.saved = true; setTimeout(() => this.saved = false, 1500);
                if (this.ctx && this.linkIt) { this.earlier = [note, ...(this.earlier ?? [])]; this.count++; window.dispatchEvent(new CustomEvent('desk-note-count', { detail: this.count })); }
            } catch (e) { alert('{{ __('یادداشت ذخیره نشد؛ دوباره بکوشید.') }}'); }
            this.busy = false;
        },
     }"
     @keydown.window="key($event)" @quick-note.window="show()" @keydown.escape.window="close()" @desk-event.window="used($event.detail)"
     data-quick-note>
    <button type="button" x-show="! open" @click="show()" title="{{ __('یادداشت سریع (کلید n)') }}" aria-label="{{ __('یادداشت سریع') }}"
            class="fixed bottom-4 start-4 z-30 w-11 h-11 rounded-full bg-surface border border-line-strong shadow-lg text-muted hover:text-cinnabar hover:border-gold transition flex items-center justify-center opacity-80 hover:opacity-100 print:hidden">
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931zM19.5 7.125L16.875 4.5M18 14v4.75A2.25 2.25 0 0115.75 21H5.25A2.25 2.25 0 013 18.75V8.25A2.25 2.25 0 015.25 6H10"/></svg>
    </button>

    <section x-show="open" x-cloak x-transition.opacity.duration.150ms role="dialog" aria-label="{{ __('یادداشت سریع') }}"
             class="fixed bottom-0 start-0 sm:bottom-4 sm:start-4 z-50 w-full sm:w-[26rem] max-h-[85vh] flex flex-col rounded-t-xl sm:rounded-xl border border-line-strong bg-surface shadow-2xl text-start print:hidden">
        <header class="flex items-center gap-2 px-4 py-2.5 border-b border-line">
            <h2 class="font-bold text-sm text-ink">{{ __('یادداشت سریع') }}</h2>
            <a href="{{ route('desk') }}" class="text-[11px] text-muted hover:text-cinnabar">{{ __('میز کار ←') }}</a>
            <button type="button" @click="close()" class="ms-auto text-muted hover:text-cinnabar text-lg leading-none" aria-label="{{ __('بستن') }}">×</button>
        </header>
        <form class="p-4 space-y-2" @submit.prevent="save()">
            <template x-if="ctx">
                <label class="flex items-start gap-2 text-[11px] text-muted">
                    <input type="checkbox" x-model="linkIt" class="mt-0.5 accent-[var(--cinnabar)]">
                    <span>{!! __('پیوند به :title', ['title' => '<b class="text-ink" x-text="ctx.title"></b>']) !!}</span>
                </label>
            </template>
            <input type="text" x-model="title" maxlength="200" placeholder="{{ __('عنوان (اختیاری)') }}"
                   class="w-full rounded-lg border border-line-strong bg-paper px-2.5 py-1.5 text-sm text-ink">
            <textarea x-ref="body" x-model="body" rows="5" maxlength="20000" @keydown.ctrl.enter.prevent="save()" @keydown.meta.enter.prevent="save()"
                      placeholder="{{ __('بنویسید… نشانی هر صفحۀ فهارس که اینجا بچسبانید، به آن رکورد پیوند می‌خورد.') }}"
                      class="w-full rounded-lg border border-line-strong bg-paper px-2.5 py-2 text-sm text-ink leading-relaxed"></textarea>
            <div class="flex items-center gap-2">
                <span class="text-[10px] text-muted">{{ __('Ctrl+Enter برای ذخیره') }}</span>
                <button type="submit" :disabled="busy || ! body.trim()" class="ms-auto px-4 py-1.5 rounded-full bg-cinnabar text-white text-xs font-bold disabled:opacity-50">
                    <span x-text="saved ? '{{ __('ذخیره شد ✓') }}' : '{{ __('ذخیره') }}'">{{ __('ذخیره') }}</span>
                </button>
            </div>
        </form>
        <div x-show="ctx && count" x-cloak class="border-t border-line px-4 py-3 overflow-y-auto space-y-2" data-quick-note-earlier>
            <p class="text-[11px] text-muted">{{ __('یادداشت‌های شما روی همین صفحه:') }} <b x-text="count.toLocaleString('{{ \App\Support\JsStrings::locale() }}')"></b></p>
            <template x-for="n in earlier || []" :key="n.id">
                <article class="rounded-lg bg-paper border border-line px-3 py-2 text-sm">
                    <button type="button" class="w-full text-start flex items-center gap-2" @click="shown = shown === n.id ? null : n.id">
                        <span class="font-bold text-ink truncate" x-text="n.heading"></span>
                        <span class="ms-auto text-[10px] text-muted shrink-0" x-text="n.updated"></span>
                    </button>
                    <div x-show="shown === n.id" class="mt-1.5 text-ink leading-relaxed break-words" x-html="n.html"></div>
                </article>
            </template>
            <a x-show="count > (earlier || []).length" href="{{ route('desk') }}" class="block text-[11px] text-cinnabar hover:underline">{{ __('همه در میز کار') }}</a>
        </div>
    </section>
</div>
