@props(['entries', 'others' => false, 'linkClass' => 'text-cinnabar hover:underline', 'life' => false])

{{-- Scribes or authors of one record in catalog order: linked people, names without a record, each one's share and the
     catalogue's doubt about it. «life» adds a linked person's dates --}}
<span>
    @foreach($entries as $entry)
        @php
            $separator = $loop->last ? '' : ($loop->remaining === 1 && ! $others ? ' ' . __('و') : '،');
            $note = $entry->note ? ' <span class="text-[11px] font-normal text-muted">(' . e($entry->note) . ')</span>' : '';
            $name = $entry->person
                ? '<a href="' . e(route('people.show', $entry->person)) . '" class="' . e($linkClass) . '">' . e($entry->person->tr('name')) . '</a>'
                : '<span>' . e($entry->name) . '</span>';
            // The catalogue's doubt about the attribution («؟ …» in Fankha), kept as the row's certainty (step 14.38)
            // (backlog item 18: the cataloguer's word on a Persian page, the level's name on another)
            if ($entry->certainty) {
                $name .= ' ' . \App\Support\Certainty::mark($entry->certainty, $entry->hedge_raw,
                    $entry instanceof \App\Models\WorkPerson ? __('انتساب اثر به او در فهرست با تردید آمده است') : null);
            }
            if ($life && $entry->person?->life_span) {
                $name .= ' <span class="text-muted font-normal text-[0.9em] whitespace-nowrap">(' . e($entry->person->life_span) . ')</span>';
            }
        @endphp
        <span>{!! $name . $note . e($separator) !!}</span>
    @endforeach
    @if($others)
        <span class="font-normal text-muted">{{ __('و دیگران') }}</span>
    @endif
</span>
