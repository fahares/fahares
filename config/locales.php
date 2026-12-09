<?php

/*
 * The languages of the public site (backlog item 138, docs/plans/i18n-arabic.md). Nothing in the code names a language:
 * a new one is an entry here, its lang/ files and its translations.
 *
 * prefix  the first segment of the language's addresses; null for the default language, whose addresses have none
 * status  off: no address of it exists; beta: only staff and holders of the preview key see it, and it says noindex;
 *         public: open to everyone
 */
return [
    'default' => 'fa',

    // A visitor who opens any page of a beta language with ?preview=<key> keeps seeing it for the session
    'preview_key' => env('LOCALE_PREVIEW_KEY'),

    'supported' => [
        'fa' => [
            'prefix' => null,
            'name' => 'فارسی',
            'dir' => 'rtl',
            'hreflang' => 'fa',
            'og_locale' => 'fa_IR',
            'digits' => 'persian',
            'status' => 'public',
        ],
        'ar' => [
            'prefix' => 'ar',
            'name' => 'العربية',
            'dir' => 'rtl',
            'hreflang' => 'ar',
            'og_locale' => 'ar_AR',
            'digits' => 'arabic-indic',
            'status' => env('LOCALE_AR_STATUS', 'off'),
        ],
    ],

    /*
     * Addresses that exist once, without a language prefix (patterns of Str::is on the route's URI): the panel, what
     * other services call (webhooks, the OAuth callback), files and images, the short links, the sitemaps, and the
     * health check. A route with the «signed» middleware is left out as well, whatever its URI.
     */
    'unlocalized' => [
        'admin', 'admin/*', 'up', 'telegram/*', 'messages/inbound', 'auth/google', 'auth/google/*',
        'sitemap*', 'visits/beacon', 'storage/*', 'notes/*', 'messages/attachments/*', 'api/page-images/*',
        'w/*', 'm/*', 'p/*', 'l/*', 's/*',
    ],
];
