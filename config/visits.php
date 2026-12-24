<?php

/*
 * Visit stats (backlog item 103), see App\Support\PageViews.
 */

return [

    // Where page views wait, one file a minute, until fahares:flush-page-views loads them; the day's salt is here too
    'buffer' => env('PAGE_VIEWS_BUFFER', storage_path('framework/page-views')),
    // Where the 404s and route timings wait, one file a minute, until fahares:flush-site-metrics folds them (step 14.535)
    'metrics_buffer' => env('SITE_METRICS_BUFFER', storage_path('framework/site-metrics')),

    // When the admins are told of a surge of crawlers (step 14.815, App\Support\SurgeWatch). Before the surge of
    // 20 Dec 2026 no page had over 100 views a day by one way in; in it the compare page had 150 an hour.
    'surge' => [
        // guests' views in the last hour of one page (or one kind of record) by one way in, and by how many times they
        // must pass that group's own hourly average of the past week
        'views' => 60,
        'views_times' => 5,
        // …nearly each by another visitor, as a crawler that changes its address
        'visitors_share' => 0.9,
        // guests' views in the last hour from one network (/24), of at least this many addresses
        'network_views' => 60,
        'network_ips' => 10,
        // requests a minute in the last ten minutes, and by how many times they must pass the past day's average
        'requests' => 2000,
        'requests_times' => 2.5,
        // the share of the last ten minutes' requests that took over three seconds, and the least number of them
        'slow_share' => 0.1,
        'slow' => 200,
        // the same surge is not told again for this many hours
        'quiet_hours' => 6,
    ],

];
