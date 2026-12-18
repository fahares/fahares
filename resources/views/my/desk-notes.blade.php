{{-- The desk's notes tab (step 14.561): a box to write a note, then the notes, pinned first, each with the records it
     links to and the projects it is in (step 14.564). Written, edited, pinned, linked and deleted without reloading, through the desk's `request`. The list
     is the page's notes as `Note::toDesk()` gives them. --}}
@php
    use App\Support\Num;
    $notesUrl = \App\Support\Locales::to('/my/desk/notes');
@endphp
<div class="space-y-4" data-desk-notes
     x-data="{
        notes: @js($notes->getCollection()->map->toDesk()->values()),
        draft: { title: '', body: '' }, busy: false,
        editing: null, edit: { title: '', body: '' }, open: {},
        picking: null, pickQ: '', picks: [], pickTimer: null, filing: null,
        url(n, tail = '') { return @js($notesUrl) + '/' + n.id + tail },
        put(note) {
            const i = this.notes.findIndex(x => x.id === note.id);
            i < 0 ? this.notes.unshift(note) : this.notes.splice(i, 1, note);
            this.notes.sort((a, b) => (b.pinned - a.pinned));
        },
        async create() {
            if (this.busy || ! this.draft.body.trim()) return;
            this.busy = true;
            try { this.put(await this.request(@js(route('desk.notes.store')), 'POST', this.draft)); this.draft = { title: '', body: '' } } catch (e) {}
            this.busy = false;
        },
        startEdit(n) { this.editing = n.id; this.edit = { title: n.title ?? '', body: n.body, tags: (n.tags ?? []).join('، ') } },
        async save(n) {
            if (! this.edit.body.trim()) return;
            try { this.put(await this.request(this.url(n), 'PATCH', this.edit)); this.editing = null } catch (e) {}
        },
        async pin(n) { try { this.put(await this.request(this.url(n), 'PATCH', { pinned: ! n.pinned })) } catch (e) {} },
        async remove(n) {
            if (! confirm('{{ __('این یادداشت پاک شود؟') }}')) return;
            try { await this.request(this.url(n), 'DELETE'); this.notes = this.notes.filter(x => x.id !== n.id) } catch (e) {}
        },
        async unlink(n, l) { try { this.put(await this.request(this.url(n, '/links/' + l.id), 'DELETE')) } catch (e) {} },
        async startPick(n) {
            this.picking = this.picking === n.id ? null : n.id; this.pickQ = '';
            if (this.picking) await this.loadPicks();
        },
        loadPicksSoon() { clearTimeout(this.pickTimer); this.pickTimer = setTimeout(() => this.loadPicks(), 250) },
        async loadPicks() {
            const q = new URLSearchParams({ q: this.pickQ });
            this.picks = await fetch(@js(route('desk.notes.picker')) + '?' + q, { headers: { Accept: 'application/json' } }).then(r => r.json()).catch(() => []);
        },
        async link(n, p) {
            try { this.put(await this.request(this.url(n, '/links'), 'POST', { type: p.type, id: p.id, page: p.page })); this.picking = null } catch (e) {}
        },
     }">

    <form class="bg-surface p-4 rounded-sm border border-line shadow-sm space-y-2" @submit.prevent="create()" data-desk-compose>
        <input type="text" x-model="draft.title" maxlength="200" placeholder="{{ __('عنوان (اختیاری)') }}"
               class="w-full rounded-lg border border-line-strong bg-paper px-3 py-1.5 text-sm text-ink">
        <textarea x-model="draft.body" rows="3" maxlength="20000" @keydown.ctrl.enter.prevent="create()" @keydown.meta.enter.prevent="create()"
                  placeholder="{{ __('یادداشت تازه… نشانی هر صفحۀ فهارس که اینجا بچسبانید، به آن رکورد پیوند می‌خورد.') }}"
                  class="w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-sm text-ink leading-relaxed"></textarea>
        <div class="flex items-center gap-2">
            <span class="text-[10px] text-muted">{{ __('Ctrl+Enter برای ذخیره') }}</span>
            <button type="submit" :disabled="busy || ! draft.body.trim()" class="ms-auto px-4 py-1.5 rounded-full bg-cinnabar text-white text-xs font-bold disabled:opacity-50">{{ __('ذخیرۀ یادداشت') }}</button>
        </div>
    </form>

    @if($noteTotal)
        <form method="get" action="{{ route('desk') }}" class="flex flex-wrap items-center gap-2 text-xs">
            <input type="hidden" name="tab" value="notes">
            @if($filters['tag'])<input type="hidden" name="tag" value="{{ $filters['tag'] }}">@endif
            <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="{{ __('جستجو در یادداشت‌ها و رکوردهای آن‌ها') }}"
                   class="flex-1 min-w-[12rem] rounded-full border border-line-strong bg-surface px-3 py-1.5 text-sm text-ink">
            <button class="px-3 py-1.5 rounded-full bg-cinnabar text-white font-bold">{{ __('جستجو') }}</button>
            <a href="{{ route('desk.notes.export') }}" class="ms-auto text-muted hover:text-cinnabar" title="{{ __('همۀ یادداشت‌ها در یک پروندۀ متنی') }}">{{ __('خروجی متنی') }}</a>
        </form>
        <x-desk-tags :tags="$tagList" :current="$filters['tag']" :url="fn ($tag) => route('desk', array_filter(['tab' => 'notes', 'q' => $filters['q'], 'tag' => $tag]))" />
    @endif

    <ul class="space-y-3" data-desk-note-list>
        <template x-for="n in notes" :key="n.id">
            <li class="bg-surface p-4 rounded-sm border shadow-sm" :class="n.pinned ? 'border-gold' : 'border-line'" data-note-row
                @projects-changed="n.projects = $event.detail">
                <div class="flex items-start gap-3">
                    <div class="min-w-0 flex-1 space-y-1.5">
                        <p class="text-[11px] text-muted">
                            <span x-show="n.pinned" class="text-cinnabar font-bold">{{ __('سنجاق‌شده ·') }} </span><span x-text="n.updated"></span>
                            {{-- public on a source's text (step 14.582) --}}
                            <template x-if="n.public"><span data-note-public> · <b :class="n.public === 'published' ? 'text-emerald-700' : (n.public === 'rejected' ? 'text-red-700' : 'text-gold')"
                                x-text="'{{ __('عمومی: :status') }}'.replace(':status', @js(collect(\App\Models\Note::PUBLIC_STATUSES)->map(fn ($l) => __($l)))[n.public])"></b><span x-show="n.public === 'rejected' && n.review_note" x-text="' (' + n.review_note + ')'"></span></span></template>
                        </p>
                        <h2 x-show="n.title && editing !== n.id" class="font-bold text-ink" x-text="n.title"></h2>
                        <div x-show="n.tags?.length && editing !== n.id" class="flex flex-wrap gap-1" data-note-tags>
                            <template x-for="t in n.tags" :key="t">
                                <a :href="@js(route('desk', ['tab' => 'notes', 'tag' => '__T__'])).replace('__T__', encodeURIComponent(t))" class="px-2 py-0.5 rounded-full bg-paper border border-line text-[11px] text-muted hover:text-cinnabar" x-text="'#' + t"></a>
                            </template>
                        </div>
                        <div x-show="editing !== n.id" class="text-sm text-ink leading-loose break-words cursor-text"
                             :class="open[n.id] ? '' : 'line-clamp-6'" x-html="n.html" @dblclick="startEdit(n)"></div>
                        <button type="button" x-show="editing !== n.id && n.body.length > 400" class="text-[11px] text-muted hover:text-cinnabar"
                                @click="open[n.id] = ! open[n.id]" x-text="open[n.id] ? '{{ __('کوتاه‌تر') }}' : '{{ __('بیشتر') }}'"></button>
                        <form x-show="editing === n.id" x-cloak class="space-y-2" @submit.prevent="save(n)">
                            <input type="text" x-model="edit.title" maxlength="200" placeholder="{{ __('عنوان (اختیاری)') }}" class="w-full rounded-lg border border-line-strong bg-paper px-3 py-1.5 text-sm text-ink">
                            <input type="text" x-model="edit.tags" maxlength="400" placeholder="{{ __('برچسب‌ها، با ویرگول جدا') }}" data-note-tags-input
                                   class="w-full rounded-lg border border-line-strong bg-paper px-3 py-1.5 text-xs text-ink">
                            <textarea x-model="edit.body" rows="6" maxlength="20000" @keydown.ctrl.enter.prevent="save(n)" @keydown.meta.enter.prevent="save(n)" @keydown.escape.stop="editing = null"
                                      class="w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-sm text-ink leading-relaxed"></textarea>
                            <div class="flex gap-2 justify-end text-xs">
                                <button type="button" class="px-3 py-1 text-muted hover:text-ink" @click="editing = null">{{ __('انصراف') }}</button>
                                <button class="px-4 py-1 rounded-full bg-cinnabar text-white font-bold">{{ __('ذخیره') }}</button>
                            </div>
                        </form>
                        {{-- the piece of a source's text the note is on (step 14.570) --}}
                        <template x-for="l in n.links.filter(l => l.quote)" :key="'q' + l.id">
                            <blockquote class="border-s-2 ps-2 text-xs font-lotus leading-6" :class="l.lost ? 'border-line-strong text-muted' : 'border-gold text-ink'" data-note-quote>
                                <a :href="l.url ? l.url + '#note-' + n.id : null" class="hover:text-cinnabar" x-text="'«' + (l.quote.length > 220 ? l.quote.slice(0, 220) + '…' : l.quote) + '»'"></a>
                                <span x-show="l.lost" class="block text-[11px] text-red-700">{{ __('این تکه در متن تازۀ صفحه پیدا نشد.') }}</span>
                            </blockquote>
                        </template>
                        <div x-show="n.projects.length" class="flex flex-wrap gap-1 pt-1">
                            <template x-for="p in n.projects" :key="p.id">
                                <a :href="@js(\App\Support\Locales::to('/my/desk/projects')) + '/' + p.id" class="px-2 py-0.5 rounded-full border border-gold/60 text-[11px] text-ink hover:text-cinnabar" x-text="'{{ __('پروژه: :title') }}'.replace(':title', () => p.title)"></a>
                            </template>
                        </div>
                        <div x-show="n.links.length" class="flex flex-wrap items-center gap-1.5 pt-1">
                            <template x-for="l in n.links" :key="l.id">
                                <span class="inline-flex items-center gap-1 rounded-full border border-line-strong bg-paper ps-2.5 pe-1 py-0.5 text-[11px]">
                                    <span class="text-muted" x-text="l.type"></span>
                                    <template x-if="l.url"><a :href="l.url" class="text-ink hover:text-cinnabar font-bold" x-text="l.title"></a></template>
                                    <template x-if="! l.url"><span class="text-muted line-through" x-text="l.title || '{{ __('رکورد') }}'" title="{{ __('این رکورد دیگر در فهارس نیست') }}"></span></template>
                                    <button type="button" class="w-4 h-4 rounded-full text-muted hover:text-red-600 leading-none" @click="unlink(n, l)"
                                            :title="l.origin === 'text' ? '{{ __('برداشتن پیوند (تا نشانی در متن است، برمی‌گردد)') }}' : '{{ __('برداشتن پیوند') }}'">×</button>
                                </span>
                            </template>
                        </div>
                    </div>
                    <div class="flex flex-col items-end gap-1 text-[11px] shrink-0">
                        <button type="button" class="text-muted hover:text-cinnabar" @click="pin(n)" x-text="n.pinned ? '{{ __('برداشتن سنجاق') }}' : '{{ __('سنجاق') }}'"></button>
                        <button type="button" class="text-muted hover:text-cinnabar" @click="startEdit(n)">{{ __('ویرایش') }}</button>
                        <button type="button" class="text-muted hover:text-cinnabar" @click="startPick(n)">{{ __('پیوند به…') }}</button>
                        <button type="button" class="text-muted hover:text-cinnabar" @click="filing = filing === n.id ? null : n.id">{{ __('پروژه…') }}</button>
                        <button type="button" class="text-muted hover:text-red-600" @click="remove(n)">{{ __('پاک کردن') }}</button>
                    </div>
                </div>
                <template x-if="filing === n.id">
                    <div class="mt-3 rounded-lg border border-line bg-paper p-3"><x-project-picker kind="note" id-expr="n.id" /></div>
                </template>
                <div x-show="picking === n.id" x-cloak class="mt-3 rounded-lg border border-line bg-paper p-3 space-y-2" data-note-picker>
                    <input type="search" x-model="pickQ" @input="loadPicksSoon()" placeholder="{{ __('از بازدیدهای اخیر و نشان‌ها') }}"
                           class="w-full rounded-full border border-line-strong bg-surface px-3 py-1.5 text-sm text-ink">
                    <ul class="max-h-56 overflow-y-auto divide-y divide-line text-sm">
                        <template x-for="p in picks" :key="p.key">
                            <li><button type="button" class="w-full text-start flex items-center gap-2 px-1 py-1.5 hover:text-cinnabar" @click="link(n, p)">
                                <span class="text-[10px] text-muted shrink-0 w-16" x-text="p.label"></span>
                                <span class="truncate" x-text="p.title"></span>
                                <span class="ms-auto text-[10px] text-muted shrink-0" x-text="p.from"></span>
                            </button></li>
                        </template>
                        <li x-show="! picks.length" class="py-2 text-xs text-muted">{{ __('چیزی نیافتم. صفحۀ رکورد را ببینید یا نشانی‌اش را در متن یادداشت بچسبانید.') }}</li>
                    </ul>
                </div>
            </li>
        </template>
        <li x-show="! notes.length" class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">
            @if($filters['q'])
                {{ __('یادداشتی با این جستجو یافت نشد.') }} <a href="{{ route('desk') }}" class="text-cinnabar hover:underline">{{ __('همۀ یادداشت‌ها') }}</a>
            @else
                {{ __('هنوز یادداشتی ننوشته‌اید. همین بالا بنویسید، یا در صفحۀ هر رکورد دکمۀ «یادداشت» را بزنید.') }}
            @endif
        </li>
    </ul>

    {{ $notes->links() }}
</div>
