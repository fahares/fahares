{{-- How many notes and corrections the readers wrote on a source's text, and on how many pages (step 14.758) --}}
@php
    $parts = array_values(array_filter([
        $counts['notes'] ? trans_choice(':count تعلیق', $counts['notes'], ['count' => \App\Support\Num::num($counts['notes'])]) : null,
        $counts['corrections'] ? trans_choice(':count اصلاح متن', $counts['corrections'], ['count' => \App\Support\Num::num($counts['corrections'])]) : null,
    ]));
    $what = count($parts) === 2 ? __(':first و :second', ['first' => $parts[0], 'second' => $parts[1]]) : $parts[0];
@endphp
{{ __('خوانندگان :what بر متن این منبع نوشته‌اند، در :pages.', ['what' => $what, 'pages' => trans_choice(':count صفحه', $counts['pages'], ['count' => \App\Support\Num::num($counts['pages'])])]) }}
