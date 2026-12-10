{{--
    The language switch (step 14.641): a link to this page in each other language the visitor may open, with the
    query string, so a search stays the search. A page with no version in a language (a post) leads to that language's
    home page. Clicking stores the choice for a year (App\Support\LocaleGuess). Nothing is printed while the site has
    one language.
--}}
@php
    $others = array_values(array_diff(\App\Support\Locales::visible(), [app()->getLocale()]));
    $links = $others ? \App\Support\Locales::alternates($others, request(), true) : [];
@endphp
@if($others && \App\Support\Locales::hasCopies())
    @foreach($others as $code)
        <a href="{{ $links[$code] ?? \App\Support\Locales::route($code, 'home') }}" lang="{{ $code }}" hreflang="{{ $code }}" data-language-switch="{{ $code }}" x-data
           @click="document.cookie = '{{ \App\Support\LocaleGuess::COOKIE }}={{ $code }}; path=/; max-age=31536000; samesite=lax'"
           {{ $attributes }}>{{ \App\Support\Locales::get($code)['name'] }}</a>
    @endforeach
@endif
