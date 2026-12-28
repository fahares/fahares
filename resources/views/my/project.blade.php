@extends('layouts.app')

@section('title', $project->title . ' | ' . __('میز کار') . ' | ' . __('فهارس'))

@section('content')
{{-- A desk project (step 14.564): its title and description, edited in place; its bookmarks and notes in the user's
     order, moved by dragging or by the arrows and saved at once; and its records' bibliography. --}}
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6"
     x-data="{
        fmt(n) { return Number(n).toLocaleString(@js(\App\Support\JsStrings::locale())) },
        rows: @js($rows), statuses: @js($statuses),
        title: @js($project->title), description: @js($project->description ?? ''), editing: false, error: '',
        dragging: null,
        share: @js($sharing), shareName: @js($sharing['public_name'] ?? auth()->user()->name), copied: '',
        async setShare(body) {
            try { this.share = await this.request(@js(route('desk.projects.share', $project)), 'PATCH', body); this.shareName = this.share.public_name ?? this.shareName }
            catch (e) { alert(e?.message || '{{ __('ذخیره نشد؛ دوباره بکوشید.') }}') }
        },
        copy(url, what) { navigator.clipboard.writeText(url); this.copied = what; setTimeout(() => this.copied = '', 2000) },
        async request(url, method, body) {
            const res = await fetch(url, { method, body: body ? JSON.stringify(body) : null,
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) } });
            const data = await res.json().catch(() => ({}));
            if (! res.ok) throw data;
            return data;
        },
        async saveHead() {
            this.error = '';
            try {
                const p = await this.request(@js(route('desk.projects.update', $project)), 'PATCH', { title: this.title, description: this.description });
                this.title = p.title; this.description = p.description ?? ''; this.editing = false;
                document.title = p.title + @js(' | ' . __('میز کار') . ' | ' . __('فهارس'));
            } catch (e) { this.error = e?.errors?.title?.[0] ?? '{{ __('ذخیره نشد؛ دوباره بکوشید.') }}' }
        },
        async saveOrder() {
            try { await this.request(@js(route('desk.projects.order', $project)), 'POST', { items: this.rows.map(r => r.pid) }) }
            catch (e) { alert('{{ __('ترتیب ذخیره نشد؛ دوباره بکوشید.') }}') }
        },
        move(i, by) {
            const j = i + by;
            if (j < 0 || j >= this.rows.length) return;
            const [row] = this.rows.splice(i, 1); this.rows.splice(j, 0, row); this.saveOrder();
        },
        over(i) {
            if (this.dragging === null || this.dragging === i) return;
            const [row] = this.rows.splice(this.dragging, 1); this.rows.splice(i, 0, row); this.dragging = i;
        },
        async remove(r) {
            try {
                await this.request(@js(route('desk.projects.remove', $project)), 'DELETE', { type: r.kind, id: r.id });
                this.rows = this.rows.filter(x => x.pid !== r.pid);
            } catch (e) { alert('{{ __('برداشته نشد؛ دوباره بکوشید.') }}') }
        },
     }">

    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('desk') }}" class="hover:text-cinnabar">{{ __('میز کار') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('desk', ['tab' => 'projects']) }}" class="hover:text-cinnabar">{{ __('پروژه‌ها') }}</a>
    </nav>

    <header class="bg-surface p-6 rounded-sm border border-line shadow-sm space-y-3">
        <div x-show="! editing" class="space-y-2">
            <div class="flex items-start gap-3">
                <h1 class="flex-1 font-naskh text-2xl sm:text-3xl font-bold text-ink leading-relaxed" x-text="title">{{ $project->title }}</h1>
                <button type="button" class="text-xs text-muted hover:text-cinnabar mt-2" @click="editing = true">{{ __('ویرایش') }}</button>
            </div>
            <p x-show="description" class="text-sm text-muted whitespace-pre-line leading-relaxed" x-text="description">{{ $project->description }}</p>
        </div>
        <form x-show="editing" x-cloak class="space-y-2" @submit.prevent="saveHead()">
            <input type="text" x-model="title" maxlength="120" required class="w-full rounded-lg border border-line-strong bg-paper px-3 py-1.5 text-lg font-bold text-ink">
            <textarea x-model="description" rows="3" maxlength="5000" placeholder="{{ __('شرح (اختیاری)') }}" class="w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-sm text-ink leading-relaxed"></textarea>
            <p x-show="error" class="text-xs text-red-600" x-text="error"></p>
            <div class="flex gap-2 justify-end text-xs">
                <button type="button" class="px-3 py-1 text-muted hover:text-ink" @click="editing = false">{{ __('انصراف') }}</button>
                <button class="px-4 py-1 rounded-full bg-cinnabar text-white font-bold">{{ __('ذخیره') }}</button>
            </div>
        </form>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 pt-2 border-t border-line text-xs" data-project-bibliography>
            <span class="text-muted">{{ __('فهرست منابع:') }}</span>
            <a href="{{ route('desk.projects.bibliography', [$project, 'txt']) }}" class="text-cinnabar hover:underline">{{ __('متن') }}</a>
            <a href="{{ route('desk.projects.bibliography', [$project, 'bib']) }}" class="text-cinnabar hover:underline" title="{{ __('برای Zotero و JabRef') }}">BibTeX</a>
            <a href="{{ route('desk.projects.bibliography', [$project, 'ris']) }}" class="text-cinnabar hover:underline" title="{{ __('برای EndNote، Mendeley و Zotero') }}">RIS</a>
            <a href="{{ route('desk.projects.bibliography', [$project, 'json']) }}" class="text-cinnabar hover:underline" title="{{ __('برای Zotero، Pandoc و پردازشگرهای CSL') }}">CSL-JSON</a>
            <form method="post" action="{{ route('desk.projects.destroy', $project) }}" class="ms-auto"
                  onsubmit="return confirm('{{ __('این پروژه پاک شود؟ نشان‌ها و یادداشت‌هایش در میز کار می‌مانند.') }}')">
                @csrf @method('DELETE')
                <button class="text-muted hover:text-red-600">{{ __('پاک کردن پروژه') }}</button>
            </form>
        </div>
    </header>

    {{-- sharing (step 14.575): a read-only link, a public list, and whether its notes are shown --}}
    <section class="bg-surface p-4 rounded-sm border border-line space-y-3 text-sm" data-project-sharing>
        <h2 class="text-xs font-bold text-ink">{{ __('اشتراک') }}</h2>
        <div class="flex flex-wrap items-center gap-2">
            <label class="inline-flex items-center gap-1.5"><input type="checkbox" :checked="!! share.link" @change="setShare({ link: $event.target.checked })" data-share-link> {{ __('پیوند فقط‌خواندنی') }}</label>
            <template x-if="share.link">
                <span class="flex items-center gap-2 min-w-0">
                    <input :value="share.link" readonly class="w-72 max-w-full text-xs border border-line-strong rounded-sm px-2 py-1 bg-paper text-muted" dir="ltr" @focus="$event.target.select()">
                    <button type="button" class="text-xs text-cinnabar hover:underline" @click="copy(share.link, 'link')" x-text="copied === 'link' ? '{{ __('رونوشت شد') }}' : '{{ __('رونوشت') }}'"></button>
                </span>
            </template>
        </div>
        <p class="text-[11px] text-muted -mt-2">{{ __('هر کس این پیوند را داشته باشد پروژه را می‌بیند؛ در جست‌وجوگرها نمی‌آید. با برداشتن و دوباره زدن، پیوند تازه‌ای ساخته می‌شود و پیوند پیشین از کار می‌افتد.') }}</p>
        <div class="flex flex-wrap items-center gap-2">
            <label class="inline-flex items-center gap-1.5"><input type="checkbox" :checked="!! share.public" @if(! auth()->user()->hasVerifiedEmail()) :disabled="! share.public" @endif @change="setShare({ public: $event.target.checked, public_name: shareName })" data-share-public> {{ __('انتشار در «فهرست‌های پژوهشگران»') }}</label>
            <span class="inline-flex items-center gap-1 text-xs text-muted">{{ __('با نام') }}
                <input x-model="shareName" maxlength="150" class="w-44 text-xs border border-line-strong rounded-sm px-2 py-1 bg-paper text-ink" @change="share.public && setShare({ public_name: shareName })" data-share-name>
            </span>
            <template x-if="share.public"><a :href="share.public" class="text-xs text-cinnabar hover:underline">{{ __('دیدن فهرست عمومی ←') }}</a></template>
        </div>
        @unless(auth()->user()->hasVerifiedEmail())
            <p class="text-[11px] text-muted -mt-2"><a href="{{ route('verification.notice') }}" class="text-cinnabar hover:underline">{{ __('برای انتشار فهرست، نخست ایمیل خود را تأیید کنید.') }}</a></p>
        @endunless
        <label class="inline-flex items-center gap-1.5"><input type="checkbox" :checked="share.notes" @change="setShare({ notes: $event.target.checked })" data-share-notes> {{ __('یادداشت‌های پروژه هم دیده شوند') }}</label>
        <p class="text-[11px] text-muted -mt-2">{{ __('وضعیت نشان‌ها («باید دید»، «تصویر دارم» و…) هیچ‌گاه دیده نمی‌شود. یادداشت‌هایی که در پروژه نیستند هم دیده نمی‌شوند.') }}</p>
    </section>

    <ol class="space-y-2" data-project-items>
        <template x-for="(r, i) in rows" :key="r.pid">
            <li class="flex items-stretch gap-2 bg-surface rounded-sm border shadow-sm transition"
                :class="dragging === i ? 'border-gold opacity-60' : 'border-line'" data-project-row
                draggable="true" @dragstart="dragging = i; $event.dataTransfer.effectAllowed = 'move'"
                @dragover.prevent="over(i)" @dragend="dragging = null; saveOrder()">
                <div class="flex flex-col items-center justify-center gap-0.5 px-1.5 border-e border-line text-muted cursor-grab select-none" title="{{ __('برای جابه‌جایی بکشید') }}">
                    <button type="button" class="hover:text-cinnabar leading-none" @click="move(i, -1)" :disabled="i === 0" aria-label="{{ __('بالاتر') }}">▲</button>
                    <span class="text-[10px]" x-text="fmt(i + 1)"></span>
                    <button type="button" class="hover:text-cinnabar leading-none" @click="move(i, 1)" :disabled="i === rows.length - 1" aria-label="{{ __('پایین‌تر') }}">▼</button>
                </div>
                <div class="min-w-0 flex-1 py-3 space-y-1">
                    <template x-if="r.kind !== 'note'">
                        <div class="space-y-0.5">
                            <p class="text-[11px] text-muted"><span class="font-bold text-cinnabar" x-text="r.type"></span><template x-if="r.status"><span> · <b class="text-ink" x-text="statuses[r.status]"></b></span></template></p>
                            <template x-if="r.url"><a :href="r.url" class="block font-naskh text-lg font-bold text-ink hover:text-cinnabar leading-relaxed" x-text="r.title"></a></template>
                            <template x-if="! r.url"><p class="font-naskh text-lg font-bold text-muted" x-text="r.title"></p></template>
                            <p x-show="r.sub" class="text-sm text-muted" x-text="r.sub"></p>
                        </div>
                    </template>
                    <template x-if="r.kind === 'note'">
                        <div class="space-y-1">
                            <p class="text-[11px] text-muted"><span class="font-bold text-cinnabar">{{ __('یادداشت') }}</span> · <span x-text="r.note.updated"></span></p>
                            <h2 x-show="r.note.title" class="font-bold text-ink" x-text="r.note.title"></h2>
                            <div class="text-sm text-ink leading-loose break-words line-clamp-6" x-html="r.note.html"></div>
                        </div>
                    </template>
                </div>
                <button type="button" class="px-3 text-[11px] text-muted hover:text-red-600 shrink-0" @click="remove(r)" title="{{ __('برداشتن از پروژه؛ در میز کار می‌ماند') }}">{{ __('برداشتن') }}</button>
            </li>
        </template>
        <li x-show="! rows.length" class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">
            {{ __('این پروژه هنوز خالی است. در زبانۀ نشان‌ها یا یادداشت‌های میز کار، یا از دکمۀ «وضعیت و پروژه» در صفحۀ هر رکورد، مواردی به آن بیفزایید.') }}
        </li>
    </ol>
</div>
@endsection
