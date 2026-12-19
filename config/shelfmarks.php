<?php

return [
    /*
     * Libraries whose shelfmarks are two numbers joined by a dash, the library's own number first: Golpayegani's
     * «6824/4-35/4» is the copy «6824/4» and a second number «35/4» (backlog item 197). A page shows such a pair right
     * to left, the first number on the right, as the printed catalogue sets it (App\Support\ShownShelfmark). Each
     * library is [city, name] as the copy's `city` and `library` hold them. The stored shelfmark is never changed.
     */
    'pairs' => [
        ['قم', 'گلپایگانی'],
    ],
];
