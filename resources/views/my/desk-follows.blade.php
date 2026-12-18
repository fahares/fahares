{{-- The desk's saved searches and followed records (step 14.569). Each morning `desk:check-follows` keeps the
     results a saved search gained and the news of a followed work, person or library; they show here until seen. --}}
@php
    use App\Support\Num;
    $kinds = collect(\App\Models\Follow::TYPES)->mapWithKeys(fn ($t) => [$t[0] => $t[1]]);
@endphp
<div class="space-y-8" data-desk-follows>
    <section class="space-y-2" data-saved-searches>
        <div class="flex items-baseline gap-2">
            <h2 class="text-sm font-bold text-ink">{{ __('جست‌وجوهای ذخیره‌شده') }}</h2>
            <p class="text-[11px] text-muted">{{ __('از صفحۀ جست‌وجو با دکمۀ «ذخیرۀ جست‌وجو». هر صبح دوباره اجرا می‌شوند و نتیجه‌های تازه‌ای که به سایت افزوده شده، اینجا می‌آیند.') }}</p>
        </div>
        @forelse($searches as $s)
            <article class="bg-surface rounded-sm border border-line px-4 py-3 space-y-2" data-saved-search="{{ $s->id }}"
                     x-data="{ id: {{ $s->id }}, title: @js($s->title), notify: @js($s->notify), count: {{ $s->new_count }}, editing: false, gone: false, filing: false }"
                     x-show="! gone">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span class="text-[11px] text-cinnabar font-bold w-16 shrink-0">{{ __($s->typeLabel()) }}</span>
                    <div class="min-w-[11rem] flex-1">
                        <a x-show="! editing" href="{{ $s->url() }}" class="block text-sm font-bold text-ink hover:text-cinnabar truncate" x-text="title">{{ $s->title }}</a>
                        <form x-show="editing" x-cloak class="flex gap-1"
                              @submit.prevent="request(@js(\App\Support\Locales::to('/my/desk/searches')) + '/' + id, 'PATCH', { title }).then(() => editing = false)">
                            <input x-model="title" maxlength="160" class="flex-1 min-w-0 text-sm border border-line-strong rounded-sm px-2 py-1">
                            <x-ui.btn size="sm" type="submit">{{ __('ذخیره') }}</x-ui.btn>
                        </form>
                    </div>
                    <span x-show="count" class="px-2 py-0.5 rounded-full bg-cinnabar text-white text-[11px] font-bold shrink-0"
                          x-text="'{{ __(':count تازه') }}'.replace(':count', fmt(count))"></span>
                    <label class="flex items-center gap-1 text-[11px] text-muted shrink-0" title="{{ __('هر صبح نتیجه‌های تازه را بجوید و خبر دهد') }}">
                        <input type="checkbox" x-model="notify" @change="request(@js(\App\Support\Locales::to('/my/desk/searches')) + '/' + id, 'PATCH', { notify })"> {{ __('خبرم کن') }}
                    </label>
                    <button type="button" @click="editing = ! editing" class="text-[11px] text-muted hover:text-cinnabar shrink-0">{{ __('نام') }}</button>
                    <button type="button" @click="filing = ! filing" class="text-[11px] text-muted hover:text-cinnabar shrink-0" data-search-to-project>{{ __('پروژه') }}</button>
                    <button type="button" @click="confirm('{{ __('این جست‌وجو از میز کار برداشته شود؟') }}') && request(@js(\App\Support\Locales::to('/my/desk/searches')) + '/' + id, 'DELETE').then(() => gone = true)"
                            class="text-[11px] text-muted hover:text-red-600 shrink-0">{{ __('حذف') }}</button>
                </div>
                {{-- a saved search may stand in a project, beside its bookmarks and notes (step 14.596) --}}
                <div x-show="filing" x-cloak class="sm:ps-[4.75rem] max-w-md"><template x-if="filing"><x-project-picker kind="search" id-expr="id" /></template></div>
                @if($s->newRows->isNotEmpty())
                    <ul x-show="count" class="sm:ps-[4.75rem] space-y-0.5 text-xs" data-new-results>
                        @foreach($s->newRows as $row)
                            <li class="truncate"><a href="{{ $row['url'] }}" class="text-ink hover:text-cinnabar">{{ $row['title'] }}</a>@if($row['sub'])<span class="text-muted"> — {{ $row['sub'] }}</span>@endif</li>
                        @endforeach
                        <li class="flex gap-3 pt-1 text-[11px]">
                            @if($s->new_count > $s->newRows->count())<span class="text-muted">{{ trans_choice('و :count نتیجۀ دیگر', $s->new_count - $s->newRows->count(), ['count' => Num::num($s->new_count - $s->newRows->count())]) }}</span>@endif
                            <button type="button" class="text-muted hover:text-cinnabar" @click="request(@js(\App\Support\Locales::to('/my/desk/searches')) + '/' + id + '/seen', 'POST').then(() => count = 0)">{{ __('دیدم') }}</button>
                        </li>
                    </ul>
                @endif
            </article>
        @empty
            <p class="bg-surface p-6 rounded-sm border border-line text-center text-sm text-muted">
                {!! __('جست‌وجویی ذخیره نکرده‌اید. در :link پس از گزینش فیلترها، «ذخیرۀ جست‌وجو» را بزنید.', ['link' => '<a href="' . e(route('search')) . '" class="text-cinnabar hover:underline">' . e(__('صفحۀ جست‌وجو')) . '</a>']) !!}
            </p>
        @endforelse
    </section>

    <section class="space-y-2" data-follows>
        <div class="flex items-baseline gap-2">
            <h2 class="text-sm font-bold text-ink">{{ __('دنبال‌شده‌ها') }}</h2>
            <p class="text-[11px] text-muted">{{ __('آثار، اشخاص و کتابخانه‌هایی که با دکمۀ «دنبال کن» در صفحه‌شان دنبال می‌کنید: نسخه‌ها و آثار تازه، و ویرایش‌های دیگران.') }}</p>
        </div>
        @if($follows->isNotEmpty())
            <ul class="bg-surface rounded-sm border border-line divide-y divide-line">
                @foreach($follows as $f)
                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5" data-follow="{{ $f->id }}" x-data="{ news: @js($f->newsLine()), gone: false }" x-show="! gone">
                        <span class="text-[11px] text-cinnabar font-bold w-16 shrink-0">{{ __($kinds[$f->followable_type] ?? '') }}</span>
                        <div class="min-w-[11rem] flex-1">
                            <a href="{{ $f->row['url'] }}" class="block text-sm font-bold text-ink hover:text-cinnabar truncate">{{ $f->row['title'] }}</a>
                            @if($f->row['sub'])<p class="text-xs text-muted truncate">{{ $f->row['sub'] }}</p>@endif
                        </div>
                        <template x-if="news">
                            <span class="flex items-center gap-2 shrink-0">
                                <span class="px-2 py-0.5 rounded-full bg-cinnabar text-white text-[11px] font-bold" x-text="news"></span>
                                <button type="button" class="text-[11px] text-muted hover:text-cinnabar" @click="request(@js(\App\Support\Locales::to('/my/desk/follows')) + '/{{ $f->id }}/seen', 'POST').then(() => news = '')">{{ __('دیدم') }}</button>
                            </span>
                        </template>
                        <button type="button" class="text-[11px] text-muted hover:text-red-600 shrink-0"
                                @click="request(@js(\App\Support\Locales::to('/my/desk/follows')) + '/{{ $f->id }}', 'DELETE').then(() => gone = true)">{{ __('دنبال نکن') }}</button>
                    </li>
                @endforeach
            </ul>
        @else
            <p class="bg-surface p-6 rounded-sm border border-line text-center text-sm text-muted">
                {{ __('هنوز چیزی را دنبال نمی‌کنید. در صفحۀ هر اثر، شخص یا کتابخانه، «دنبال کن» را بزنید تا نسخه‌های تازه‌اش را خبر دهیم.') }}
            </p>
        @endif
    </section>

    <p class="text-[11px] text-muted">
        {!! __('خبرها هر صبح در :inbox می‌آیند؛ ایمیل یا تلگرام آن را در :settings روشن کنید.', [
            'inbox' => '<a href="' . e(route('notifications.index')) . '" class="text-cinnabar hover:underline">' . e(__('اعلان‌ها')) . '</a>',
            'settings' => '<a href="' . e(route('notifications.settings')) . '" class="text-cinnabar hover:underline">' . e(__('تنظیمات اعلان‌ها')) . '</a>',
        ]) !!}
    </p>
</div>
