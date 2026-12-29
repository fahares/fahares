<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    // Sign in with Google (Socialite); without a client id the button is hidden
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('APP_URL') . '/auth/google/callback',
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // The nightly Arabic translation of long texts (`mt:translate`, step 14.709); without a key it does nothing
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        // the most texts one run translates; the rest wait for the next night
        'mt_limit' => (int) env('MT_TRANSLATE_LIMIT', 200),
        // whether the nightly run also takes the typed notes of the copies (step 14.757)
        'mt_notes' => (bool) env('MT_TRANSLATE_NOTES', true),
    ],

    // The host's shared IP-to-country database (step 14.748, App\Support\GeoCountry), mounted read-only at /geoip;
    // without the file the visitor's country is simply not known
    'geoip' => [
        'database' => env('GEOIP_DATABASE', '/geoip/dbip-country-lite.mmdb'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // The reviewer in whose name `suggestions:review` decides when no --as is given (step 14.887)
    'review_desk' => [
        'user' => env('REVIEW_DESK_USER'),
    ],

];
