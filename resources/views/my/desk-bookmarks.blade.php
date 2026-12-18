{{-- The desk's bookmarks tab (steps 14.551, 14.561 and 14.564): filters, the rows with their status and projects,
     and how many notes each record has. Inside the desk's x-data, whose `send` saves a row. --}}
@php
    use App\Support\Num;
    $types = \App\Models\Bookmark::TYPES;
    $here = fn (array $change) => route('desk', array_filter(array_merge($filters, ['tab' => 'bookmarks', 'page' => null], $change), fn ($v) => $v !== null && $v !== '' && $v !== 'new'));
    $tab = 'px-3 py-1 rounded-full border text-xs transition';
@endphp
    <div class="space-y-3">
        <nav class="flex flex-wrap items-center gap-1.5" aria-label="{{ __('نوع نشان‌ها') }}">
            <a href="{{ $here(['type' => null]) }}" class="{{ $tab }} {{ ! $filters['type'] ? 'border-gold bg-gold/10 text-cinnabar font-bold' : 'border-line-strong text-muted hover:text-cinnabar' }}">{{ __('همه :count', ['count' => Num::num($total)]) }}</a>
            @foreach($types as $key => [, $label])
                @if($counts[$key] ?? 0)
                    <a href="{{ $here(['type' => $key]) }}" class="{{ $tab }} {{ $filters['type'] === $key ? 'border-gold bg-gold/10 text-cinnabar font-bold' : 'border-line-strong text-muted hover:text-cinnabar' }}">{{ __($label) }} {{ Num::num($counts[$key]) }}</a>
                @endif
            @endforeach
        </nav>
        <form method="get" action="{{ route('desk') }}" class="flex flex-wrap items-center gap-2 text-xs">
            @if($filters['type'])<input type="hidden" name="type" value="{{ $filters['type'] }}">@endif
            @if($filters['project'])<input type="hidden" name="project" value="{{ $filters['project'] }}">@endif
            @if($filters['tag'])<input type="hidden" name="tag" value="{{ $filters['tag'] }}">@endif
            <input type="hidden" name="tab" value="bookmarks">
            <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="{{ __('جستجو در عنوان') }}"
                   class="flex-1 min-w-[12rem] rounded-full border border-line-strong bg-surface px-3 py-1.5 text-sm text-ink">
            <select name="status" class="rounded-full border border-line-strong bg-surface px-3 py-1.5 text-ink" onchange="this.form.submit()" aria-label="{{ __('وضعیت') }}">
                <option value="">{{ __('همۀ وضعیت‌ها') }}</option>
                @foreach($statuses as $key => $label)<option value="{{ $key }}" @selected($filters['status'] === $key)>{{ __($label) }}</option>@endforeach
                <option value="-" @selected($filters['status'] === '-')>{{ __('بی وضعیت') }}</option>
            </select>
            @if($projects->isNotEmpty())
                <select name="project" class="rounded-full border border-line-strong bg-surface px-3 py-1.5 text-ink" onchange="this.form.submit()" aria-label="{{ __('پروژه') }}">
                    <option value="">{{ __('همۀ پروژه‌ها') }}</option>
                    @foreach($projects as $p)<option value="{{ $p->id }}" @selected((string) $filters['project'] === (string) $p->id)>{{ $p->title }}</option>@endforeach
                    <option value="-" @selected($filters['project'] === '-')>{{ __('بیرون از پروژه‌ها') }}</option>
                </select>
            @endif
            <select name="sort" class="rounded-full border border-line-strong bg-surface px-3 py-1.5 text-ink" onchange="this.form.submit()">
                <option value="new">{{ __('تازه‌ترین') }}</option>
                <option value="title" @selected($filters['sort'] === 'title')>{{ __('بر پایۀ عنوان') }}</option>
            </select>
            <button class="px-3 py-1.5 rounded-full bg-cinnabar text-white font-bold">{{ __('جستجو') }}</button>
            @if($total)
                <a href="{{ route('desk.export', array_filter(array_merge($filters, ['sort' => null]))) }}" class="ms-auto text-muted hover:text-cinnabar" title="{{ __('فهرست همین نشان‌ها در پروندۀ CSV') }}">{{ __('خروجی CSV') }}</a>
            @endif
        </form>
        <x-desk-tags :tags="$tagList" :current="$filters['tag']" :url="fn ($tag) => $here(['tag' => $tag])" />
    </div>

    <ul class="space-y-3" data-desk-list>
        @forelse($bookmarks as $b)
            @php $row = $b->row; @endphp
            <li class="bg-surface p-4 rounded-sm border border-line shadow-sm" data-bookmark-row
                x-data="{ gone: false, editing: false, id: {{ $b->id }}, status: @js($b->status ?? ''), inProjects: @js($inProjects[$b->id] ?? []), tags: @js($b->tags ?? []),
                    async setTags(value) { const r = await this.send(this.id, 'PATCH', { tags: value }); this.tags = r.tags ?? [] },
                    async remove() { await this.send(this.id, 'DELETE'); this.gone = true },
                    async setStatus(value) { const r = await this.send(this.id, 'PATCH', { status: value || null }); this.status = r.status ?? '' },
                }" x-show="! gone" x-transition @projects-changed="inProjects = $event.detail">
                <div class="flex items-start gap-3">
                    <div class="min-w-0 flex-1 space-y-1">
                        <p class="text-[11px] text-muted">
                            <span class="font-bold text-cinnabar">{{ __($types[$b->type()][1]) }}</span>
                            <template x-if="status"><span> · <span class="text-ink font-bold" x-text="@js(collect($statuses)->map(fn ($l) => __($l)))[status]"></span></span></template>
                            <span> · {{ \App\Support\LocalDate::format($b->created_at, 'long') }}</span>
                        </p>
                        @if($row)
                            <a href="{{ $row['url'] }}" class="block font-naskh text-lg font-bold text-ink hover:text-cinnabar leading-relaxed">{{ $row['title'] }}</a>
                            @if($row['sub'])<p class="text-sm text-muted">{{ $row['sub'] }}</p>@endif
                        @else
                            <p class="font-naskh text-lg font-bold text-muted leading-relaxed">{{ $b->title ?: __('رکورد') }}</p>
                            <p class="text-xs text-muted">{{ __('این رکورد دیگر در فهارس نیست.') }}</p>
                        @endif
                        <div x-show="tags.length" class="flex flex-wrap gap-1 pt-0.5" data-bookmark-tags>
                            <template x-for="t in tags" :key="t">
                                <a :href="@js($here(['tag' => '__T__'])).replace('__T__', encodeURIComponent(t))" class="px-2 py-0.5 rounded-full bg-paper border border-line text-[11px] text-muted hover:text-cinnabar" x-text="'#' + t"></a>
                            </template>
                        </div>
                        <div x-show="inProjects.length" class="flex flex-wrap gap-1 pt-0.5">
                            <template x-for="p in inProjects" :key="p.id">
                                <a :href="@js(\App\Support\Locales::to('/my/desk/projects')) + '/' + p.id" class="px-2 py-0.5 rounded-full border border-gold/60 text-[11px] text-ink hover:text-cinnabar" x-text="p.title"></a>
                            </template>
                        </div>
                        @if($n = $noteCounts[$b->bookmarkable_type . ':' . $b->bookmarkable_id . ':' . $b->page] ?? 0)
                            <a href="{{ route('desk', ['tab' => 'notes', 'q' => $b->title]) }}" class="inline-block text-xs text-cinnabar hover:underline">{{ trans_choice(':count یادداشت', $n, ['count' => Num::num($n)]) }}</a>
                        @endif
                    </div>
                    <div class="flex flex-col items-end gap-1 text-[11px] shrink-0">
                        <button type="button" class="text-muted hover:text-cinnabar" @click="editing = ! editing">{{ __('وضعیت، پروژه و برچسب') }}</button>
                        <button type="button" class="text-muted hover:text-red-600" @click="remove()">{{ __('برداشتن') }}</button>
                    </div>
                </div>
                <div x-show="editing" x-cloak class="mt-3 grid gap-3 sm:grid-cols-2 rounded-lg border border-line bg-paper p-3">
                    <label class="block text-[11px] text-muted">{{ __('وضعیت') }}
                        <select class="mt-1 w-full rounded-lg border border-line-strong bg-surface px-2 py-1.5 text-sm text-ink" :value="status" @change="setStatus($event.target.value)">
                            <option value="">{{ __('بی وضعیت') }}</option>
                            @foreach($statuses as $key => $label)<option value="{{ $key }}">{{ __($label) }}</option>@endforeach
                        </select>
                    </label>
                    <template x-if="editing"><x-project-picker kind="bookmark" id-expr="id" /></template>
                    <label class="block text-[11px] text-muted sm:col-span-2">{{ __('برچسب‌ها، با ویرگول جدا') }}
                        <input type="text" :value="tags.join('{{ __('،') }}')" @change="setTags($event.target.value)" maxlength="400" placeholder="{{ __('مثلاً: تصحیح، منطق، دیدنی در سفر قم') }}" data-bookmark-tags-input
                               class="mt-1 w-full rounded-lg border border-line-strong bg-surface px-2 py-1.5 text-sm text-ink">
                    </label>
                </div>
            </li>
        @empty
            <li class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">
                @if($total)
                    {{ __('نشانی با این جستجو یافت نشد.') }} <a href="{{ route('desk', ['tab' => 'bookmarks']) }}" class="text-cinnabar hover:underline">{{ __('همۀ نشان‌ها') }}</a>
                @else
                    {{ __('هنوز نشانی نگذاشته‌اید. در صفحۀ هر نسخه، اثر، شخص، کتابخانه یا صفحۀ منبع، دکمۀ «نشان بگذار» را بزنید تا اینجا بیاید.') }}
                @endif
            </li>
        @endforelse
    </ul>

    {{ $bookmarks->links() }}
