@props(['manuscript'])
@php
    use App\Support\Num;
    $quran = \App\Support\QuranContents::of($manuscript);
    $shown = 12;
@endphp

{{-- The suras and verses a copy of the Qur'an holds, from the catalogue's record: a dozen, and the rest on request --}}
@if($quran)
    <x-ui.section title="{{ __('آیه‌های نسخه') }}" data-quran-contents>
        @if($quran['whole'])
            <p class="text-sm text-ink">{{ __('همۀ قرآن') }}</p>
        @else
            @if($quran['verses'])
                <p class="text-sm text-ink mb-2">{{ __($quran['at_least'] ? 'دست‌کم :count آیه از :all آیۀ قرآن' : ':count آیه از :all آیۀ قرآن', ['count' => Num::num($quran['verses']), 'all' => Num::num(array_sum(\App\Support\Quran::AYAHS))]) }}</p>
            @endif
            <ul class="flex flex-wrap gap-1.5 text-sm">
                @foreach(array_slice($quran['ranges'], 0, $shown) as $range)<li class="border border-line bg-paper px-2 py-0.5 text-ink">{{ $range }}</li>@endforeach
            </ul>
            @if(count($quran['ranges']) > $shown)
                <details class="mt-2">
                    <summary class="cursor-pointer text-xs font-bold text-cinnabar hover:underline">{{ trans_choice(':count بازۀ دیگر', count($quran['ranges']) - $shown, ['count' => Num::num(count($quran['ranges']) - $shown)]) }}</summary>
                    <ul class="flex flex-wrap gap-1.5 text-sm mt-2">
                        @foreach(array_slice($quran['ranges'], $shown) as $range)<li class="border border-line bg-paper px-2 py-0.5 text-ink">{{ $range }}</li>@endforeach
                    </ul>
                </details>
            @endif
        @endif
        <div class="mt-2 text-xs text-muted leading-6 space-y-0.5">
            @if($quran['dispersed'])<p data-quran-dispersed>{{ __('این فهرست برای کل نسخۀ پراکنده نوشته شده است، نه تنها پارۀ این کتابخانه.') }}</p>@endif
            @if($quran['note']){{-- as written: a shelfmark in it keeps its digits --}}<p>{{ $quran['note'] }}</p>@endif
            @if($quran['source'])<p>{{ __('مأخذ:') }} <bdi dir="ltr" lang="en">{{ $quran['source'] }}</bdi></p>@endif
        </div>
    </x-ui.section>
@endif
