{{-- The direct answer to a search that names a shelfmark, a bare number or a catalogue page (backlog item 83, phase 2) --}}
@php
    use App\Support\DirectAnswer;
    use App\Support\Num;

    $lib = $direct->library;
    $libName = $lib ? (str_starts_with($lib->raw_display_name, 'کتابخانه') || $lib->trLanguage('name') !== config('locales.default') ? $lib->display_name : __('کتابخانۀ :name', ['name' => $lib->display_name])) : null;
    $place = fn ($l) => trim($l->name . ' ' . $l->city);
    $shown = 12;
@endphp
<x-ui.card framed class="space-y-3" x-data="{ more: false }">
    @if($direct->kind === DirectAnswer::NUMBER)
        <h2 class="rubric text-base">{!! __('نسخه‌ای با شمارۀ :number می‌جویید؟', ['number' => '<span dir="ltr">' . e(Num::digits($direct->number)) . '</span>']) !!}</h2>
        <p class="text-xs text-muted">{{ trans_choice('این شماره در :count کتابخانه هست. کتابخانه را برگزینید:', $direct->libraryCounts->count(), ['count' => Num::num($direct->libraryCounts->count())]) }}</p>
        <div class="flex flex-wrap gap-1.5 text-xs">
            @foreach($direct->libraryCounts->values() as $i => $row)
                <a href="{{ route('search', ['q' => $place($row['library']) . ' ' . $direct->number, 'type' => 'manuscripts']) }}" title="{{ $row['library']->display_name }}"
                   @if($i >= $shown) x-show="more" x-cloak @endif
                   class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-sm border border-line bg-paper hover:border-cinnabar hover:text-cinnabar transition">
                    {{ $row['library']->short_name }}@if($row['library']->city)<span class="text-muted">، {{ \App\Support\Vocab::term($row['library']->city) }}</span>@endif
                    <span class="tabular-nums text-muted">{{ Num::num($row['count']) }}</span>
                </a>
            @endforeach
            @if($direct->libraryCounts->count() > $shown)
                <button type="button" x-show="!more" @click="more = true" class="px-2.5 py-1 text-cinnabar hover:underline">{{ trans_choice('و :count کتابخانۀ دیگر', $direct->libraryCounts->count() - $shown, ['count' => Num::num($direct->libraryCounts->count() - $shown)]) }}</button>
            @endif
        </div>
    @else
        <h2 class="rubric text-base">
            @if($direct->kind === DirectAnswer::SHELFMARK)
                {!! __('شمارۀ :number در :library', ['number' => '<span dir="ltr">' . e(Num::digits($direct->number)) . '</span>', 'library' => e($libName)]) !!}
            @else
                {{-- A source whose pages the site holds links the page itself (step 14.533) --}}
                @if($pageUrl = $direct->pageUrl())<a href="{{ $pageUrl }}" class="hover:underline">@endif{{ $direct->source ? $direct->source->shown_name : ($direct->fankha ? __('فنخا') : __('فهرست‌های :library', ['library' => $libName])) }}@if($direct->volume)، {{ __('ج') }} {{ Num::digits($direct->volume) }}@endif، {{ __('ص') }} {{ Num::digits($direct->page) }}@if($pageUrl)</a>@endif
            @endif
            @if($direct->manuscripts->isNotEmpty())<span class="font-sans text-xs font-semibold text-muted tabular-nums">{{ trans_choice(':count نسخه', $direct->manuscripts->count(), ['count' => Num::num($direct->manuscripts->count())]) }}</span>@endif
            @if($direct->items->isNotEmpty())<span class="font-sans text-xs font-semibold text-muted tabular-nums">{{ trans_choice(':count مدخل', $direct->items->count(), ['count' => Num::num($direct->items->count())]) }}</span>@endif
        </h2>

        @if($direct->isEmpty())
            <p class="text-sm text-muted">
                @if($direct->kind === DirectAnswer::SHELFMARK)
                    {{ __('در این کتابخانه نسخه‌ای با این شماره ثبت نشده است.') }}
                @else
                    {{ __('مدخلی در این جلد و صفحه پیدا نشد.') }}
                @endif
            </p>
        @endif

        {{-- The printed entries of a source on that page (phase 7) --}}
        @if($direct->items->isNotEmpty())
            <ul class="divide-y divide-line text-[13px]">
                @foreach($direct->items as $i => $item)
                    <li class="flex flex-wrap items-baseline gap-x-3 gap-y-0.5 py-1.5" @if($i >= $shown) x-show="more" x-cloak @endif>
                        <a href="{{ $item->url() }}" class="font-naskh text-base font-bold text-ink hover:text-cinnabar">{{ $item->title ?: __('مدخل بی‌عنوان') }}</a>
                        <span class="text-xs text-muted">{{ $item->placeLabel() }}</span>
                    </li>
                @endforeach
            </ul>
            @if($direct->items->count() > $shown)
                <button type="button" x-show="!more" @click="more = true" class="text-xs text-cinnabar hover:underline">{{ trans_choice('و :count مدخل دیگر', $direct->items->count() - $shown, ['count' => Num::num($direct->items->count() - $shown)]) }}</button>
            @endif
        @endif

        @foreach([['works', __('آثار')], ['manuscripts', __('نسخه‌ها')]] as [$list, $label])
            @if($direct->$list->isNotEmpty())
                @if($direct->works->isNotEmpty())<h3 class="text-xs font-bold text-muted">{{ $label }}</h3>@endif
                <ul class="divide-y divide-line text-[13px]">
                    @foreach($direct->$list as $i => $item)
                        @php $work = $list === 'works' ? $item : $item->work; @endphp
                        <li class="flex flex-wrap items-baseline gap-x-3 gap-y-0.5 py-1.5" @if($i >= $shown) x-show="more" x-cloak @endif>
                            @if($list === 'manuscripts')
                                <a href="{{ route('manuscripts.show', $item) }}" dir="ltr" class="font-bold text-cinnabar hover:underline tabular-nums">{{ \App\Support\ShownShelfmark::text($item->shelfmark, $item->library, $item->city) ?? __('بی‌شماره') }}</a>
                                @if($direct->kind === DirectAnswer::CITATION)<span class="text-xs text-muted">{{ $item->libraryRecord?->short_name ?? \App\Support\Vocab::term($item->library) }}</span>@endif
                            @endif
                            <a href="{{ $list === 'works' ? route('works.show', $item) : route('manuscripts.show', $item) }}" class="font-naskh text-base font-bold text-ink hover:text-cinnabar">{{ $work?->shown_title ?? __('نسخۀ بی‌عنوان') }}</a>
                            @if($work?->effective_author ?? null)<span class="text-xs text-muted">{{ $work->effective_author->tr('name') }}</span>@elseif($work?->effective_author_name)<span class="text-xs text-muted">{{ $work->effective_author_name }}</span>@endif
                        </li>
                    @endforeach
                </ul>
                @if($direct->$list->count() > $shown)
                    <button type="button" x-show="!more" @click="more = true" class="text-xs text-cinnabar hover:underline">{{ trans_choice('و :count مورد دیگر', $direct->$list->count() - $shown, ['count' => Num::num($direct->$list->count() - $shown)]) }}</button>
                @endif
            @endif
        @endforeach

        @if($direct->alternatives->isNotEmpty())
            <p class="text-xs text-muted pt-2 border-t border-line">
                {{ __('کتابخانۀ دیگری با همین نام:') }}
                @foreach($direct->alternatives as $alt)
                    <a href="{{ route('search', ['q' => $place($alt) . ' ' . ($direct->kind === DirectAnswer::SHELFMARK ? $direct->number : ($direct->volume ? 'ج ' . $direct->volume . ' ' : '') . 'ص ' . $direct->page), 'type' => 'manuscripts']) }}" class="text-cinnabar hover:underline">{{ $alt->display_name }}@if($alt->city) ({{ \App\Support\Vocab::term($alt->city) }})@endif</a>@if(! $loop->last)، @endif
                @endforeach
            </p>
        @endif
    @endif
</x-ui.card>
