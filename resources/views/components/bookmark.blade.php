@props(['record', 'page' => 0])
{{-- The bookmark button of a record's header and of a source page (step 14.551, backlog item 101). One query for a
     signed-in reader; a click adds or removes the bookmark without reloading, and a bookmark gets a private note and
     a folder here. A guest's click goes through the sign-in and comes back with `#bookmark`, which adds it. --}}
@php
    $page = (int) $page;
    $type = $record ? \App\Models\Bookmark::typeOf($record, $page) : null;
    $user = auth()->user();
    $mark = $type && $user ? \App\Models\Bookmark::where('user_id', $user->id)->where('bookmarkable_type', $record::class)
        ->where('bookmarkable_id', $record->getKey())->where('page', $page)->first(['id', 'note', 'folder']) : null;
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
    <div {{ $attributes->merge(['class' => 'relative inline-flex items-center gap-1']) }} data-bookmark
         x-data="{
            on: @js((bool) $mark), busy: false, open: false, saved: false,
            id: @js($mark?->id), note: @js($mark?->note ?? ''), folder: @js($mark?->folder ?? ''), folders: null,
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
                        this.on = false; this.open = false; this.id = null; this.note = ''; this.folder = '';
                    } else {
                        const b = await this.send(@js(route('desk.bookmarks.store')), 'POST', { type: @js($type), id: @js($record->getKey()), page: @js($page ?: null) });
                        Object.assign(this, { on: true, id: b.id, note: b.note ?? '', folder: b.folder ?? '' });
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
                    const b = await this.send(@js(url('/my/desk/bookmarks')) + '/' + this.id, 'PATCH', { note: this.note, folder: this.folder });
                    this.note = b.note ?? ''; this.folder = b.folder ?? '';
                    if (this.folder && ! this.folders.includes(this.folder)) this.folders.push(this.folder);
                    this.saved = true; setTimeout(() => { this.saved = false; this.open = false }, 900);
                } catch (e) { alert('{{ __('یادداشت ذخیره نشد؛ دوباره بکوشید.') }}'); }
                this.busy = false;
            },
         }">
        <button type="button" @click="toggle()" :disabled="busy" :aria-pressed="on.toString()"
                class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full border text-xs transition disabled:opacity-60"
                :class="on ? 'border-gold bg-gold/10 text-cinnabar font-bold' : 'border-line-strong text-muted hover:border-gold hover:text-cinnabar'"
                :title="on ? '{{ __('برداشتن نشان از میز کار') }}' : '{{ __('افزودن به میز کار') }}'">
            <svg class="w-3.5 h-3.5" :fill="on ? 'currentColor' : 'none'" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}"/></svg>
            <span x-text="on ? '{{ __('نشان‌شده') }}' : '{{ __('نشان بگذار') }}'">{{ $mark ? __('نشان‌شده') : __('نشان بگذار') }}</span>
        </button>
        <button type="button" x-show="on" x-cloak @click="details()" class="px-2 py-1 rounded-full text-[11px] text-muted hover:text-cinnabar transition"
                :class="(note || folder) && 'text-ink'" title="{{ __('یادداشت و پوشۀ این نشان') }}">
            <span x-text="folder ? '📁 ' + folder : (note ? '{{ __('یادداشت') }}' : '{{ __('یادداشت و پوشه') }}')"></span>
        </button>
        <div x-show="open" x-cloak x-transition @click.outside="open = false" @keydown.escape.window="open = false"
             class="absolute top-full mt-2 left-1/2 -translate-x-1/2 z-40 w-72 p-3 rounded-xl border border-line-strong bg-surface shadow-xl text-right space-y-2">
            <label class="block text-[11px] text-muted">{{ __('پوشه') }}
                <input type="text" x-model="folder" maxlength="80" list="bookmark-folders" placeholder="{{ __('بی پوشه') }}"
                       class="mt-1 w-full rounded-lg border border-line-strong bg-paper px-2 py-1.5 text-sm text-ink">
            </label>
            <datalist id="bookmark-folders"><template x-for="f in folders || []" :key="f"><option :value="f"></option></template></datalist>
            <label class="block text-[11px] text-muted">{{ __('یادداشت خصوصی') }}
                <textarea x-model="note" maxlength="2000" rows="3" class="mt-1 w-full rounded-lg border border-line-strong bg-paper px-2 py-1.5 text-sm text-ink leading-relaxed"></textarea>
            </label>
            <div class="flex items-center justify-between gap-2">
                <a href="{{ route('desk') }}" class="text-[11px] text-muted hover:text-cinnabar">{{ __('میز کار ←') }}</a>
                <button type="button" @click="save()" :disabled="busy" class="px-3 py-1 rounded-full bg-cinnabar text-white text-xs font-bold disabled:opacity-60">
                    <span x-text="saved ? '{{ __('ذخیره شد') }}' : '{{ __('ذخیره') }}'">{{ __('ذخیره') }}</span>
                </button>
            </div>
        </div>
    </div>
@endif
