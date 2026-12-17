@props(['record', 'page' => null])
{{-- Where readers linked a piece of a source's text to this record (step 14.591, backlog item 119): the published
     links, by source, each with its page and the words linked, and who linked them. One query and their places. With
     a page, the links to that page of a source's volume (step 14.693). --}}
@php
    $readerLinks = \App\Models\TextLink::with('linkable')->where('target_type', $record::class)->where('target_id', $record->getKey())
        ->when($page, fn ($q) => $q->where('target_page', (int) $page))
        ->where('status', 'published')->where('lost', false)->latest('id')->limit(100)->get()
        ->map(fn ($l) => ['link' => $l, 'at' => $l->linkable ? \App\Models\Bookmark::describe($l->linkable, $l->page) : null])
        ->filter(fn ($r) => $r['at']);
@endphp
@if($readerLinks->isNotEmpty())
    <x-ui.section {{ $attributes }} title="{{ __('یادکرد در منابع، به پیوند خوانندگان') }}" :count="$readerLinks->count()" data-reader-links>
        <ul class="divide-y divide-line border-y border-line text-sm">
            @foreach($readerLinks as $row)
                <li class="py-2.5">
                    <a href="{{ $row['at']['url'] . '#link-' . $row['link']->id }}" class="font-semibold text-ink hover:text-cinnabar transition">{{ $row['at']['title'] }}@if(! empty($row['at']['sub'])){{ '، ' . \App\Support\Num::digits($row['at']['sub']) }}@endif</a>
                    <p class="mt-1 font-naskh text-[15px] leading-loose text-ink">«{{ \Illuminate\Support\Str::limit($row['link']->quote, 300) }}»</p>
                    <p class="text-[11px] text-muted">{{ __('پیوند از :name', ['name' => $row['link']->publicName()]) }}</p>
                </li>
            @endforeach
        </ul>
        <p class="mt-2 text-xs text-muted">{{ __($page ? 'خوانندگان این تکه‌ها را در متن منابع برگزیده و به این صفحه پیوند داده‌اند، و پیوندها داوری شده‌اند.' : 'خوانندگان این تکه‌ها را در متن منابع برگزیده و به این رکورد پیوند داده‌اند، و پیوندها داوری شده‌اند.') }}</p>
    </x-ui.section>
@endif
