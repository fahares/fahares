@extends('layouts.app')

@section('title', 'میز کار | فهارس')
@section('meta_description', 'نسخه‌ها، آثار، اشخاص، کتابخانه‌ها و صفحه‌های منابعی که در فهارس نشان گذاشته‌اید')

@section('content')
@php
    use App\Support\Num;
    $types = \App\Models\Bookmark::TYPES;
    $here = fn (array $change) => route('desk', array_filter(array_merge($filters, ['page' => null], $change), fn ($v) => $v !== null && $v !== '' && $v !== 'new'));
    $tab = 'px-3 py-1 rounded-full border text-xs transition';
@endphp
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6"
     x-data="{
        csrf: @js(csrf_token()), base: @js(url('/my/desk/bookmarks')),
        async send(id, method, body) {
            const res = await fetch(this.base + '/' + id, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf }, body: body ? JSON.stringify(body) : null });
            if (! res.ok) { alert('ذخیره نشد؛ دوباره بکوشید.'); throw new Error(res.status); }
            return res.json();
        },
     }">

    <div class="bg-surface p-6 sm:p-8 rounded-sm border border-line shadow-sm space-y-5">
        <div class="flex items-center gap-3">
            <a href="{{ route('profile') }}" title="تصویر کاربر"><x-ui.avatar :user="auth()->user()" size="lg" /></a>
            <div class="min-w-0">
                <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink leading-relaxed">میز کار</h1>
                <p class="mt-1 text-xs text-muted">رکوردها و صفحه‌هایی که با دکمۀ «نشان بگذار» نگه داشته‌اید، با یادداشت و پوشه‌ای که فقط خودتان می‌بینید.</p>
            </div>
        </div>
        <dl class="grid grid-cols-3 gap-3 text-center" data-desk-summary>
            @foreach([['pending', 'پیشنهاد در انتظار داوری', route('my.suggestions')], ['messages', 'پیام تازه', route('my.messages')], ['notifications', 'اعلان خوانده‌نشده', route('notifications.index')]] as [$key, $label, $url])
                <a href="{{ $url }}" class="p-3 rounded-sm bg-paper border border-line hover:border-gold transition">
                    <dd class="text-xl font-bold {{ $summary[$key] ? 'text-cinnabar' : 'text-muted' }}">{{ Num::num($summary[$key]) }}</dd>
                    <dt class="text-[11px] text-muted">{{ $label }}</dt>
                </a>
            @endforeach
        </dl>
    </div>

    <div class="space-y-3">
        <nav class="flex flex-wrap items-center gap-1.5" aria-label="نوع نشان‌ها">
            <a href="{{ $here(['type' => null]) }}" class="{{ $tab }} {{ ! $filters['type'] ? 'border-gold bg-gold/10 text-cinnabar font-bold' : 'border-line-strong text-muted hover:text-cinnabar' }}">همه {{ Num::num($total) }}</a>
            @foreach($types as $key => [, $label])
                @if($counts[$key] ?? 0)
                    <a href="{{ $here(['type' => $key]) }}" class="{{ $tab }} {{ $filters['type'] === $key ? 'border-gold bg-gold/10 text-cinnabar font-bold' : 'border-line-strong text-muted hover:text-cinnabar' }}">{{ $label }} {{ Num::num($counts[$key]) }}</a>
                @endif
            @endforeach
        </nav>
        <form method="get" action="{{ route('desk') }}" class="flex flex-wrap items-center gap-2 text-xs">
            @if($filters['type'])<input type="hidden" name="type" value="{{ $filters['type'] }}">@endif
            <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="جستجو در عنوان و یادداشت"
                   class="flex-1 min-w-[12rem] rounded-full border border-line-strong bg-surface px-3 py-1.5 text-sm text-ink">
            @if($folders)
                <select name="folder" class="rounded-full border border-line-strong bg-surface px-3 py-1.5 text-ink" onchange="this.form.submit()">
                    <option value="">همۀ پوشه‌ها</option>
                    @foreach($folders as $f)<option value="{{ $f }}" @selected($filters['folder'] === $f)>{{ $f }}</option>@endforeach
                    <option value="-" @selected($filters['folder'] === '-')>بی پوشه</option>
                </select>
            @endif
            <select name="sort" class="rounded-full border border-line-strong bg-surface px-3 py-1.5 text-ink" onchange="this.form.submit()">
                <option value="new">تازه‌ترین</option>
                <option value="title" @selected($filters['sort'] === 'title')>بر پایۀ عنوان</option>
            </select>
            <button class="px-3 py-1.5 rounded-full bg-cinnabar text-white font-bold">جستجو</button>
            @if($total)
                <a href="{{ route('desk.export', array_filter(array_merge($filters, ['sort' => null]))) }}" class="ms-auto text-muted hover:text-cinnabar" title="فهرست همین نشان‌ها در پروندۀ CSV">خروجی CSV</a>
            @endif
        </form>
    </div>

    <ul class="space-y-3" data-desk-list>
        @forelse($bookmarks as $b)
            @php $row = $b->row; @endphp
            <li class="bg-surface p-4 rounded-sm border border-line shadow-sm" data-bookmark-row
                x-data="{ gone: false, editing: false, note: @js($b->note ?? ''), folder: @js($b->folder ?? ''),
                    async remove() { await this.send({{ $b->id }}, 'DELETE'); this.gone = true },
                    async save() { const r = await this.send({{ $b->id }}, 'PATCH', { note: this.note, folder: this.folder }); this.note = r.note ?? ''; this.folder = r.folder ?? ''; this.editing = false },
                }" x-show="! gone" x-transition>
                <div class="flex items-start gap-3">
                    <div class="min-w-0 flex-1 space-y-1">
                        <p class="text-[11px] text-muted">
                            <span class="font-bold text-cinnabar">{{ $types[$b->type()][1] }}</span>
                            <template x-if="folder"><span> · 📁 <a :href="@js(route('desk') . '?folder=') + encodeURIComponent(folder)" class="hover:text-cinnabar" x-text="folder"></a></span></template>
                            <span> · {{ \App\Support\LocalDate::format($b->created_at, 'long') }}</span>
                        </p>
                        @if($row)
                            <a href="{{ $row['url'] }}" class="block font-naskh text-lg font-bold text-ink hover:text-cinnabar leading-relaxed">{{ $row['title'] }}</a>
                            @if($row['sub'])<p class="text-sm text-muted">{{ $row['sub'] }}</p>@endif
                        @else
                            <p class="font-naskh text-lg font-bold text-muted leading-relaxed">{{ $b->title ?: 'رکورد' }}</p>
                            <p class="text-xs text-muted">این رکورد دیگر در فهارس نیست.</p>
                        @endif
                        <p class="text-sm text-ink whitespace-pre-line leading-relaxed bg-paper border-r-2 border-gold px-3 py-1.5" x-show="note && ! editing" x-text="note" x-cloak>{{ $b->note }}</p>
                    </div>
                    <div class="flex flex-col items-end gap-1 text-[11px] shrink-0">
                        <button type="button" class="text-muted hover:text-cinnabar" @click="editing = ! editing">یادداشت و پوشه</button>
                        <button type="button" class="text-muted hover:text-red-600" @click="remove()">برداشتن</button>
                    </div>
                </div>
                <form x-show="editing" x-cloak class="mt-3 grid gap-2 sm:grid-cols-[12rem_1fr_auto] items-start"
                      @submit.prevent="save()">
                    <input type="text" x-model="folder" maxlength="80" list="desk-folders" placeholder="پوشه" class="rounded-lg border border-line-strong bg-paper px-2 py-1.5 text-sm text-ink">
                    <textarea x-model="note" maxlength="2000" rows="2" placeholder="یادداشت خصوصی" class="rounded-lg border border-line-strong bg-paper px-2 py-1.5 text-sm text-ink leading-relaxed"></textarea>
                    <button class="px-3 py-1.5 rounded-full bg-cinnabar text-white text-xs font-bold">ذخیره</button>
                </form>
            </li>
        @empty
            <li class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">
                @if($total)
                    نشانی با این جستجو یافت نشد. <a href="{{ route('desk') }}" class="text-cinnabar hover:underline">همۀ نشان‌ها</a>
                @else
                    هنوز نشانی نگذاشته‌اید. در صفحۀ هر نسخه، اثر، شخص، کتابخانه یا صفحۀ منبع، دکمۀ «نشان بگذار» را بزنید تا اینجا بیاید.
                @endif
            </li>
        @endforelse
    </ul>
    <datalist id="desk-folders">@foreach($folders as $f)<option value="{{ $f }}"></option>@endforeach</datalist>

    {{ $bookmarks->links() }}
</div>
@endsection
