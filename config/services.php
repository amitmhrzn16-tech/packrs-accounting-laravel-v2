<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
        'webhooks' => [
            'advances' => env('SLACK_WEBHOOK_ADVANCES'),
            'general' => env('SLACK_WEBHOOK_GENERAL'),
        ],
    ],

    // DMS sync now defaults ON. It was held off while HttpDmsClient had
    // hardcoded placeholder endpoints; those are per-company config now, so
    // there's a real call to make. Timeouts are short (5s connect / 15s read)
    // so a slow DMS can't hang a PHP worker. Set DMS_LIVE_SYNC_ENABLED=false to
    // stop the app contacting the DMS host at all.
    'dms' => [
        'live_sync' => env('DMS_LIVE_SYNC_ENABLED', true),

        // 'scraping' (default) drives the CodeIgniter admin panel through its
        // login form and reads the Deliveries table. 'http' expects a JSON API.
        'client' => env('DMS_CLIENT', 'scraping'),

        // Hourly scheduled sync. Runs only for companies with sync_enabled and
        // a configured credential; set false to leave sync manual-only.
        'schedule_enabled' => env('DMS_SCHEDULE_ENABLED', true),
    ],

    // Nepal Can Move vendor API. Read-only: the sync pulls orders and COD
    // status, and never writes back to NCM.
    //
    // Live calls default OFF because the endpoint contract has not been
    // verified against NCM's docs yet — turn it on once "Test connection" has
    // confirmed the paths for your account. Credentials are per company, in
    // ncm_configs, not here: this file only holds the switches.
    'ncm' => [
        'live_sync' => env('NCM_LIVE_SYNC_ENABLED', false),

        // Hourly scheduled pull. Runs only for companies with sync_enabled and
        // a stored token; set false to leave the sync manual-only.
        'schedule_enabled' => env('NCM_SCHEDULE_ENABLED', false),

        // How far back each scheduled run re-pulls. NCM settles COD in
        // batches days after delivery, so a same-day window would miss the
        // release event on orders already fetched.
        'lookback_days' => env('NCM_LOOKBACK_DAYS', 30),
    ],

];
