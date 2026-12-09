@props(['record', 'page' => 0, 'type', 'count' => 0])
{{-- Notes on pieces of a source page's or entry's text (step 14.570, backlog item 118): a selection gets
     «یادداشت روی این تکه» under it, the noted pieces are marked in the text, and a click on a mark shows its note.
     The reader's own notes are private unless made public; the public notes of others are marked in another colour
     for every reader (step 14.582). A guest's click goes through the sign-in and comes back to the same selection.
     See resources/js/text-anchor.js; placed by <x-bookmark>. Two queries and the notes' links. --}}
@php
    $user = auth()->user();
    $on = fn () => \App\Models\NoteLink::with('note.links')->where('linkable_type', $record::class)
        ->where('linkable_id', $record->getKey())->where('page', (int) $page)->whereNotNull('quote');
    $mine = $user ? $on()->where('user_id', $user->id)->get()->filter(fn ($l) => $l->note)
        ->map(fn ($l) => ['id' => $l->note_id, 'link' => $l->id, 'html' => (string) $l->note->html(), 'quote' => $l->quote, 'prefix' => $l->prefix,
            'suffix' => $l->suffix, 'mine' => true, 'public' => $l->note->public_status, 'credit' => $l->note->credit_name ?? $l->note->held_credit_name,
            'review_note' => $l->note->review_note])
        ->values() : collect();
    $public = $on()->where('lost', false)->when($user, fn ($q) => $q->where('user_id', '!=', $user->id))
        ->whereHas('note', fn ($q) => $q->where('public_status', 'published'))->limit(200)->get()
        ->map(fn ($l) => ['id' => $l->note_id, 'html' => (string) $l->note->html(), 'quote' => $l->quote, 'prefix' => $l->prefix,
            'suffix' => $l->suffix, 'mine' => false, 'public' => 'published', 'name' => $l->note->publicName(),
            'date' => \App\Support\LocalDate::format($l->note->published_at, 'long')])
        ->values();
@endphp
<div x-data="textNotes({{ \Illuminate\Support\Js::from([
        'kind' => $type, 'id' => $record->getKey(), 'page' => (int) $page ?: null, 'notes' => $mine->concat($public)->values(),
        'store' => route('desk.notes.store'), 'notesUrl' => url('/my/desk/notes'), 'csrf' => csrf_token(), 'count' => (int) $count,
        'guest' => ! $user, 'login' => route('login'), 'creditName' => $user?->name ?? '',
        'canPublish' => (bool) $user?->can('notes.publish'), 'statuses' => \App\Models\Note::PUBLIC_STATUSES,
    ]) }})" x-on:selectionchange.document.debounce.150ms="check()" x-on:scroll.window="button = false"
    class="contents" data-text-notes>
    <template x-teleport="body">
        <div>
            {{-- under the selection: the copy-with-citation button stands over it --}}
            <button type="button" x-show="button" x-cloak x-on:mousedown.prevent x-on:click="start()" data-text-note-button
                    :style="`left: ${x}px; top: ${y}px`"
                    class="fixed z-40 -translate-x-1/2 mt-2 inline-flex items-center gap-1 px-2.5 py-1 rounded-sm border border-gold bg-surface text-ink text-xs font-semibold shadow-md cursor-pointer whitespace-nowrap hover:text-cinnabar">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487z"/></svg>
                <span x-text="moving ? 'جای تازۀ یادداشت همین است' : 'یادداشت روی این تکه'">یادداشت روی این تکه</span>
            </button>

            <div x-show="writing" x-cloak x-transition.opacity @keydown.escape.window="writing = false"
                 class="fixed inset-x-0 bottom-0 sm:inset-auto sm:bottom-6 sm:start-6 z-50 sm:w-[26rem] p-4 bg-surface border border-line-strong shadow-2xl rounded-t-xl sm:rounded-xl space-y-3" data-text-note-box>
                <div class="flex items-center gap-2">
                    <p class="text-sm font-bold text-ink">یادداشت روی تکه‌ای از متن</p>
                    <span class="text-[11px] text-muted" x-text="pub ? 'عمومی، برای همۀ خوانندگان' : 'فقط برای خودتان'"></span>
                    <button type="button" class="ms-auto text-muted hover:text-ink" @click="writing = false" aria-label="بستن">×</button>
                </div>
                <blockquote class="border-s-2 border-gold ps-2 text-xs text-muted font-lotus leading-6 max-h-24 overflow-y-auto" x-text="anchor ? '«' + anchor.quote + '»' : ''"></blockquote>
                <textarea x-ref="body" x-model="body" rows="4" maxlength="20000" placeholder="یادداشت شما…"
                          @keydown.ctrl.enter.prevent="save()" @keydown.meta.enter.prevent="save()"
                          class="w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-sm text-ink leading-relaxed"></textarea>
                <div class="space-y-1 text-xs" data-text-note-public>
                    <label class="inline-flex items-center gap-1.5 text-ink"><input type="checkbox" x-model="pub"> عمومی هم باشد</label>
                    <div x-show="pub" x-cloak class="flex flex-wrap items-center gap-1 text-muted">
                        با نام <input x-model="credit" maxlength="150" placeholder="بی‌نام: «یک پژوهشگر»" class="w-44 border border-line-strong rounded-sm px-2 py-0.5 bg-paper text-ink">
                        <span x-text="config.canPublish ? 'بی‌درنگ منتشر می‌شود.' : 'پس از داوری منتشر می‌شود.'"></span>
                    </div>
                </div>
                <div class="flex items-center gap-2 text-xs">
                    <span class="text-muted">Ctrl+Enter برای ذخیره</span>
                    <button type="button" class="ms-auto px-3 py-1 text-muted hover:text-ink" @click="writing = false">انصراف</button>
                    <button type="button" class="px-4 py-1 rounded-full bg-cinnabar text-white font-bold disabled:opacity-60" :disabled="saving || ! body.trim()" @click="save()">ذخیره</button>
                </div>
            </div>

            <div x-show="shown" x-cloak @click.outside="close()" @keydown.escape.window="close()"
                 :style="`left: ${px}px; top: ${py}px`"
                 class="fixed z-40 -translate-x-1/2 mt-2 w-80 max-w-[90vw] p-3 bg-surface border border-gold shadow-xl rounded-lg text-sm space-y-2" data-text-note-shown>
                <div class="text-ink leading-relaxed max-h-60 overflow-y-auto" x-html="shown?.html"></div>
                <template x-if="shown && ! shown.mine">
                    <p class="text-[11px] text-muted" data-text-note-by>— <b class="text-ink" x-text="shown.name"></b> · <span x-text="shown.date"></span></p>
                </template>
                <template x-if="shown && shown.mine">
                    <div class="space-y-1 text-[11px]">
                        <p class="text-muted" x-show="shown.public">
                            عمومی<span x-show="shown.credit" x-text="'، با نام ' + shown.credit"></span> · <b class="text-ink" x-text="config.statuses[shown.public]"></b>
                        </p>
                        <p class="text-muted" x-show="shown.public === 'rejected' && shown.review_note" x-text="'یادداشت داور: ' + shown.review_note"></p>
                        <div class="flex items-center gap-3 pt-1 border-t border-line">
                            <a href="{{ route('desk', ['tab' => 'notes']) }}" class="text-muted hover:text-cinnabar">ویرایش در میز کار</a>
                            <button type="button" class="text-muted hover:text-cinnabar" @click="setPublic(shown, ! shown.public)" x-text="shown.public ? 'خصوصی کن' : 'عمومی کن'" data-text-note-toggle></button>
                            <button type="button" class="text-muted hover:text-red-600" @click="remove(shown)">حذف</button>
                            <button type="button" class="ms-auto text-muted hover:text-ink" @click="close()">بستن</button>
                        </div>
                    </div>
                </template>
                <template x-if="shown && ! shown.mine">
                    <div class="flex pt-1 border-t border-line text-[11px]"><button type="button" class="ms-auto text-muted hover:text-ink" @click="close()">بستن</button></div>
                </template>
            </div>
        </div>
    </template>
    {{-- the public notes of the page, as a list under the text --}}
    <template x-if="publicCount">
        <details class="basis-full text-[11px] text-muted" data-text-notes-public>
            <summary class="cursor-pointer" x-text="publicCount.toLocaleString('fa-IR') + ' یادداشت عمومی روی متن این صفحه'"></summary>
            <template x-for="n in notes.filter(n => n.public === 'published' && marks[n.id])" :key="n.id">
                <button type="button" class="block w-full text-start mt-1 p-2 rounded border border-line bg-paper text-ink space-y-1 hover:border-gold" @click="reveal(n, $event)">
                    <span class="block font-lotus text-muted" x-text="'«' + n.quote.slice(0, 120) + (n.quote.length > 120 ? '…' : '') + '»'"></span>
                    <span class="block" x-text="n.mine ? 'یادداشت شما' : n.name"></span>
                </button>
            </template>
        </details>
    </template>
    {{-- notes whose piece is no longer in the text, as the text was changed since --}}
    <template x-if="lost.length">
        <details class="basis-full text-[11px] text-muted" data-text-notes-lost>
            <summary class="cursor-pointer" x-text="lost.length.toLocaleString('fa-IR') + ' یادداشت که تکۀ متنش در این صفحه پیدا نشد'"></summary>
            <template x-for="n in lost" :key="n.id">
                <div class="mt-1 p-2 rounded border border-line bg-paper text-ink space-y-1">
                    <p class="font-lotus text-muted" x-text="'«' + n.quote + '»'"></p>
                    <div x-html="n.html"></div>
                    <div class="flex gap-3">
                        <button type="button" class="text-muted hover:text-cinnabar" @click="moving = (moving?.id === n.id ? null : n)" data-text-note-move
                                x-text="moving?.id === n.id ? 'انصراف از جابه‌جایی' : 'جای تازه‌اش را در متن برگزینید'"></button>
                        <button type="button" class="text-muted hover:text-red-600" @click="remove(n)">حذف</button>
                    </div>
                    <p x-show="moving?.id === n.id" class="text-ink">تکۀ تازه را در متن انتخاب کنید و دکمۀ زیر آن را بزنید.</p>
                </div>
            </template>
        </details>
    </template>
</div>
