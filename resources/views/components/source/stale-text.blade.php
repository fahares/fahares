@props(['entry'])

{{-- A text taken at another address than the entry now has (step 13.2): it stays, marked, until it is taken again at
     the new place or written by hand (step 13.6); a reviewer gets the way there. --}}
@if($entry?->textIsOutOfPlace())
    <p class="mb-2 text-xs text-amber-700 dark:text-amber-300" data-stale-text>
        {{ __('این متن از نشانی پیشین (:address) برداشته شده و هنوز با نشانی کنونی سنجیده نشده است.', ['address' => \App\Support\Num::digits(__('ج') . " {$entry->text_volume_number}، " . __('ص') . " {$entry->text_page}")]) }}
        @if(auth()->user()?->can('source_entries.edit') && ! request()->routeIs('admin.source-entries.*'))
            <a href="{{ route('admin.source-entries.text', $entry) }}" class="font-bold text-cinnabar hover:underline">{{ __('برداشتن دوبارۀ متن') }}</a>
        @endif
    </p>
@endif
