@props(['kind', 'idExpr'])
{{-- Puts a bookmark or a note in the user's projects, or makes a new one (step 14.564). Its list is fetched when it is
     made, so it stands inside an `x-if` that opens it. `idExpr` is the item's id, an expression of the enclosing
     x-data. After each change it sends `projects-changed` with the projects the item is in. --}}
<div x-data="{
        list: null, fresh: '', busy: false,
        async load() {
            const q = new URLSearchParams({ type: @js($kind), id: {{ $idExpr }} });
            this.list = await fetch(@js(route('desk.projects.choices')) + '?' + q, { headers: { Accept: 'application/json' } }).then(r => r.json()).catch(() => []);
        },
        async call(url, method, body) {
            const res = await fetch(url, { method, body: JSON.stringify(body),
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) } });
            if (! res.ok) { alert('{{ __('ذخیره نشد؛ دوباره بکوشید.') }}'); throw new Error(res.status); }
            return res.json();
        },
        changed() { this.$dispatch('projects-changed', this.list.filter(p => p.in).map(p => ({ id: p.id, title: p.title }))) },
        async flip(p) {
            const r = await this.call(@js(\App\Support\Locales::to('/my/desk/projects')) + '/' + p.id + '/items', p.in ? 'DELETE' : 'POST', { type: @js($kind), id: {{ $idExpr }} });
            p.in = r.in; this.changed();
        },
        async create() {
            const title = this.fresh.trim();
            if (! title || this.busy) return;
            this.busy = true;
            try {
                const p = await this.call(@js(route('desk.projects.store')), 'POST', { title, type: @js($kind), id: {{ $idExpr }} });
                const had = this.list.find(x => x.id === p.id);
                had ? had.in = true : this.list.push({ id: p.id, title: p.title, in: true });
                this.fresh = ''; this.changed();
            } catch (e) {}
            this.busy = false;
        },
     }" x-init="load()" class="space-y-1.5 text-start" data-project-picker>
    <p class="text-[11px] text-muted">{{ __('پروژه‌ها') }}</p>
    <p x-show="list === null" class="text-xs text-muted">…</p>
    <div x-show="list && list.length" class="max-h-40 overflow-y-auto space-y-1">
        <template x-for="p in list || []" :key="p.id">
            <label class="flex items-center gap-2 text-sm text-ink cursor-pointer">
                <input type="checkbox" :checked="p.in" @change="flip(p)" class="accent-[var(--cinnabar)]">
                <span class="truncate" x-text="p.title"></span>
            </label>
        </template>
    </div>
    <form class="flex gap-1.5" @submit.prevent="create()">
        <input type="text" x-model="fresh" maxlength="120" placeholder="{{ __('پروژۀ تازه') }}"
               class="flex-1 min-w-0 rounded-lg border border-line-strong bg-paper px-2 py-1 text-sm text-ink">
        <button :disabled="busy || ! fresh.trim()" class="px-2.5 py-1 rounded-full border border-gold text-xs text-cinnabar disabled:opacity-50">{{ __('افزودن') }}</button>
    </form>
</div>
