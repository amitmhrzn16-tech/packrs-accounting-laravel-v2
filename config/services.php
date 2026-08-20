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

        // 'http' (default) talks to the DMS vendor JSON API — packages, COD and
        // the vendor list. 'scraping' drives the CodeIgniter admin panel through
        // its login form and reads the Deliveries table instead.
        //
        // IMPORTANT: an install whose DMS has no JSON API must set
        // DMS_CLIENT=scraping in its .env, or every sync will fail against
        // endpoints that don't exist.
        'client' => env('DMS_CLIENT', 'http'),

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
        // Defaults ON. It shipped off, which left "Test Connection" — the tool
        // for finding out whether the token and paths are right — answering
        // "live calls are disabled" instead of actually testing anything. The
        // env var stays as a kill switch for stopping all outbound NCM traffic.
        'live_sync' => env('NCM_LIVE_SYNC_ENABLED', true),

        // Hourly scheduled pull. Now ON by default: it was held off while the
        // contract was unproven, and the portal feeds have since been read
        // against the live account. Each run re-pulls a lookback window and
        // refreshes the COD position; set false to leave sync manual-only.
        'schedule_enabled' => env('NCM_SCHEDULE_ENABLED', true),

        // How far back each scheduled run re-pulls. NCM settles COD in
        // batches days after delivery, so a same-day window would miss the
        // release event on orders already fetched.
        'lookback_days' => env('NCM_LOOKBACK_DAYS', 30),

        // 'portal' (default) reads the order history from the vendor portal,
        // which is the only place NCM lists orders. 'http' uses the API alone —
        // per-id reads only, no history.
        'client' => env('NCM_CLIENT', 'portal'),
    ],

];
