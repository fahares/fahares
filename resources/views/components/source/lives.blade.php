@props(['person'])

{{-- The person's own life in the books of lives (step 14.83, sources:tie-lives-to-people): each with the source, the place
     of the life and its heading, linking the entry's page. Ties the machine found carry the badge until a
     reviewer verifies them; a reviewer settles one from the badge (step 14.230). --}}
@php
    $lives = \App\Models\SourceEntry::with(['source:id,code,title,short_name,rank', 'sourceItem'])
        ->where('citable_type', \App\Models\Person::class)->where('citable_id', $person->id)->whereNotNull('source_item_id')
        ->where('status', '!=', \App\Models\SourceEntry::STATUS_REJECTED)->get()
        ->filter(fn ($e) => $e->source && $e->sourceItem)
        // an unsure tie of the model waits in the reviewers' queue, out of the readers' sight
        ->reject(fn ($e) => $e->isUnsureLife() && ! auth()->user()?->can('catalog_refs.review'))->sortBy(fn ($e) => [$e->source->rank, $e->volume_number, $e->page_start])->values();
@endphp
@if($lives->isNotEmpty())
    <x-ui.section title="{{ __('زندگی‌نامه در منابع') }}" :count="$lives->count()">
        <ul class="divide-y divide-line border-y border-line text-sm" data-person-lives>
            @foreach($lives as $life)
                <li class="py-2.5 flex flex-wrap items-baseline gap-x-2 gap-y-1" data-machine-item="{{ $life->reviewKey() }}">
                    <a href="{{ $life->sourceItem->url() }}" class="font-semibold text-ink hover:text-cinnabar transition">{{ $life->source->short_name ?: $life->source->title }}، {{ $life->sourceItem->placeLabel() }}</a>
                    <span class="font-naskh text-[15px] text-muted">{{ \App\Support\Num::digits($life->sourceItem->title) }}</span>
                    @if($life->status !== \App\Models\SourceEntry::STATUS_VERIFIED)
                        <x-ui.machine-badge :text="$life->machineNote()" :review="$life->isAwaitingReview() ? $life->badgeReview() : null" />
                    @endif
                </li>
            @endforeach
        </ul>
    </x-ui.section>
@endif
