{{-- A list as an Excel or CSV file (backlog items 83 and 202): the search's results (route «search.export») or a
     page's own list (route «page-list.export», App\Support\PageList). $params name the list, $total is the count the
     page shows; a signed-in user may have a longer list built in the queue. The daily quota (App\Support\ExportQuota)
     is checked when the file is asked for. --}}
@props(['params', 'total', 'route' => 'search.export', 'note' => null])
@use('App\Support\Num')
@use('App\Support\SearchExport')
@php
    $exportLimit = auth()->check() ? SearchExport::MEMBER_LIMIT : SearchExport::GUEST_LIMIT;
    $exportUrl = fn ($format) => route($route, array_merge($params, ['format' => $format]));
@endphp
<div {{ $attributes->merge(['class' => 'relative']) }} x-data="{ open: false }" @click.outside="open = false" data-export-menu>
    <x-ui.btn size="sm" @click="open = !open" ::aria-expanded="open">{{ __('خروجی') }}</x-ui.btn>
    <div x-show="open" x-cloak class="absolute end-0 z-20 mt-1 w-60 bg-surface border border-line shadow-lg p-2 text-xs space-y-1">
        <a href="{{ $exportUrl('xlsx') }}" rel="nofollow" class="block px-2 py-1.5 hover:bg-paper hover:text-cinnabar">{{ __('اکسل (xlsx)') }}</a>
        <a href="{{ $exportUrl('csv') }}" rel="nofollow" class="block px-2 py-1.5 hover:bg-paper hover:text-cinnabar">CSV</a>
        <p class="px-2 pt-1 border-t border-line text-muted leading-5">
            {{ $note ?? trans_choice(':count نتیجۀ نخست، با همین فیلترها و ترتیب.', min($exportLimit, $total), ['count' => Num::num(min($exportLimit, $total))]) }}
            @guest {!! trans_choice(':link تا :count نتیجه.', SearchExport::MEMBER_LIMIT, ['link' => '<a href="' . e(route('login')) . '" class="text-cinnabar hover:underline">' . e(__('با ورود')) . '</a>', 'count' => e(Num::num(SearchExport::MEMBER_LIMIT))]) !!} @endguest
        </p>
        {{-- More than a file built here can hold: the whole list, built in the queue (backlog item 83) --}}
        @auth
            @if($total > SearchExport::MEMBER_LIMIT)
                <form method="POST" action="{{ route($route . '.queue', $params) }}" class="px-2 pt-2 border-t border-line space-y-1.5">
                    @csrf
                    <input type="hidden" name="total" value="{{ $total }}">
                    <p class="text-muted leading-5">{{ trans_choice('همۀ :count نتیجه در پس‌زمینه ساخته و پیوندش برایتان فرستاده می‌شود:', min($total, SearchExport::QUEUED_LIMIT), ['count' => Num::num(min($total, SearchExport::QUEUED_LIMIT))]) }}</p>
                    <div class="flex gap-1.5">
                        <x-ui.btn type="submit" size="sm" name="format" value="xlsx">{{ __('اکسل کامل') }}</x-ui.btn>
                        <x-ui.btn type="submit" size="sm" name="format" value="csv">{{ __('CSV کامل') }}</x-ui.btn>
                    </div>
                </form>
            @endif
        @endauth
        {{-- a list longer than the queue holds: the way to all of it (backlog item 202) --}}
        @if($total > SearchExport::QUEUED_LIMIT)
            <p class="px-2 pt-1 border-t border-line text-muted leading-5" data-export-cut>
                {!! trans_choice('فایل تا :count ردیف دارد. برای همه، فهرست را کوچک‌تر کنید یا :link را بگیرید.', SearchExport::QUEUED_LIMIT, ['count' => e(Num::num(SearchExport::QUEUED_LIMIT)), 'link' => '<a href="' . e(route('open-data')) . '" class="text-cinnabar hover:underline">' . e(__('دادۀ باز فهارس')) . '</a>']) !!}
            </p>
        @endif
    </div>
</div>
