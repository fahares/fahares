@props(['record', 'page' => 0])
{{-- The bookmark button of a record's header and of a source page (step 14.551, backlog item 101). For a signed-in
     reader: a click adds or removes the bookmark without reloading, and a bookmark gets a folder here; beside it the
     «یادداشت» button opens the quick note (`x-quick-note`) on this record, with the number of the reader's notes on
     it, and the page counts as a recent view (step 14.561). Three small queries. A guest's click goes through the
     sign-in and comes back with `#bookmark`, which adds it. --}}
@php
    $page = (int) $page;
    $type = $record ? \App\Models\Bookmark::typeOf($record, $page) : null;
    $user = auth()->user();
    $mark = $type && $user ? \App\Models\Bookmark::where('user_id', $user->id)->where('bookmarkable_type', $record::class)
        ->where('bookmarkable_id', $record->getKey())->where('page', $page)->first(['id', 'folder']) : null;
    $row = $type && $user ? \App\Models\Bookmark::describe($record, $page) : null;
    $noteCount = $row ? \App\Models\NoteLink::where('user_id', $user->id)->where('linkable_type', $record::class)
        ->where('linkable_id', $record->getKey())->where('page', $page)->count() : 0;
    if ($row) {
        \App\Models\RecentView::record($user, $record, $page, $row['title']);
    }
    $icon = 'M5 4a2 2 0 012-2h10a2 2 0 012 2v17l-7-4-7 4V4z';
@endphp
@if($type && ! $user)
    <a href="{{ route('desk.add', ['type' => $type, 'id' => $record->getKey(), 'page' => $page ?: null]) }}" rel="nofollow"
       {{ $attributes->merge(['class' => 'inline-flex items-center gap-1.5 px-3 py-1 rounded-full border border-line-strong text-xs text-muted hover:border-gold hover:text-cinnabar transition']) }}
       title="{{ __('برای نشان‌گذاری وارد شوید') }}" data-bookmark>
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}"/></svg>
        <span>{{ __('نشان بگذار') }}</span>
    </a>
@elseif($type)
    @if($row)<span hidden data-desk-context data-type="{{ $type }}" data-id="{{ $record->getKey() }}" data-page="{{ $page ?: '' }}" data-title="{{ $row['title'] . ($type === 'source-page' ? '، ' . $row['sub'] : '') }}"></span>@endif
    <div {{ $attributes->merge(['class' => 'relative inline-flex items-center gap-1']) }} data-bookmark
         x-data="{
            on: @js((bool) $mark), busy: false, open: false, saved: false,
            id: @js($mark?->id), folder: @js($mark?->folder ?? ''), folders: null, notes: @js($noteCount),
            csrf: @js(csrf_token()),
            init() {
                if (location.hash === '#bookmark') {
                    history.replaceState(null, '', location.pathname + location.search);
                    if (! this.on) this.toggle();
                }
            },
            async send(url, method, body) {
                const res = await fetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf }, body: body ? JSON.stringify(body) : null });
                if (! res.ok) throw new Error(res.status);
                return res.json();
            },
            async toggle() {
                if (this.busy) return;
                this.busy = true;
                try {
                    if (this.on) {
                        await this.send(@js(url('/my/desk/bookmarks')) + '/' + this.id, 'DELETE');
                        this.on = false; this.open = false; this.id = null; this.folder = '';
                    } else {
                        const b = await this.send(@js(route('desk.bookmarks.store')), 'POST', { type: @js($type), id: @js($record->getKey()), page: @js($page ?: null) });
                        Object.assign(this, { on: true, id: b.id, folder: b.folder ?? '' });
                    }
                } catch (e) { alert('{{ __('نشان ذخیره نشد؛ دوباره بکوشید.') }}'); }
                this.busy = false;
            },
            async details() {
                this.open = ! this.open;
                if (this.open && this.folders === null) {
                    this.folders = await fetch(@js(route('desk.folders')), { headers: { Accept: 'application/json' } }).then(r => r.json()).catch(() => []);
                }
            },
            async save() {
                this.busy = true;
                try {
                    const b = await this.send(@js(url('/my/desk/bookmarks')) + '/' + this.id, 'PATCH', { folder: this.folder });
                    this.folder = b.folder ?? '';
                    if (this.folder && ! this.folders.includes(this.folder)) this.folders.push(this.folder);
                    this.saved = true; setTimeout(() => { this.saved = false; this.open = false }, 900);
                } catch (e) { alert('{{ __('پوشه ذخیره نشد؛ دوباره بکوشید.') }}'); }
                this.busy = false;
            },
         }" @desk-note-count.window="notes = $event.detail">
        <button type="button" @click="toggle()" :disabled="busy" :aria-pressed="on.toString()"
                class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full border text-xs transition disabled:opacity-60"
                :class="on ? 'border-gold bg-gold/10 text-cinnabar font-bold' : 'border-line-strong text-muted hover:border-gold hover:text-cinnabar'"
                :title="on ? '{{ __('برداشتن نشان از میز کار') }}' : '{{ __('افزودن به میز کار') }}'">
            <svg class="w-3.5 h-3.5" :fill="on ? 'currentColor' : 'none'" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}"/></svg>
            <span x-text="on ? '{{ __('نشان‌شده') }}' : '{{ __('نشان بگذار') }}'">{{ $mark ? __('نشان‌شده') : __('نشان بگذار') }}</span>
        </button>
        <button type="button" x-show="on" x-cloak @click="details()" class="px-2 py-1 rounded-full text-[11px] text-muted hover:text-cinnabar transition"
                :class="folder && 'text-ink'" title="{{ __('پوشۀ این نشان') }}">
            <span x-text="folder ? '📁 ' + folder : '{{ __('پوشه') }}'"></span>
        </button>
        <button type="button" @click="$dispatch('quick-note')" data-note-button
                class="inline-flex items-center gap-1 px-3 py-1 rounded-full border text-xs transition border-line-strong text-muted hover:border-gold hover:text-cinnabar"
                :class="notes && 'text-ink'" title="{{ __('یادداشت روی همین صفحه (کلید n)') }}">
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487z"/></svg>
            <span>{{ __('یادداشت') }}<template x-if="notes"><span x-text="' ' + notes.toLocaleString('fa-IR')"></span></template></span>
        </button>
        <div x-show="open" x-cloak x-transition @click.outside="open = false" @keydown.escape.window="open = false"
             class="absolute top-full mt-2 left-1/2 -translate-x-1/2 z-40 w-72 p-3 rounded-xl border border-line-strong bg-surface shadow-xl text-right space-y-2">
            <label class="block text-[11px] text-muted">{{ __('پوشه') }}
                <input type="text" x-model="folder" maxlength="80" list="bookmark-folders" placeholder="{{ __('بی پوشه') }}"
                       class="mt-1 w-full rounded-lg border border-line-strong bg-paper px-2 py-1.5 text-sm text-ink">
            </label>
            <datalist id="bookmark-folders"><template x-for="f in folders || []" :key="f"><option :value="f"></option></template></datalist>
            <div class="flex items-center justify-between gap-2">
                <a href="{{ route('desk') }}" class="text-[11px] text-muted hover:text-cinnabar">{{ __('میز کار ←') }}</a>
                <button type="button" @click="save()" :disabled="busy" class="px-3 py-1 rounded-full bg-cinnabar text-white text-xs font-bold disabled:opacity-60">
                    <span x-text="saved ? '{{ __('ذخیره شد') }}' : '{{ __('ذخیره') }}'">{{ __('ذخیره') }}</span>
                </button>
            </div>
        </div>
    </div>
@endif
