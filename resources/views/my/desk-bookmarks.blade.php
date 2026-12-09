{{-- The desk's bookmarks tab (steps 14.551 and 14.561): filters, the rows with their folder, and how many notes each
     record has. Inside the desk's x-data, whose `send` saves a row. --}}
@php
    use App\Support\Num;
    $types = \App\Models\Bookmark::TYPES;
    $here = fn (array $change) => route('desk', array_filter(array_merge($filters, ['tab' => 'bookmarks', 'page' => null], $change), fn ($v) => $v !== null && $v !== '' && $v !== 'new'));
    $tab = 'px-3 py-1 rounded-full border text-xs transition';
@endphp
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
            <input type="hidden" name="tab" value="bookmarks">
            <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="جستجو در عنوان"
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
                x-data="{ gone: false, editing: false, folder: @js($b->folder ?? ''),
                    async remove() { await this.send({{ $b->id }}, 'DELETE'); this.gone = true },
                    async save() { const r = await this.send({{ $b->id }}, 'PATCH', { folder: this.folder }); this.folder = r.folder ?? ''; this.editing = false },
                }" x-show="! gone" x-transition>
                <div class="flex items-start gap-3">
                    <div class="min-w-0 flex-1 space-y-1">
                        <p class="text-[11px] text-muted">
                            <span class="font-bold text-cinnabar">{{ $types[$b->type()][1] }}</span>
                            <template x-if="folder"><span> · 📁 <a :href="@js(route('desk') . '?tab=bookmarks&folder=') + encodeURIComponent(folder)" class="hover:text-cinnabar" x-text="folder"></a></span></template>
                            <span> · {{ \App\Support\LocalDate::format($b->created_at, 'long') }}</span>
                        </p>
                        @if($row)
                            <a href="{{ $row['url'] }}" class="block font-naskh text-lg font-bold text-ink hover:text-cinnabar leading-relaxed">{{ $row['title'] }}</a>
                            @if($row['sub'])<p class="text-sm text-muted">{{ $row['sub'] }}</p>@endif
                        @else
                            <p class="font-naskh text-lg font-bold text-muted leading-relaxed">{{ $b->title ?: 'رکورد' }}</p>
                            <p class="text-xs text-muted">این رکورد دیگر در فهارس نیست.</p>
                        @endif
                        @if($n = $noteCounts[$b->bookmarkable_type . ':' . $b->bookmarkable_id . ':' . $b->page] ?? 0)
                            <a href="{{ route('desk', ['tab' => 'notes', 'q' => $b->title]) }}" class="inline-block text-xs text-cinnabar hover:underline">{{ Num::num($n) }} یادداشت</a>
                        @endif
                    </div>
                    <div class="flex flex-col items-end gap-1 text-[11px] shrink-0">
                        <button type="button" class="text-muted hover:text-cinnabar" @click="editing = ! editing">پوشه</button>
                        <button type="button" class="text-muted hover:text-red-600" @click="remove()">برداشتن</button>
                    </div>
                </div>
                <form x-show="editing" x-cloak class="mt-3 flex flex-wrap gap-2 items-start"
                      @submit.prevent="save()">
                    <input type="text" x-model="folder" maxlength="80" list="desk-folders" placeholder="پوشه" class="rounded-lg border border-line-strong bg-paper px-2 py-1.5 text-sm text-ink">
                    <button class="px-3 py-1.5 rounded-full bg-cinnabar text-white text-xs font-bold">ذخیره</button>
                </form>
            </li>
        @empty
            <li class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">
                @if($total)
                    نشانی با این جستجو یافت نشد. <a href="{{ route('desk', ['tab' => 'bookmarks']) }}" class="text-cinnabar hover:underline">همۀ نشان‌ها</a>
                @else
                    هنوز نشانی نگذاشته‌اید. در صفحۀ هر نسخه، اثر، شخص، کتابخانه یا صفحۀ منبع، دکمۀ «نشان بگذار» را بزنید تا اینجا بیاید.
                @endif
            </li>
        @endforelse
    </ul>
    <datalist id="desk-folders">@foreach($folders as $f)<option value="{{ $f }}"></option>@endforeach</datalist>

    {{ $bookmarks->links() }}
