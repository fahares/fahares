@props(['label' => null, 'field' => null])

{{-- Incipit or explicit: catalog text in Naskh with the gold double rule, never slanted --}}
<figure {{ $attributes->merge(['class' => 'suggest-row m-0 border-s-4 border-double border-gold ps-4']) }} @if($field) data-edit-block @endif>
    @if($label || $field)
        <figcaption class="text-xs font-bold text-cinnabar mb-1">
            {{ $label }}
            @if($field)<x-suggest.field :name="$field" class="ms-1" />@endif
        </figcaption>
    @endif
    {{-- Fankha's verses («××») set as a poem (App\Support\Verses, backlog item 120): the slot is the text escaped once by
         its {{ }}, so it is read back to plain text first --}}
    <blockquote class="m-0 font-naskh text-[15px] sm:text-base leading-[2.1] text-ink whitespace-pre-line">{{ \App\Support\Verses::html(htmlspecialchars_decode((string) $slot, ENT_QUOTES)) }}</blockquote>
</figure>
