<?php

/*
 * The languages of the public site (backlog item 138, docs/plans/i18n-arabic.md). Nothing in the code names a language:
 * a new one is an entry here, its lang/ files and its translations.
 *
 * prefix  the first segment of the language's addresses; null gives the default language the addresses without one
 * digits    the digits numbers are shown in: persian ۰۱۲, arabic-indic ٠١٢ or latin 012 (App\Support\Num)
 * thousands the separator of thousands
 * calendar  the calendar of the site's own dates (a post's day, «updated on»): persian (solar Hijri) or gregorian
 *           (App\Support\LocalDate); the dates of the records are data and stay as they are
 * font    the interface font of the language, loaded from Google Fonts and put before the site's own (Vazirmatn):
 *         ['family' => its name, 'google' => its part of the css2 address]; left out, the site's font stays
 * reads   the other languages its readers read without a note: a text in any other language is marked beside its
 *         heading (App\Support\DataLang)
 * status  off: no address of it exists; beta: only staff and holders of the preview key see it, and it says noindex;
 *         public: open to everyone
 * index   what of the language search engines are asked to index (step 14.641); left out, every page that is indexed
 *         at all. «routes» are the route names of its indexed pages, «work_language» the language (languages.name)
 *         whose works are indexed in it as well. Every other page of the language says «noindex, follow», is in no
 *         hreflang group and in no sitemap (App\Support\Indexing)
 * machine_translation  whether its pages show the translations of long texts written by a language model
 *         (App\Support\MachineTranslations, docs/plans/i18n-machine-translation.md); left out, they show the text itself
 * countries  the countries (ISO codes) whose visitors are offered the language when their browser names none of the
 *         site's languages (App\Support\LocaleGuess)
 */
return [
    // The language the records are written in and the keys of lang/ are: what a page falls back to
    'default' => 'fa',

    /*
     * No language owns the addresses without a prefix (step 14.719): Persian is under /fa as Arabic is under /ar. An
     * old address without one (/works/12) moves for good to the default language's (/fa/works/12). The bare home
     * address goes to the visitor's language, and to this one when it is not known (a crawler, a browser that asks
     * for neither); the same language is the «x-default» of a page's hreflang group. A language that is not public
     * yet cannot be it: the default one stands in.
     */
    'root' => env('LOCALE_ROOT', 'fa'),

    // A visitor who opens any page of a beta language with ?preview=<key> keeps seeing it for the session
    'preview_key' => env('LOCALE_PREVIEW_KEY'),

    'supported' => [
        'fa' => [
            'prefix' => 'fa',
            'name' => 'فارسی',
            'dir' => 'rtl',
            'hreflang' => 'fa',
            'og_locale' => 'fa_IR',
            'digits' => 'persian',
            'thousands' => '٬',
            'calendar' => 'persian',
            'reads' => ['ar', 'en', 'de', 'fr'],
            'status' => 'public',
        ],
        'ar' => [
            'prefix' => 'ar',
            'name' => 'العربية',
            'dir' => 'rtl',
            'hreflang' => 'ar',
            'og_locale' => 'ar_AR',
            'digits' => 'arabic-indic',
            'thousands' => '٬',
            'calendar' => 'gregorian',
            'reads' => ['en', 'de', 'fr'],
            'font' => ['family' => 'Noto Sans Arabic', 'google' => 'Noto+Sans+Arabic:wght@300..900'],
            // At first only the main pages and the works written in Arabic (docs/plans/i18n-arabic.md, section 9)
            'index' => [
                'routes' => ['home', 'about', 'thanks', 'contact', 'open-data', 'subjects.index', 'libraries.index', 'catalogers.index',
                    'sources.index', 'insights', 'insights.topic', 'posts.index', 'posts.show'],
                'work_language' => 'عربی',
            ],
            'countries' => ['SA', 'IQ', 'EG', 'SY', 'LB', 'JO', 'PS', 'KW', 'BH', 'QA', 'AE', 'OM', 'YE', 'LY', 'TN',
                'DZ', 'MA', 'SD', 'MR'],
            'machine_translation' => (bool) env('LOCALE_AR_MACHINE_TRANSLATION', false),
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
        'sitemap*', 'visits/beacon', 'visits/overflow', 'storage/*', 'notes/*', 'messages/attachments/*', 'api/page-images/*',
        'w/*', 'm/*', 'p/*', 'l/*', 's/*',
        // the review connector and its sign-in (step 14.892)
        'oauth/*', 'mcp/*', '.well-known/*',
    ],
];
