@props(['source'])

{{-- The title of a source of another language in the page's language (step 14.740), beside the title and never in
     its place: a draft of lang/<language>/sources.php or what the panel holds. Nothing on a Persian page. --}}
@if($translation = $source->title_translation)
    <span {{ $attributes->class(['block font-sans font-normal text-muted text-balance']) }} lang="{{ app()->getLocale() }}" data-source-translation>{{ $translation }}</span>
@endif
