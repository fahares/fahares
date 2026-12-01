{{-- The text the reviewer decides on: a decision on an older text, edited meanwhile by its submitter, is refused (backlog item 33).
     The structural tools share some of these forms without a stored suggestion. --}}
@if(isset($suggestion) && $suggestion->exists)
    <input type="hidden" name="revision" value="{{ $suggestion->revision }}">
@endif
