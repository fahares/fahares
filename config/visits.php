<?php

/*
 * Visit stats (backlog item 103), see App\Support\PageViews.
 */

return [

    // Where page views wait, one file a minute, until fahares:flush-page-views loads them; the day's salt is here too
    'buffer' => env('PAGE_VIEWS_BUFFER', storage_path('framework/page-views')),
    // Where the 404s and route timings wait, one file a minute, until fahares:flush-site-metrics folds them (step 14.535)
    'metrics_buffer' => env('SITE_METRICS_BUFFER', storage_path('framework/site-metrics')),

];
