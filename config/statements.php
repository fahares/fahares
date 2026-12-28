<?php

return [

    /*
    | The properties whose columns are written from the statements (the stage «live», backlog item 206, step 7 of
    | docs/plans/statement-model-phase2.md), by key, as a comma-separated list: STATEMENTS_LIVE=scribe. Empty: every
    | property is at the stage its definition gives (the scribe: «shadow», where today's code writes the columns and
    | the statements are only compared with them). Taking a key out puts its writers back as they were.
    */
    'live' => array_values(array_filter(array_map('trim', explode(',', (string) env('STATEMENTS_LIVE', ''))))),

];
