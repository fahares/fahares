@props(['record', 'page' => 0, 'type', 'count' => 0])
{{-- Notes on pieces of a source page's or entry's text (step 14.570, backlog item 118): a selection gets
     «یادداشت روی این تکه» under it, the noted pieces are marked in the text, and a click on a mark shows its note.
     The reader's own notes are private unless made public; the public notes of others are marked in another colour
     for every reader (step 14.582). A guest's click goes through the sign-in and comes back to the same selection.
     A selection may also be linked to a record of the site (step 14.591, backlog item 119): the published links, and
     the reader's own, are marked and lead to their records. A selection may be corrected too (step 14.598, backlog
     item 131): written into the text at once by one with `source_entries.edit`, else reviewed; a mistake of the print
     itself is marked and shown as «[کذا؛ درست: …]».
     See resources/js/text-anchor.js; placed by <x-bookmark>. Three queries and the notes' links. --}}
@php
    $user = auth()->user();
    // the notes of this text under its other address too: a source page's entries, an entry's pages (step 14.687).
    // One written there is `elsewhere`: shown where its piece is found, never counted lost here
    $on = fn () => \App\Models\NoteLink::with('note.links')->onText(\App\Models\NoteLink::textTargets($record, (int) $page))->whereNotNull('quote');
    $elsewhere = fn ($l) => ! ($l->linkable_type === $record::class && (int) $l->linkable_id === (int) $record->getKey());
    $mine = $user ? $on()->where('user_id', $user->id)->get()->filter(fn ($l) => $l->note)
        ->map(fn ($l) => ['id' => $l->note_id, 'link' => $l->id, 'html' => (string) $l->note->html(), 'body' => $l->note->body, 'quote' => $l->quote, 'prefix' => $l->prefix,
            'suffix' => $l->suffix, 'mine' => true, 'public' => $l->note->public_status, 'credit' => $l->note->credit_name ?? $l->note->held_credit_name,
            'review_note' => $l->note->review_note, 'elsewhere' => $elsewhere($l)])
        ->sortBy('elsewhere')->unique('id')->values() : collect();
    // the writer's picture beside a public note (step 14.678), as beside a correction (Contributions::contributor): a
    // note under a name shows its writer's picture and leads to their page, one of «یک پژوهشگر» the neutral mark
    $avatar = fn (?\App\Models\User $who, ?string $name) => \Illuminate\Support\Facades\Blade::render(
        '<x-ui.avatar :user="$who" :name="$name" size="lg" class="!w-10 !h-10 !text-base" />', ['who' => $who, 'name' => $name]);
    $public = $on()->with('note.user')->where('lost', false)->when($user, fn ($q) => $q->where('user_id', '!=', $user->id))
        ->whereHas('note', fn ($q) => $q->where('public_status', 'published'))->limit(200)->get()
        ->map(function ($l) use ($avatar, $elsewhere) {
            $named = trim((string) $l->note->credit_name) !== '' ? $l->note->user : null;

            return ['id' => $l->note_id, 'html' => (string) $l->note->html(), 'quote' => $l->quote, 'prefix' => $l->prefix,
                'suffix' => $l->suffix, 'mine' => false, 'public' => 'published', 'name' => $l->note->publicName(),
                'date' => \App\Support\LocalDate::format($l->note->published_at, 'long'),
                'avatar' => $avatar($named, $named ? $l->note->credit_name : null),
                'url' => $named ? route('contributors.show', $named) : null, 'elsewhere' => $elsewhere($l)];
        })
        ->sortBy('elsewhere')->unique('id')->values();
    // Fahares' own marks from the adopted corrections of the records on this text (step 14.762): shown as public
    // notes under the name «فهارس», each saying on whose suggestion
    $public = $public->concat(\App\Models\TextMark::with(['suggestion.user', 'entry'])->onText(\App\Models\NoteLink::textTargets($record, (int) $page))
        ->limit(100)->get()->map(fn ($m) => ['id' => 'f' . $m->id, 'html' => e($m->sentence()) . '<br><span class="text-muted">'
            . e(__('به پیشنهاد :name', ['name' => $m->creditName()])) . '</span>', 'quote' => $m->quote, 'prefix' => $m->prefix,
            'suffix' => $m->suffix, 'mine' => false, 'public' => 'published', 'name' => __('فهارس'), 'fahares' => $m->kind,
            'date' => \App\Support\LocalDate::format($m->suggestion?->reviewed_at, 'long'),
            'avatar' => '<span class="inline-flex items-center justify-center w-10 h-10 rounded-full bg-gold/20 text-ink font-bold">' . e(__('ف')) . '</span>',
            'url' => null, 'elsewhere' => false]))->values();
    // what came of a suggestion made from a note (step 14.763): the note stays, the line says what Fahares did with it
    $outcomes = \App\Suggestions\NoteOutcomes::of($mine->concat($public)->pluck('id')->filter(fn ($id) => is_numeric($id)));
    $withOutcome = fn ($n) => $n + ['outcome' => \App\Suggestions\NoteOutcomes::label($outcomes[(int) $n["id"]] ?? null),
        'outcome_key' => $outcomes[(int) $n["id"]] ?? null];
    $mine = $mine->map($withOutcome);
    $public = $public->map($withOutcome);
    $links = \App\Models\TextLink::with('target')->where('linkable_type', $record::class)->where('linkable_id', $record->getKey())
        ->where('page', (int) $page)
        ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'published')->where('lost', false))->when($user, fn ($q) => $q->orWhere('user_id', $user->id)))
        ->limit(300)->get()
        ->map(fn ($l) => \App\Http\Controllers\TextLinksController::row($l, $l->user_id === $user?->id))
        ->filter(fn ($row) => $row['target'])->values();
    // the print's mistakes shown beside the text, and the reader's own corrections still waiting (step 14.598)
    $corrections = \App\Models\TextCorrection::where('linkable_type', $record::class)->where('linkable_id', $record->getKey())
        ->where('page', (int) $page)
        ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'published')->where('kind', 'print'))
            ->when($user, fn ($q) => $q->orWhere(fn ($q) => $q->where('user_id', $user->id)->whereIn('status', ['pending', 'rejected']))))
        ->limit(300)->get()->map(fn ($c) => $c->row($c->user_id === $user?->id))->values();
@endphp
<div x-data="textNotes({{ \Illuminate\Support\Js::from([
        'kind' => $type, 'id' => $record->getKey(), 'page' => (int) $page ?: null, 'notes' => $mine->concat($public)->values(),
        'store' => route('desk.notes.store'), 'notesUrl' => \App\Support\Locales::to('/my/desk/notes'), 'csrf' => csrf_token(), 'count' => (int) $count,
        'guest' => ! $user, 'login' => route('login'), 'creditName' => $user?->name ?? '',
        'canPublish' => (bool) $user?->can('notes.publish'), 'statuses' => \App\Models\Note::PUBLIC_STATUSES,
        'links' => $links, 'linkStore' => route('text-links.store'), 'linksUrl' => \App\Support\Locales::to('/my/text-links'), 'lookup' => route('suggestions.lookup'),
        'linkVolumes' => route('text-links.volumes'),
        'targets' => collect(\App\Models\TextLink::TARGETS)->map(fn ($class, $key) => $key === 'page' ? __('صفحۀ منبع') : __(\App\Suggestions\SuggestionRegistry::typeLabel($class))),
        'corrections' => $corrections, 'correctionStore' => route('text-corrections.store'), 'correctionsUrl' => \App\Support\Locales::to('/my/text-corrections'),
        'canCorrect' => (bool) $user?->can(\App\Models\TextCorrection::PERMISSION), 'kinds' => \App\Models\TextCorrection::KINDS,
        'fixStatuses' => \App\Models\TextCorrection::STATUSES, 'myAvatar' => $user ? $avatar($user, null) : '',
    ]) }})" x-on:selectionchange.document.debounce.150ms="check()" x-on:scroll.window="button = false"
    class="contents" data-text-notes>
    <template x-teleport="body">
        <div>
            {{-- under the selection: the copy-with-citation button stands over it --}}
            <div x-show="button" x-cloak x-ref="bar" :style="{ left: x + 'px', top: y + 'px' }" x-on:mousedown.prevent
                 class="fixed z-40 -translate-x-1/2 mt-2 inline-flex items-stretch rounded-sm border border-gold bg-surface text-ink text-xs font-semibold shadow-md whitespace-nowrap divide-x divide-x-reverse divide-line">
                <button type="button" x-on:click="start()" data-text-note-button class="inline-flex items-center gap-1 px-2.5 py-1 cursor-pointer hover:text-cinnabar">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487z"/></svg>
                    <span x-text="moving ? '{{ __('جای تازۀ یادداشت همین است') }}' : '{{ __('یادداشت روی این تکه') }}'">{{ __('یادداشت روی این تکه') }}</span>
                </button>
                <button type="button" x-show="! moving" x-on:click="start('link')" data-text-link-button class="inline-flex items-center gap-1 px-2.5 py-1 cursor-pointer hover:text-cinnabar">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.19 8.688a4.5 4.5 0 011.242 7.244l-4.5 4.5a4.5 4.5 0 01-6.364-6.364l1.757-1.757m13.35-.622l1.757-1.757a4.5 4.5 0 00-6.364-6.364l-4.5 4.5a4.5 4.5 0 001.242 7.244"/></svg>
                    {{ __('پیوند به رکورد') }}
                </button>
                <button type="button" x-show="! moving" x-on:click="start('fix')" data-text-fix-button class="inline-flex items-center gap-1 px-2.5 py-1 cursor-pointer hover:text-cinnabar">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4.5 12.75l6 6 9-13.5"/></svg>
                    {{ __('اصلاح متن') }}
                </button>
            </div>

            {{-- correcting the selected words (step 14.598, backlog item 131) --}}
            <div x-show="fixing" x-cloak x-transition.opacity @keydown.escape.window="fixing = false"
                 class="fixed inset-x-0 bottom-0 sm:inset-auto sm:bottom-6 sm:start-6 z-50 sm:w-[28rem] p-4 bg-surface border border-line-strong shadow-2xl rounded-t-xl sm:rounded-xl space-y-3 text-sm" data-text-fix-box>
                <div class="flex items-center gap-2">
                    <p class="font-bold text-ink">{{ __('اصلاح این تکه از متن') }}</p>
                    <button type="button" class="ms-auto text-muted hover:text-ink" @click="fixing = false" aria-label="{{ __('بستن') }}">×</button>
                </div>
                <p class="text-[11px] text-muted">{{ __('تکۀ برگزیده را همان‌گونه که درست است بنویسید. واژه‌هایی که دست نخورند، در متن همان‌گونه می‌مانند.') }}</p>
                <textarea x-ref="fix" x-model="fix.replacement" rows="3" maxlength="1000" data-text-fix-input
                          @keydown.ctrl.enter.prevent="saveFix()" @keydown.meta.enter.prevent="saveFix()"
                          class="w-full rounded-lg border border-line-strong bg-paper px-3 py-2 font-lotus text-[1.05rem] leading-8 text-ink"></textarea>
                <div class="space-y-1 text-xs">
                    <template x-for="(label, key) in config.kinds" :key="key">
                        <label class="flex items-start gap-1.5 text-ink"><input type="radio" name="text-fix-kind" :value="key" x-model="fix.kind" class="mt-0.5"> <span x-text="label"></span></label>
                    </template>
                    <p x-show="fix.kind === 'print'" class="text-muted">{{ __('متن همان‌گونه که چاپ شده می‌ماند، و درستش به شکل «[کذا؛ درست: …]» کنار آن می‌آید.') }}</p>
                </div>
                <input x-model="fix.reason" maxlength="2000" placeholder="{{ __('توضیح یا گواه (اختیاری)، مثلاً «در برگۀ چاپی چنین است»') }}"
                       class="w-full rounded-lg border border-line-strong bg-paper px-3 py-1.5 text-xs text-ink">
                <div class="flex flex-wrap items-center gap-1 text-xs text-muted">
                    <template x-if="! config.canCorrect">
                        <span class="contents">{{ __('با نام') }} <input x-model="credit" maxlength="150" placeholder="{{ __('بی‌نام: «یک پژوهشگر»') }}" class="w-44 border border-line-strong rounded-sm px-2 py-0.5 bg-paper text-ink"></span>
                    </template>
                    <span x-text="config.canCorrect ? (fix.kind === 'typo' ? '{{ __('بی‌درنگ در متن اعمال می‌شود و از پنل برمی‌گردد.') }}' : '{{ __('بی‌درنگ کنار متن می‌آید.') }}') : '{{ __('پس از داوری اعمال می‌شود.') }}'"></span>
                </div>
                <div class="flex items-center gap-2 text-xs">
                    <span class="text-muted">{{ __('Ctrl+Enter برای ذخیره') }}</span>
                    <button type="button" class="ms-auto px-3 py-1 text-muted hover:text-ink" @click="fixing = false">{{ __('انصراف') }}</button>
                    <button type="button" class="px-4 py-1 rounded-full bg-cinnabar text-white font-bold disabled:opacity-60" :disabled="saving || ! fix.replacement.trim()" @click="saveFix()" data-text-fix-save
                            x-text="config.canCorrect ? '{{ __('اصلاح کن') }}' : '{{ __('بفرست') }}'"></button>
                </div>
            </div>

            {{-- a correction's mark, clicked --}}
            <div x-show="shownFix" x-cloak @click.outside="shownFix = null" @keydown.escape.window="shownFix = null"
                 :style="{ left: px + 'px', top: py + 'px' }"
                 class="fixed z-40 -translate-x-1/2 mt-2 w-72 max-w-[90vw] p-3 bg-surface border border-line-strong shadow-xl rounded-lg text-sm space-y-1.5" data-text-fix-shown>
                <p class="font-lotus leading-7 text-ink">
                    <template x-if="shownFix?.kind === 'print'"><span>{!! __('[کذا؛ درست: :text]', ['text' => '<b x-text="shownFix?.replacement"></b>']) !!}</span></template>
                    <template x-if="shownFix?.kind !== 'print'"><span>{!! __('درست: :text', ['text' => '<b x-text="shownFix?.replacement"></b>']) !!}</span></template>
                </p>
                <p x-show="shownFix?.kind === 'print' && shownFix?.status === 'published'" class="text-[11px] text-muted">{{ __('در خود چاپ چنین آمده است، و متن همان‌گونه مانده است.') }}</p>
                <p x-show="shownFix?.reason" class="text-[11px] text-ink" x-text="shownFix?.reason"></p>
                {{-- the text's own link, when the mark lies in one: its click opened this instead (step 14.678) --}}
                <a x-show="via" :href="via?.href" class="block text-[11px] text-muted hover:text-cinnabar truncate" data-text-via>{!! __('پیوند همین تکه: :link', ['link' => '<b class="text-ink" x-text="via?.text"></b>']) !!} ←</a>
                <p class="text-[11px] text-muted pt-1 border-t border-line">
                    {!! __('از :name', ['name' => '<b class="text-ink" x-text="shownFix?.mine ? \'' . e(__('شما')) . '\' : shownFix?.name"></b>']) !!}
                    <template x-if="shownFix?.mine && shownFix?.status !== 'published'"><span> · <b class="text-ink" x-text="config.fixStatuses[shownFix.status]"></b></span></template>
                </p>
                <p x-show="shownFix?.mine && shownFix?.review_note" class="text-[11px] text-muted" x-text="'{{ __('یادداشت داور: :note') }}'.replace(':note', () => shownFix?.review_note)"></p>
                <div class="flex gap-3 text-[11px]">
                    <button type="button" x-show="shownFix?.mine && shownFix?.status === 'pending'" class="text-muted hover:text-red-600" @click="removeFix(shownFix)">{{ __('پس گرفتن') }}</button>
                    <button type="button" class="ms-auto text-muted hover:text-ink" @click="shownFix = null">{{ __('بستن') }}</button>
                </div>
            </div>

            {{-- linking the selection to a record (step 14.591) --}}
            <div x-show="linking" x-cloak x-transition.opacity @keydown.escape.window="linking = false"
                 class="fixed inset-x-0 bottom-0 sm:inset-auto sm:bottom-6 sm:start-6 z-50 sm:w-[26rem] p-4 bg-surface border border-line-strong shadow-2xl rounded-t-xl sm:rounded-xl space-y-3 text-sm" data-text-link-box>
                <div class="flex items-center gap-2">
                    <p class="font-bold text-ink">{{ __('پیوند این تکه به رکوردی از سایت') }}</p>
                    <button type="button" class="ms-auto text-muted hover:text-ink" @click="linking = false" aria-label="{{ __('بستن') }}">×</button>
                </div>
                <blockquote class="border-s-2 border-gold ps-2 text-xs text-muted font-lotus leading-6 max-h-20 overflow-y-auto" x-text="anchor ? '«' + anchor.quote + '»' : ''"></blockquote>
                <div class="flex gap-2">
                    <select x-model="target.type" @change="search()" class="rounded-lg border border-line-strong bg-paper px-2 py-1 text-xs text-ink">
                        <template x-for="(label, key) in config.targets" :key="key"><option :value="key" x-text="label" :selected="key === target.type"></option></template>
                    </select>
                    <input x-ref="q" x-model="q" @input.debounce.300ms="search()" maxlength="200" data-text-link-q
                           :placeholder="target.type === 'manuscript' ? '{{ __('پیوند یا شناسۀ نسخه') }}' : (target.type === 'page' ? '{{ __('نام منبع یا پیوند صفحه') }}' : '{{ __('نام، عنوان، پیوند یا شناسه') }}')"
                           class="flex-1 rounded-lg border border-line-strong bg-paper px-3 py-1 text-sm text-ink">
                </div>
                <ul class="max-h-48 overflow-y-auto divide-y divide-line border border-line rounded-lg" x-show="found.length" data-text-link-results>
                    <template x-for="r in found" :key="r.id">
                        <li><button type="button" class="block w-full text-start px-3 py-1.5 hover:bg-paper" :class="(target.type === 'page' ? pageSource?.source?.id : target.id) === r.id ? 'bg-paper' : ''" @click="pick(r)">
                            <span class="block text-ink font-semibold" x-text="r.label"></span><span class="block text-[11px] text-muted" x-text="r.sub"></span>
                        </button></li>
                    </template>
                </ul>
                <p x-show="q.length > 1 && ! found.length && ! searching && ! pageSource" class="text-xs text-muted">{{ __('رکوردی پیدا نشد.') }}</p>
                {{-- a page of the chosen source: its volume, when it has more than one, and the page (step 14.693) --}}
                <template x-if="target.type === 'page' && pageSource">
                    <div class="space-y-1.5 rounded-lg border border-line bg-paper/60 p-2.5 text-xs" data-text-link-page>
                        <p class="font-semibold text-ink" x-text="pageSource.source?.label"></p>
                        <p x-show="! pageSource.volumes.length" class="text-muted">{{ __('متن صفحه‌های این منبع در سایت نیست.') }}</p>
                        <div x-show="pageSource.volumes.length" class="flex flex-wrap items-center gap-2">
                            <label x-show="pageSource.volumes.length > 1" class="flex items-center gap-1 text-muted">{{ __('جلد') }}
                                <select x-model.number="target.id" class="rounded-lg border border-line-strong bg-paper px-2 py-0.5 text-ink" data-text-link-volume>
                                    <template x-for="v in pageSource.volumes" :key="v.id"><option :value="v.id" x-text="v.title || volumeName(v)" :selected="v.id === Number(target.id)"></option></template>
                                </select>
                            </label>
                            <label class="flex items-center gap-1 text-muted"><span x-text="pageSource.unit"></span>
                                <input x-ref="page" x-model="target.page" inputmode="numeric" maxlength="6" class="w-20 rounded-lg border border-line-strong bg-paper px-2 py-0.5 text-ink" data-text-link-page-number @keydown.enter.prevent="saveLink()">
                            </label>
                            <span x-show="pageVolume()" class="text-muted" x-text="pageRange()"></span>
                        </div>
                    </div>
                </template>
                <div class="flex flex-wrap items-center gap-1 text-xs text-muted">
                    {{ __('با نام') }} <input x-model="credit" maxlength="150" placeholder="{{ __('بی‌نام: «یک پژوهشگر»') }}" class="w-44 border border-line-strong rounded-sm px-2 py-0.5 bg-paper text-ink">
                    <span x-text="config.canPublish ? '{{ __('بی‌درنگ منتشر می‌شود.') }}' : '{{ __('پس از داوری منتشر می‌شود.') }}'"></span>
                </div>
                <div class="flex items-center gap-2 text-xs">
                    <span class="text-muted truncate" x-show="target.type === 'page' ? pageLabel() : target.row" x-text="'← ' + (target.type === 'page' ? pageLabel() : (target.row?.label ?? ''))"></span>
                    <button type="button" class="ms-auto px-3 py-1 text-muted hover:text-ink" @click="linking = false">{{ __('انصراف') }}</button>
                    <button type="button" class="px-4 py-1 rounded-full bg-cinnabar text-white font-bold disabled:opacity-60" :disabled="saving || ! linkReady()" @click="saveLink()" data-text-link-save>{{ __('پیوند بده') }}</button>
                </div>
            </div>

            {{-- a link's mark, clicked --}}
            <div x-show="shownLink" x-cloak @click.outside="shownLink = null" @keydown.escape.window="shownLink = null"
                 :style="{ left: px + 'px', top: py + 'px' }"
                 class="fixed z-40 -translate-x-1/2 mt-2 w-72 max-w-[90vw] p-3 bg-surface border border-line-strong shadow-xl rounded-lg text-sm space-y-1.5" data-text-link-shown>
                <p class="text-[11px] text-muted" x-text="shownLink?.target.type"></p>
                <a :href="shownLink?.target.url" class="block font-bold text-ink hover:text-cinnabar leading-relaxed" x-text="shownLink?.target.label"></a>
                <p x-show="shownLink?.target.sub" class="text-[11px] text-muted" x-text="shownLink?.target.sub"></p>
                {{-- the text's own link, when the mark lies in one: its click opened this instead (step 14.678) --}}
                <a x-show="via" :href="via?.href" class="block text-[11px] text-muted hover:text-cinnabar truncate" data-text-via>{!! __('پیوند همین تکه: :link', ['link' => '<b class="text-ink" x-text="via?.text"></b>']) !!} ←</a>
                <p class="text-[11px] text-muted pt-1 border-t border-line">
                    {!! __('پیوند از :name', ['name' => '<b class="text-ink" x-text="shownLink?.name"></b>']) !!}
                    <template x-if="shownLink?.mine && shownLink?.status !== 'published'"><span> · <b class="text-ink" x-text="config.statuses[shownLink.status]"></b></span></template>
                </p>
                <p x-show="shownLink?.mine && shownLink?.review_note" class="text-[11px] text-muted" x-text="'{{ __('یادداشت داور: :note') }}'.replace(':note', () => shownLink?.review_note)"></p>
                <div class="flex gap-3 text-[11px]">
                    <button type="button" x-show="shownLink?.mine" class="text-muted hover:text-red-600" @click="removeLink(shownLink)">{{ __('حذف پیوند') }}</button>
                    <button type="button" class="ms-auto text-muted hover:text-ink" @click="shownLink = null">{{ __('بستن') }}</button>
                </div>
            </div>

            <div x-show="writing" x-cloak x-transition.opacity @keydown.escape.window="writing = false"
                 class="fixed inset-x-0 bottom-0 sm:inset-auto sm:bottom-6 sm:start-6 z-50 sm:w-[26rem] p-4 bg-surface border border-line-strong shadow-2xl rounded-t-xl sm:rounded-xl space-y-3" data-text-note-box>
                <div class="flex items-center gap-2">
                    <p class="text-sm font-bold text-ink">{{ __('یادداشت روی تکه‌ای از متن') }}</p>
                    <span class="text-[11px] text-muted" x-text="pub ? '{{ __('عمومی، برای همۀ خوانندگان') }}' : '{{ __('فقط برای خودتان') }}'"></span>
                    <button type="button" class="ms-auto text-muted hover:text-ink" @click="writing = false" aria-label="{{ __('بستن') }}">×</button>
                </div>
                <blockquote class="border-s-2 border-gold ps-2 text-xs text-muted font-lotus leading-6 max-h-24 overflow-y-auto" x-text="anchor ? '«' + anchor.quote + '»' : ''"></blockquote>
                <textarea x-ref="body" x-model="body" rows="4" maxlength="20000" placeholder="{{ __('یادداشت شما…') }}"
                          @keydown.ctrl.enter.prevent="save()" @keydown.meta.enter.prevent="save()"
                          class="w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-sm text-ink leading-relaxed"></textarea>
                <div class="space-y-1 text-xs" data-text-note-public>
                    <label class="inline-flex items-center gap-1.5 text-ink"><input type="checkbox" x-model="pub"> {{ __('عمومی هم باشد') }}</label>
                    <div x-show="pub" x-cloak class="flex flex-wrap items-center gap-1 text-muted">
                        {{ __('با نام') }} <input x-model="credit" maxlength="150" placeholder="{{ __('بی‌نام: «یک پژوهشگر»') }}" class="w-44 border border-line-strong rounded-sm px-2 py-0.5 bg-paper text-ink">
                        <span x-text="config.canPublish ? '{{ __('بی‌درنگ منتشر می‌شود.') }}' : '{{ __('پس از داوری منتشر می‌شود.') }}'"></span>
                    </div>
                </div>
                <div class="flex items-center gap-2 text-xs">
                    <span class="text-muted">{{ __('Ctrl+Enter برای ذخیره') }}</span>
                    <button type="button" class="ms-auto px-3 py-1 text-muted hover:text-ink" @click="writing = false">{{ __('انصراف') }}</button>
                    <button type="button" class="px-4 py-1 rounded-full bg-cinnabar text-white font-bold disabled:opacity-60" :disabled="saving || ! body.trim()" @click="save()">{{ __('ذخیره') }}</button>
                </div>
            </div>

            <div x-show="shown" x-cloak @click.outside="close()" @keydown.escape.window="close()"
                 :style="{ left: px + 'px', top: py + 'px' }"
                 class="fixed z-40 -translate-x-1/2 mt-2 w-80 max-w-[90vw] p-3 bg-surface border border-gold shadow-xl rounded-lg text-sm space-y-2" data-text-note-shown>
                {{-- more than one note where the click fell (two pieces over each other): one at a time (step 14.678) --}}
                <div x-show="stack.length > 1" class="flex items-center gap-2 text-[11px] text-muted pb-1 border-b border-line" data-text-note-stack>
                    <span x-text="'{{ __('یادداشت :n از :count روی همین تکه') }}'.replace(':n', (stack.indexOf(shown?.id) + 1).toLocaleString('{{ \App\Support\JsStrings::locale() }}')).replace(':count', stack.length.toLocaleString('{{ \App\Support\JsStrings::locale() }}'))"></span>
                    <button type="button" class="ms-auto hover:text-cinnabar" @click.stop="step(-1)">{{ __('پیشین') }}</button>
                    <button type="button" class="hover:text-cinnabar" @click.stop="step(1)">{{ __('بعدی') }}</button>
                </div>
                <div class="text-ink leading-relaxed max-h-60 overflow-y-auto" x-html="shown?.html"></div>
                <p x-show="shown?.outcome" class="text-[11px]" :class="shown?.outcome_key === 'rejected' ? 'text-muted' : 'text-ink'" x-text="shown?.outcome" data-note-outcome></p>
                {{-- the text's own link, when the mark lies in one: its click opened this instead (step 14.678) --}}
                <a x-show="via" :href="via?.href" class="block text-[11px] text-muted hover:text-cinnabar truncate" data-text-via>{!! __('پیوند همین تکه: :link', ['link' => '<b class="text-ink" x-text="via?.text"></b>']) !!} ←</a>
                <template x-if="shown && ! shown.mine">
                    <div class="flex items-center gap-2 text-[11px] text-muted" data-text-note-by>
                        <span class="shrink-0 flex" x-html="shown.avatar"></span>
                        <span class="leading-snug">
                            <a x-show="shown.url" :href="shown.url" class="block text-xs font-bold text-ink hover:text-cinnabar" x-text="shown.name"></a>
                            <b x-show="! shown.url" class="block text-xs text-ink" x-text="shown.name"></b>
                            <span x-text="shown.date"></span>
                        </span>
                    </div>
                </template>
                <template x-if="shown && shown.mine">
                    <div class="space-y-1 text-[11px]">
                        <p class="text-muted" x-show="shown.public">
                            {{ __('عمومی') }}<span x-show="shown.credit" x-text="'{{ __('، با نام :name') }}'.replace(':name', () => shown.credit)"></span> · <b class="text-ink" x-text="config.statuses[shown.public]"></b>
                        </p>
                        <p class="text-muted" x-show="shown.public === 'rejected' && shown.review_note" x-text="'{{ __('یادداشت داور: :note') }}'.replace(':note', () => shown.review_note)"></p>
                        <div class="flex items-center gap-3 pt-1 border-t border-line">
                            <a href="{{ route('desk', ['tab' => 'notes']) }}" class="text-muted hover:text-cinnabar">{{ __('ویرایش در میز کار') }}</a>
                            <button type="button" class="text-muted hover:text-cinnabar" @click="setPublic(shown, ! shown.public)" x-text="shown.public ? '{{ __('خصوصی کن') }}' : '{{ __('عمومی کن') }}'" data-text-note-toggle></button>
                            <button type="button" class="text-muted hover:text-red-600" @click="remove(shown)">{{ __('حذف') }}</button>
                            <button type="button" class="ms-auto text-muted hover:text-ink" @click="close()">{{ __('بستن') }}</button>
                        </div>
                    </div>
                </template>
                <template x-if="shown && ! shown.mine">
                    <div class="flex pt-1 border-t border-line text-[11px]"><button type="button" class="ms-auto text-muted hover:text-ink" @click="close()">{{ __('بستن') }}</button></div>
                </template>
            </div>
        </div>
    </template>
    @if(in_array($type, ['source-page', 'source-item'], true))
        {{-- the notes in the margin beside the sheet, or beside an entry's text (step 14.687), each card level with its piece (step 14.678) --}}
        <template x-teleport="[data-note-rail]">
            <div class="contents" @click.document="active !== null && ! $event.target.closest('[data-desk-note], .note-rail') && activate(null)" @keydown.escape.window="activate(null)">
                {{-- a new note written in the margin, level with its piece (step 14.684) --}}
                <template x-if="draft">
                    <article class="note-card note-card--active note-card--draft" data-rail-note="draft" data-rail-draft @click.stop>
                        <div class="flex items-center gap-2 mb-1.5">
                            <span class="shrink-0 flex" x-html="config.myAvatar"></span>
                            <span class="text-[11px] text-muted leading-snug"><b class="block text-xs text-ink">{{ __('یادداشت تازه') }}</b><span x-text="pub ? '{{ __('عمومی، برای همۀ خوانندگان') }}' : '{{ __('فقط برای خودتان') }}'"></span></span>
                        </div>
                        <textarea x-ref="draftBody" x-model="body" rows="4" maxlength="20000" placeholder="{{ __('یادداشت شما…') }}" data-rail-draft-body
                                  @keydown.ctrl.enter.prevent="save()" @keydown.meta.enter.prevent="save()" @keydown.escape.stop="! body.trim() && cancelDraft()" @input="layout()"
                                  class="w-full rounded-md border border-line-strong bg-paper px-2 py-1.5 text-[0.8125rem] text-ink leading-relaxed"></textarea>
                        <div class="mt-1 space-y-1 text-[11px]">
                            <label class="inline-flex items-center gap-1.5 text-ink"><input type="checkbox" x-model="pub" @change="$nextTick(() => layout())"> {{ __('عمومی هم باشد') }}</label>
                            <div x-show="pub" x-cloak class="flex flex-wrap items-center gap-1 text-muted">
                                {{ __('با نام') }} <input x-model="credit" maxlength="150" placeholder="{{ __('بی‌نام: «یک پژوهشگر»') }}" class="w-full border border-line-strong rounded-sm px-2 py-0.5 bg-paper text-ink">
                                <span x-text="config.canPublish ? '{{ __('بی‌درنگ منتشر می‌شود.') }}' : '{{ __('پس از داوری منتشر می‌شود.') }}'"></span>
                            </div>
                        </div>
                        <div class="mt-1.5 flex items-center gap-2 text-[11px]">
                            <span class="text-muted">{{ __('Ctrl+Enter برای ذخیره') }}</span>
                            <button type="button" class="ms-auto text-muted hover:text-ink" @click="cancelDraft()">{{ __('انصراف') }}</button>
                            <button type="button" class="px-3 py-0.5 rounded-full bg-cinnabar text-white font-bold disabled:opacity-60" :disabled="saving || ! body.trim()" @click="save()" data-rail-draft-save>{{ __('ذخیره') }}</button>
                        </div>
                    </article>
                </template>
                <div class="note-rail__head" data-note-rail-head>
                    <span x-text="'{{ $type === 'source-item' ? __(':count یادداشت روی متن این مدخل') : __(':count یادداشت روی متن این صفحه') }}'.replace(':count', placed.length.toLocaleString('{{ \App\Support\JsStrings::locale() }}'))"></span>
                    <button type="button" class="ms-auto hover:text-cinnabar" @click="setMargin(false)">{{ __('پنهان کن') }}</button>
                </div>
                <svg class="note-line" :class="lineTone === 'public' ? 'note-line--public' : ''" aria-hidden="true" data-note-line><path :d="line"></path></svg>
                <template x-for="n in placed" :key="n.id">
                    <article class="note-card" :id="'rail-note-' + n.id" :data-rail-note="n.id" tabindex="0"
                             :class="{ 'note-card--public': ! n.mine, 'note-card--pending': n.mine && n.public === 'pending', 'note-card--hover': hover === n.id, 'note-card--active': active === n.id, 'note-card--editing': editing === n.id }"
                             @mouseenter="hoverOn(n.id)" @mouseleave="hoverOn(null)" @click="activate(n.id)" @keydown.enter="activate(n.id)">
                        {{-- the writer, with their picture --}}
                        <div class="flex items-center gap-2 mb-1.5" data-note-by>
                            <span class="shrink-0 flex" x-html="n.mine ? config.myAvatar : n.avatar"></span>
                            <div class="min-w-0 text-[11px] text-muted leading-snug">
                                <template x-if="n.mine">
                                    <span><b class="block text-xs text-ink">{{ __('یادداشت شما') }}</b><span x-show="n.public" x-text="config.statuses[n.public]"></span></span>
                                </template>
                                <template x-if="! n.mine">
                                    <span>
                                        <a x-show="n.url" :href="n.url" @click.stop class="block text-xs font-bold text-ink hover:text-cinnabar truncate" x-text="n.name"></a>
                                        <b x-show="! n.url" class="block text-xs text-ink truncate" x-text="n.name"></b>
                                        <span x-text="n.date"></span>
                                    </span>
                                </template>
                            </div>
                        </div>
                        <div x-show="editing !== n.id" class="note-card__body" :class="active === n.id ? '' : 'note-card__body--short'" x-html="n.html" data-note-body></div>
                        <p x-show="n.outcome && editing !== n.id" class="mt-1 text-[11px]" :class="n.outcome_key === 'rejected' ? 'text-muted' : 'text-ink'" x-text="n.outcome" data-note-outcome></p>
                        {{-- the writer's own note edited in its card (step 14.684) --}}
                        <template x-if="editing === n.id">
                            <div class="space-y-1.5 text-[11px]" @click.stop data-rail-edit>
                                <textarea x-model="editBody" rows="5" maxlength="20000" data-rail-edit-body
                                          @keydown.ctrl.enter.prevent="saveEdit(n)" @keydown.meta.enter.prevent="saveEdit(n)" @input="layout()"
                                          class="w-full rounded-md border border-line-strong bg-paper px-2 py-1.5 text-[0.8125rem] text-ink leading-relaxed"></textarea>
                                <p x-show="n.public === 'published' && ! config.canPublish" class="text-muted">{{ __('یادداشت ویرایش‌شده پیش از انتشار دوباره داوری می‌شود.') }}</p>
                                <div class="flex items-center gap-2">
                                    <button type="button" class="ms-auto text-muted hover:text-ink" @click="editing = null; $nextTick(() => layout())">{{ __('انصراف') }}</button>
                                    <button type="button" class="px-3 py-0.5 rounded-full bg-cinnabar text-white font-bold disabled:opacity-60" :disabled="saving || ! editBody.trim() || editBody.trim() === n.body" @click="saveEdit(n)" data-rail-edit-save>{{ __('ذخیره') }}</button>
                                </div>
                            </div>
                        </template>
                        {{-- a long note (`note-card--long`, set by layout()) shows its first three lines; «ادامه» opens the rest --}}
                        <button type="button" class="note-card__more note-card__more--open" @click.stop="activate(n.id)" data-note-more>{{ __('ادامه') }}</button>
                        <button type="button" class="note-card__more note-card__more--close" @click.stop="activate(null)">{{ __('کمتر') }}</button>
                        <template x-if="active === n.id && n.mine && editing !== n.id">
                            <div class="mt-1.5 space-y-1 text-[11px]" @click.stop>
                                <p class="text-muted" x-show="n.public && n.credit" x-text="'{{ __('عمومی، با نام :name') }}'.replace(':name', () => n.credit)"></p>
                                <p class="text-muted" x-show="n.public === 'rejected' && n.review_note" x-text="'{{ __('یادداشت داور: :note') }}'.replace(':note', () => n.review_note)"></p>
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 pt-1 border-t border-line">
                                    <button type="button" class="text-muted hover:text-cinnabar" @click="edit(n)" data-rail-edit-button>{{ __('ویرایش') }}</button>
                                    <button type="button" class="text-muted hover:text-cinnabar" @click="setPublic(n, ! n.public)" x-text="n.public ? '{{ __('خصوصی کن') }}' : '{{ __('عمومی کن') }}'"></button>
                                    <button type="button" class="text-muted hover:text-red-600" @click="remove(n)">{{ __('حذف') }}</button>
                                </div>
                            </div>
                        </template>
                    </article>
                </template>
            </div>
        </template>
        {{-- the margin shown or hidden, on a screen wide enough for it --}}
        <template x-teleport="[data-page-tools]">
            <x-ui.btn size="sm" x-show="wide && placed.length" x-cloak x-on:click="setMargin(! railOn)" ::aria-pressed="railOn ? 'true' : 'false'" data-note-margin-toggle>
                <span x-text="railOn ? '{{ __('پنهان کردن حاشیه') }}' : '{{ __('یادداشت‌ها در حاشیه') }}'">{{ __('یادداشت‌ها در حاشیه') }}</span>
            </x-ui.btn>
        </template>
    @endif
    {{-- the public notes of the page, as a list under the text; in the margin when it is shown --}}
    <template x-if="publicCount && ! railOn">
        <details class="basis-full text-[11px] text-muted" data-text-notes-public>
            <summary class="cursor-pointer" x-text="'{{ $type === 'source-item' ? __(':count یادداشت عمومی روی متن این مدخل') : __(':count یادداشت عمومی روی متن این صفحه') }}'.replace(':count', publicCount.toLocaleString('{{ \App\Support\JsStrings::locale() }}'))"></summary>
            <template x-for="n in notes.filter(n => n.public === 'published' && marks[n.id])" :key="n.id">
                <button type="button" class="block w-full text-start mt-1 p-2 rounded border border-line bg-paper text-ink space-y-1 hover:border-gold" @click="reveal(n, $event)">
                    <span class="block font-lotus text-muted" x-text="'«' + n.quote.slice(0, 120) + (n.quote.length > 120 ? '…' : '') + '»'"></span>
                    <span class="block" x-text="n.mine ? '{{ __('یادداشت شما') }}' : n.name"></span>
                </button>
            </template>
        </details>
    </template>
    {{-- notes whose piece is no longer in the text, as the text was changed since --}}
    <template x-if="lost.length">
        <details class="basis-full text-[11px] text-muted" data-text-notes-lost>
            <summary class="cursor-pointer" x-text="'{{ __(':count یادداشت که تکۀ متنش در این صفحه پیدا نشد') }}'.replace(':count', lost.length.toLocaleString('{{ \App\Support\JsStrings::locale() }}'))"></summary>
            <template x-for="n in lost" :key="n.id">
                <div class="mt-1 p-2 rounded border border-line bg-paper text-ink space-y-1">
                    <p class="font-lotus text-muted" x-text="'«' + n.quote + '»'"></p>
                    <div x-html="n.html"></div>
                    <div class="flex gap-3">
                        <button type="button" class="text-muted hover:text-cinnabar" @click="moving = (moving?.id === n.id ? null : n)" data-text-note-move
                                x-text="moving?.id === n.id ? '{{ __('انصراف از جابه‌جایی') }}' : '{{ __('جای تازه‌اش را در متن برگزینید') }}'"></button>
                        <button type="button" class="text-muted hover:text-red-600" @click="remove(n)">{{ __('حذف') }}</button>
                    </div>
                    <p x-show="moving?.id === n.id" class="text-ink">{{ __('تکۀ تازه را در متن انتخاب کنید و دکمۀ زیر آن را بزنید.') }}</p>
                </div>
            </template>
        </details>
    </template>
</div>
