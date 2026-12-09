@props(['record', 'page' => 0, 'type', 'count' => 0])
{{-- A signed-in reader's private notes on pieces of a source page's or entry's text (step 14.570, backlog item 118):
     a selection gets «یادداشت روی این تکه» under it, the noted pieces are marked in the text, and a click on a mark
     shows its note. See resources/js/text-anchor.js; placed by <x-bookmark>. One query. --}}
@php
    $anchored = \App\Models\NoteLink::with('note')->where('user_id', auth()->id())->where('linkable_type', $record::class)
        ->where('linkable_id', $record->getKey())->where('page', (int) $page)->whereNotNull('quote')->get()
        ->filter(fn ($l) => $l->note)
        ->map(fn ($l) => ['id' => $l->note_id, 'html' => (string) $l->note->html(), 'quote' => $l->quote, 'prefix' => $l->prefix, 'suffix' => $l->suffix])
        ->values();
@endphp
<div x-data="textNotes({{ \Illuminate\Support\Js::from([
        'kind' => $type, 'id' => $record->getKey(), 'page' => (int) $page ?: null, 'notes' => $anchored,
        'store' => route('desk.notes.store'), 'notesUrl' => url('/my/desk/notes'), 'csrf' => csrf_token(), 'count' => (int) $count,
    ]) }})" x-on:selectionchange.document.debounce.150ms="check()" x-on:scroll.window="button = false"
    class="contents" data-text-notes>
    <template x-teleport="body">
        <div>
            {{-- under the selection: the copy-with-citation button stands over it --}}
            <button type="button" x-show="button" x-cloak x-on:mousedown.prevent x-on:click="start()" data-text-note-button
                    :style="`left: ${x}px; top: ${y}px`"
                    class="fixed z-40 -translate-x-1/2 mt-2 inline-flex items-center gap-1 px-2.5 py-1 rounded-sm border border-gold bg-surface text-ink text-xs font-semibold shadow-md cursor-pointer whitespace-nowrap hover:text-cinnabar">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487z"/></svg>
                یادداشت روی این تکه
            </button>

            <div x-show="writing" x-cloak x-transition.opacity @keydown.escape.window="writing = false"
                 class="fixed inset-x-0 bottom-0 sm:inset-auto sm:bottom-6 sm:start-6 z-50 sm:w-[26rem] p-4 bg-surface border border-line-strong shadow-2xl rounded-t-xl sm:rounded-xl space-y-3" data-text-note-box>
                <div class="flex items-center gap-2">
                    <p class="text-sm font-bold text-ink">یادداشت روی تکه‌ای از متن</p>
                    <span class="text-[11px] text-muted">فقط برای خودتان</span>
                    <button type="button" class="ms-auto text-muted hover:text-ink" @click="writing = false" aria-label="بستن">×</button>
                </div>
                <blockquote class="border-s-2 border-gold ps-2 text-xs text-muted font-lotus leading-6 max-h-24 overflow-y-auto" x-text="anchor ? '«' + anchor.quote + '»' : ''"></blockquote>
                <textarea x-ref="body" x-model="body" rows="4" maxlength="20000" placeholder="یادداشت شما…"
                          @keydown.ctrl.enter.prevent="save()" @keydown.meta.enter.prevent="save()"
                          class="w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-sm text-ink leading-relaxed"></textarea>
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
                <div class="flex items-center gap-3 text-[11px] pt-1 border-t border-line">
                    <a href="{{ route('desk', ['tab' => 'notes']) }}" class="text-muted hover:text-cinnabar">ویرایش در میز کار</a>
                    <button type="button" class="text-muted hover:text-red-600" @click="remove(shown)">حذف</button>
                    <button type="button" class="ms-auto text-muted hover:text-ink" @click="close()">بستن</button>
                </div>
            </div>
        </div>
    </template>
    {{-- notes whose piece is no longer in the text, as the text was changed since --}}
    <template x-if="lost.length">
        <details class="basis-full text-[11px] text-muted" data-text-notes-lost>
            <summary class="cursor-pointer" x-text="lost.length.toLocaleString('fa-IR') + ' یادداشت که تکۀ متنش در این صفحه پیدا نشد'"></summary>
            <template x-for="n in lost" :key="n.id">
                <div class="mt-1 p-2 rounded border border-line bg-paper text-ink space-y-1">
                    <p class="font-lotus text-muted" x-text="'«' + n.quote + '»'"></p>
                    <div x-html="n.html"></div>
                    <button type="button" class="text-muted hover:text-red-600" @click="remove(n)">حذف</button>
                </div>
            </template>
        </details>
    </template>
</div>
