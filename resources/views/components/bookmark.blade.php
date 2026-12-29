@props(['record', 'page' => 0, 'text' => true])
{{-- The bookmark button of a record's header and of a source page (step 14.551, backlog item 101). For a signed-in
     reader: a click adds or removes the bookmark without reloading, and a bookmark gets a status and projects here
     (step 14.564); beside it the
     «یادداشت» button opens the quick note (`x-quick-note`) on this record, with the number of the reader's notes on
     it, and the page counts as a recent view (step 14.561). A work, person or library can be followed, and opening
     its page clears the follow's news (step 14.569). On a source page or entry the reader may note a piece of the
     text (`x-text-notes`) and queue it for reading; a manuscript opens the comparison of its work's copies
     (step 14.570). Up to five small queries. A guest's click goes through the
     sign-in and comes back with `#bookmark`, which adds it. `text` is false on a page that is an image only: no notes on
     pieces of its text. A page bookmarked in the page viewer over it changes here too (`bookmark-changed`). --}}
@php
    $page = (int) $page;
    $type = $record ? \App\Models\Bookmark::typeOf($record, $page) : null;
    $user = auth()->user();
    $mark = $type && $user ? \App\Models\Bookmark::where('user_id', $user->id)->where('bookmarkable_type', $record::class)
        ->where('bookmarkable_id', $record->getKey())->where('page', $page)->first(['id', 'status']) : null;
    $statuses = array_map(fn ($label) => __($label), \App\Models\Bookmark::STATUSES);
    $row = $type && $user ? \App\Models\Bookmark::describe($record, $page) : null;
    $noteCount = $row ? \App\Models\NoteLink::where('user_id', $user->id)->where('linkable_type', $record::class)
        ->where('linkable_id', $record->getKey())->where('page', $page)->count() : 0;
    if ($row) {
        \App\Models\RecentView::record($user, $record, $page, $row['title']);
    }
    $followType = $row && isset(\App\Models\Follow::TYPES[$type]) ? $type : null;
    $follow = $followType ? \App\Models\Follow::where('user_id', $user->id)->where('followable_type', $record::class)
        ->where('followable_id', $record->getKey())->first(['id', 'news']) : null;
    if ($follow?->news) {
        $follow->update(['news' => null]);
    }
    $readable = $row && in_array($type, \App\Models\ReadingItem::TYPES, true);
    $reading = $readable ? \App\Models\ReadingItem::where('user_id', $user->id)->where('readable_type', $record::class)
        ->where('readable_id', $record->getKey())->where('page', $page)->first(['id', 'read_at']) : null;
    $icon = 'M5 4a2 2 0 012-2h10a2 2 0 012 2v17l-7-4-7 4V4z';
@endphp
@if($type && ! $user)
    <a href="{{ route('desk.add', ['type' => $type, 'id' => $record->getKey(), 'page' => $page ?: null]) }}" rel="nofollow"
       {{ $attributes->merge(['class' => 'inline-flex items-center gap-1.5 px-3 py-1 rounded-full border border-line-strong text-xs text-muted hover:border-gold hover:text-cinnabar transition']) }}
       title="{{ __('برای نشان‌گذاری وارد شوید') }}" data-bookmark>
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}"/></svg>
        <span>{{ __('نشان بگذار') }}</span>
    </a>
    @if($type === 'manuscript')<x-compare-button :manuscript="$record" />@endif
    @if($text && in_array($type, \App\Models\ReadingItem::TYPES, true))
        <x-text-notes :record="$record" :page="$page" :type="$type" />
    @endif
@elseif($type)
    @if($row)<span hidden data-desk-context data-type="{{ $type }}" data-id="{{ $record->getKey() }}" data-page="{{ $page ?: '' }}" data-title="{{ $row['title'] . ($type === 'source-page' ? '، ' . $row['sub'] : '') }}"></span>@endif
    <div {{ $attributes->merge(['class' => 'relative inline-flex items-center gap-1']) }} data-bookmark
         x-data="{
            on: @js((bool) $mark), busy: false, open: false,
            following: @js((bool) $follow), queued: @js($reading && ! $reading->read_at), queueId: @js($reading?->id), queueOpen: false, queueNote: '', id: @js($mark?->id), status: @js($mark?->status ?? ''), statuses: @js($statuses), notes: @js($noteCount),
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
                        await this.send(@js(\App\Support\Locales::to('/my/desk/bookmarks')) + '/' + this.id, 'DELETE');
                        this.on = false; this.open = false; this.id = null; this.status = '';
                    } else {
                        const b = await this.send(@js(route('desk.bookmarks.store')), 'POST', { type: @js($type), id: @js($record->getKey()), page: @js($page ?: null) });
                        Object.assign(this, { on: true, id: b.id, status: b.status ?? '' });
                    }
                    @if($type === 'source-page') this.$dispatch('bookmark-changed', { volume: @js($record->getKey()), page: @js($page), id: this.id }); @endif

                } catch (e) { alert('{{ __('نشان ذخیره نشد؛ دوباره بکوشید.') }}'); }
                this.busy = false;
            },
            async follow() {
                const f = await this.send(@js(route('desk.follows.toggle')), 'POST', { type: @js($followType), id: @js($record->getKey()) }).catch(() => null);
                if (f) this.following = f.on; else alert('{{ __('ذخیره نشد؛ دوباره بکوشید.') }}');
            },
            async queue() {
                const r = await this.send(@js(route('desk.reading.toggle')), 'POST', { type: @js($type), id: @js($record->getKey()), page: @js($page ?: null) }).catch(() => null);
                if (! r) return alert('{{ __('ذخیره نشد؛ دوباره بکوشید.') }}');
                Object.assign(this, { queued: r.queued, queueId: r.id ?? null, queueNote: r.queued ? '{{ __('به صف خواندن افزوده شد.') }}' : '{{ __('از صف خواندن برداشته شد.') }}' });
            },
            async queueFollowing() {
                const r = await this.send(@js(route('desk.reading.following')), 'POST', { id: @js($record->getKey()), page: @js($page ?: null), count: 10 }).catch(() => null);
                if (r) this.queueNote = r.added ? '{{ __(':count صفحۀ بعد به صف افزوده شد.') }}'.replace(':count', r.added.toLocaleString('{{ \App\Support\JsStrings::locale() }}')) : '{{ __('صفحۀ دیگری در این جلد نیست.') }}';
            },
            async readNext() {
                const r = await this.send(@js(\App\Support\Locales::to('/my/desk/reading')) + '/' + this.queueId + '/read', 'POST').catch(() => null);
                if (! r) return alert('{{ __('ذخیره نشد؛ دوباره بکوشید.') }}');
                this.queued = false;
                if (r.next) location.href = r.next; else { this.queueNote = '{{ __('صف خواندن تمام شد.') }}'; this.queueOpen = true; }
            },
            async setStatus(value) {
                const b = await this.send(@js(\App\Support\Locales::to('/my/desk/bookmarks')) + '/' + this.id, 'PATCH', { status: value === this.status ? null : value }).catch(() => null);
                if (b) this.status = b.status ?? '';
            },
         }" @desk-note-count.window="notes = $event.detail"
         @if($type === 'source-page') @bookmark-changed.window="if ($event.detail.volume === @js($record->getKey()) && $event.detail.page === @js($page) && $event.detail.id !== id) { id = $event.detail.id; on = !! id; status = ''; open = false }" @endif>
        <button type="button" @click="toggle()" :disabled="busy" :aria-pressed="on.toString()"
                class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full border text-xs transition disabled:opacity-60"
                :class="on ? 'border-gold bg-gold/10 text-cinnabar font-bold' : 'border-line-strong text-muted hover:border-gold hover:text-cinnabar'"
                :title="on ? '{{ __('برداشتن نشان از میز کار') }}' : '{{ __('افزودن به میز کار') }}'">
            <svg class="w-3.5 h-3.5" :fill="on ? 'currentColor' : 'none'" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}"/></svg>
            <span x-text="on ? '{{ __('نشان‌شده') }}' : '{{ __('نشان بگذار') }}'">{{ __($mark ? 'نشان‌شده' : 'نشان بگذار') }}</span>
        </button>
        <button type="button" x-show="on" x-cloak @click="open = ! open; if (open) $dispatch('desk-event', 'open.bookmark')" class="px-2 py-1 rounded-full text-[11px] text-muted hover:text-cinnabar transition"
                :class="status && 'text-ink font-bold'" title="{{ __('وضعیت و پروژه‌های این نشان') }}" data-bookmark-details>
            <span x-text="status ? statuses[status] : '{{ __('وضعیت و پروژه') }}'"></span>
        </button>
        <button type="button" @click="$dispatch('quick-note')" data-note-button
                class="inline-flex items-center gap-1 px-3 py-1 rounded-full border text-xs transition border-line-strong text-muted hover:border-gold hover:text-cinnabar"
                :class="notes && 'text-ink'" title="{{ __('یادداشت روی همین صفحه (کلید n)') }}">
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487z"/></svg>
            <span>{{ __('یادداشت') }}<template x-if="notes"><span x-text="' ' + notes.toLocaleString('{{ \App\Support\JsStrings::locale() }}')"></span></template></span>
        </button>
        @if($readable)
            <span class="relative inline-flex items-center gap-1" @click.outside="queueOpen = false" data-reading>
                <button type="button" x-show="queued" x-cloak @click="readNext()" data-reading-next
                        class="inline-flex items-center gap-1 px-3 py-1 rounded-full border border-gold bg-gold/10 text-xs font-bold text-cinnabar hover:bg-gold/20 transition"
                        title="{{ __('این را خوانده‌ام؛ برو به بعدی در صف خواندن') }}">{{ __('خواندم، بعدی ←') }}</button>
                <button type="button" @click="queueOpen = ! queueOpen; queueNote = ''; if (queueOpen) $dispatch('desk-event', 'open.reading')" data-reading-menu
                        class="inline-flex items-center gap-1 px-3 py-1 rounded-full border border-line-strong text-xs text-muted hover:border-gold hover:text-cinnabar transition"
                        :class="queued && 'text-ink'" title="{{ __('صف خواندن صفحه‌ها و مدخل‌های منابع') }}">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h10M4 18h7m9-3l-3 3-2-2"/></svg>
                    <span>{{ __('صف خواندن') }}</span>
                </button>
                <div x-show="queueOpen" x-cloak x-transition class="absolute top-full mt-2 left-1/2 -translate-x-1/2 z-40 w-60 p-2 rounded-xl border border-line-strong bg-surface shadow-xl text-start text-xs space-y-1">
                    <button type="button" @click="queue()" class="block w-full text-start px-2 py-1.5 rounded hover:bg-paper hover:text-cinnabar"
                            x-text="queued ? '{{ __('برداشتن از صف خواندن') }}' : '{{ __('افزودن به صف خواندن') }}'"></button>
                    @if($type === 'source-page')
                        <button type="button" @click="queueFollowing()" class="block w-full text-start px-2 py-1.5 rounded hover:bg-paper hover:text-cinnabar">{{ __('افزودن ۱۰ صفحۀ بعد این جلد') }}</button>
                    @endif
                    <p x-show="queueNote" x-text="queueNote" class="px-2 py-1 text-emerald-700"></p>
                    <a href="{{ route('desk', ['tab' => 'reading']) }}" class="block px-2 py-1.5 rounded text-muted hover:bg-paper hover:text-cinnabar">{{ __('صف خواندن در میز کار ←') }}</a>
                </div>
            </span>
        @endif
        @if($type === 'manuscript')<x-compare-button :manuscript="$record" />@endif
        @if($followType)
            <button type="button" @click="follow()" :aria-pressed="following.toString()" data-follow-button
                    class="inline-flex items-center gap-1 px-3 py-1 rounded-full border text-xs transition"
                    :class="following ? 'border-gold bg-gold/10 text-cinnabar font-bold' : 'border-line-strong text-muted hover:border-gold hover:text-cinnabar'"
                    :title="following ? '{{ __('دنبال نکردن') }}' : '{{ __('نسخه‌ها و آثار تازه و ویرایش‌هایش را خبرم کن') }}'">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 00-4-5.7V5a2 2 0 10-4 0v.3A6 6 0 006 11v3.2a2 2 0 01-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                <span x-text="following ? '{{ __('دنبال می‌کنید') }}' : '{{ __('دنبال کن') }}'">{{ __($follow ? 'دنبال می‌کنید' : 'دنبال کن') }}</span>
            </button>
        @endif
        <div x-show="open" x-cloak x-transition @click.outside="open = false" @keydown.escape.window="open = false"
             class="absolute top-full mt-2 left-1/2 -translate-x-1/2 z-40 w-72 p-3 rounded-xl border border-line-strong bg-surface shadow-xl text-start space-y-2">
            <p class="text-[11px] text-muted">{{ __('وضعیت') }}</p>
            <div class="flex flex-wrap gap-1">
                <template x-for="(label, key) in statuses" :key="key">
                    <button type="button" @click="setStatus(key)" x-text="label"
                            class="px-2 py-0.5 rounded-full border text-[11px] transition"
                            :class="status === key ? 'border-cinnabar bg-cinnabar text-white' : 'border-line-strong text-muted hover:text-cinnabar'"></button>
                </template>
            </div>
            <template x-if="open && id"><x-project-picker kind="bookmark" id-expr="id" /></template>
            <a href="{{ route('desk', ['tab' => 'projects']) }}" class="block text-[11px] text-muted hover:text-cinnabar">{{ __('پروژه‌ها در میز کار ←') }}</a>
        </div>
    </div>
    @if($readable && $text)
        <x-text-notes :record="$record" :page="$page" :type="$type" :count="$noteCount" />
    @endif
@endif
