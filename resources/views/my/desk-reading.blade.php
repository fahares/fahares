{{-- The desk's reading queue (step 14.570): source pages and entries queued from their pages, read in this order with
     «خواندم، بعدی» there; moved with the arrows or by dragging, and saved without reloading. --}}
@php
    use App\Support\Num;
    $types = \App\Models\Bookmark::TYPES;
@endphp
<div class="space-y-6" data-desk-reading
     x-data="{
        order: @js($unread->pluck('id')),
        dragging: null,
        async saveOrder() { await request(@js(route('desk.reading.order')), 'POST', { items: this.order }) },
        move(id, step) {
            const i = this.order.indexOf(id), j = i + step;
            if (j < 0 || j >= this.order.length) return;
            this.order.splice(j, 0, this.order.splice(i, 1)[0]);
            this.saveOrder();
        },
        drop(id) {
            if (this.dragging === null || this.dragging === id) return;
            const from = this.order.indexOf(this.dragging);
            this.order.splice(from, 1);
            this.order.splice(this.order.indexOf(id) + (from <= this.order.indexOf(id) ? 1 : 0), 0, this.dragging);
            this.dragging = null;
            this.saveOrder();
        },
        async drop_(id) { await request(@js(\App\Support\Locales::to('/my/desk/reading')) + '/' + id, 'DELETE'); this.order = this.order.filter(x => x !== id) },
        async read(id) { await request(@js(\App\Support\Locales::to('/my/desk/reading')) + '/' + id + '/read', 'POST'); location.reload() },
        async unread(id) { await request(@js(\App\Support\Locales::to('/my/desk/reading')) + '/' + id + '/unread', 'POST'); location.reload() },
     }">
    <p class="text-xs text-muted">
        {{ __('صفحه‌ها و مدخل‌های منابع را با دکمۀ «صف خواندن» در خود صفحه بیفزایید؛ در صفحۀ منبع «۱۰ صفحۀ بعد» هم یک‌جا افزوده می‌شود.') }}
        {{ __('آنجا «خواندم، بعدی» صفحۀ بعدی صف را باز می‌کند.') }}
    </p>

    <section class="space-y-2">
        <div class="flex items-center gap-2">
            <h2 class="text-sm font-bold text-ink">{{ __('در صف') }} <span class="text-muted font-normal" x-text="'(' + fmt(order.length) + ')'"></span></h2>
            @if($unread->isNotEmpty())
                <a href="{{ $unread->first()->row['url'] }}" class="ms-auto px-3 py-1 rounded-full bg-cinnabar text-white text-xs font-bold" data-reading-start>{{ __('آغاز خواندن ←') }}</a>
            @endif
        </div>
        @if($unread->isNotEmpty())
            <ol class="bg-surface rounded-sm border border-line divide-y divide-line flex flex-col">
                @foreach($unread as $item)
                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5" data-reading-row="{{ $item->id }}" draggable="true"
                        x-show="order.includes({{ $item->id }})" :style="`order: ${order.indexOf({{ $item->id }})}`"
                        @dragstart="dragging = {{ $item->id }}" @dragover.prevent @drop.prevent="drop({{ $item->id }})">
                        <span class="text-[11px] text-muted w-6 text-center cursor-move" x-text="fmt(order.indexOf({{ $item->id }}) + 1)"></span>
                        <span class="text-[11px] text-cinnabar font-bold w-20 shrink-0">{{ __($types[\App\Models\Bookmark::typeOf($item->readable, $item->page)][1] ?? '') }}</span>
                        <div class="min-w-[11rem] flex-1">
                            <a href="{{ $item->row['url'] }}" class="block text-sm font-bold text-ink hover:text-cinnabar truncate">{{ $item->row['title'] }}</a>
                            @if($item->row['sub'])<p class="text-xs text-muted truncate">{{ $item->row['sub'] }}</p>@endif
                        </div>
                        <span class="flex items-center gap-2 text-[11px] text-muted shrink-0">
                            <button type="button" class="hover:text-cinnabar" @click="move({{ $item->id }}, -1)" title="{{ __('بالاتر') }}">▲</button>
                            <button type="button" class="hover:text-cinnabar" @click="move({{ $item->id }}, 1)" title="{{ __('پایین‌تر') }}">▼</button>
                            <button type="button" class="hover:text-cinnabar" @click="read({{ $item->id }})">{{ __('خواندم') }}</button>
                            <button type="button" class="hover:text-red-600" @click="drop_({{ $item->id }})">{{ __('برداشتن') }}</button>
                        </span>
                    </li>
                @endforeach
            </ol>
        @else
            <p class="bg-surface p-6 rounded-sm border border-line text-center text-sm text-muted">
                {{ __('صفی ندارید. در صفحۀ هر منبع یا مدخل، دکمۀ «صف خواندن» را بزنید.') }}
            </p>
        @endif
    </section>

    @if($read->isNotEmpty())
        <section class="space-y-2">
            <div class="flex items-center gap-2">
                <h2 class="text-sm font-bold text-ink">{{ __('خوانده‌ها') }} <span class="text-muted font-normal">({{ Num::num($readTotal) }})</span></h2>
                <form method="post" action="{{ route('desk.reading.clear') }}" class="ms-auto" onsubmit="return confirm('{{ __('فهرست خوانده‌ها پاک شود؟') }}')">
                    @csrf @method('DELETE')
                    <button class="text-[11px] text-muted hover:text-red-600">{{ __('پاک کردن خوانده‌ها') }}</button>
                </form>
            </div>
            <ul class="bg-surface rounded-sm border border-line divide-y divide-line">
                @foreach($read as $item)
                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2" data-reading-read="{{ $item->id }}">
                        <div class="min-w-[11rem] flex-1">
                            <a href="{{ $item->row['url'] }}" class="block text-sm text-muted hover:text-cinnabar truncate">{{ $item->row['title'] }}@if($item->row['sub'])<span class="text-xs">، {{ $item->row['sub'] }}</span>@endif</a>
                        </div>
                        <span class="text-[11px] text-muted shrink-0">{{ \App\Support\LocalDate::format($item->read_at, 'long') }}</span>
                        <button type="button" class="text-[11px] text-muted hover:text-cinnabar shrink-0" @click="unread({{ $item->id }})">{{ __('به صف برگردد') }}</button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
