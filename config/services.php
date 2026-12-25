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
        // The Slack app's Signing Secret (Basic Information → App Credentials).
        // Every slash command and button press is refused without it, so the
        // inbound side is off until this is set.
        'signing_secret' => env('SLACK_SIGNING_SECRET'),
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
        'webhooks' => [
            'advances' => env('SLACK_WEBHOOK_ADVANCES'),
            'general' => env('SLACK_WEBHOOK_GENERAL'),
        ],
        // Where the DMS status report goes until somebody picks another channel
        // in Settings: #dms-reporting in the Packrs workspace.
        'dms_report_channel' => env('SLACK_DMS_REPORT_CHANNEL', 'C04GKNVFP2R'),
    ],

    // DMS sync now defaults ON. It was held off while HttpDmsClient had
    // hardcoded placeholder endpoints; those are per-company config now, so
    // there's a real call to make. Timeouts are short (5s connect / 15s read)
    // so a slow DMS can't hang a PHP worker. Set DMS_LIVE_SYNC_ENABLED=false to
    // stop the app contacting the DMS host at all.
    'dms' => [
        'live_sync' => env('DMS_LIVE_SYNC_ENABLED', true),

        // 'http' (default) talks to the DMS vendor JSON API — packages, COD and
        // the vendor list. 'scraping' (default) drives the CodeIgniter admin
        // panel through its login form and reads the Deliveries table instead.
        //
        // Scraping is the default because that is what the live DMS actually
        // is. An install that defaulted to 'http' would fail every sync against
        // endpoints that don't exist, and the fix would be an env var nobody
        // knew to set — so the safe driver is the one you get for free.
        'client' => env('DMS_CLIENT', 'scraping'),

        // Wall-clock budget for one scrape, in seconds. 0 derives it from
        // PHP's own max_execution_time (less headroom to record the failure),
        // which is the right answer for a web request; the CLI has no limit and
        // gets the client's own default. Set a number here only to override
        // both — a scrape that runs past the server's limit is killed outside
        // PHP, which leaves the sync log stuck on "running" with no reason.
        'scrape_budget_seconds' => (int) env('DMS_SCRAPE_BUDGET_SECONDS', 0),

        // The rider fetch searches All Packages once per rider per day, and the
        // panel takes seconds per search. On the command line it gets this long
        // instead; a web request still gets the limit above.
        'rider_budget_seconds' => (int) env('DMS_RIDER_BUDGET_SECONDS', 900),

        // The vendors' evening count reads about 35 pages, one at a time.
        'vendor_count_budget_seconds' => (int) env('DMS_VENDOR_COUNT_BUDGET_SECONDS', 1500),

        // Hourly scheduled sync. Runs only for companies with sync_enabled and
        // a configured credential; set false to leave sync manual-only.
        'schedule_enabled' => env('DMS_SCHEDULE_ENABLED', true),
    ],

    // Delete exchange order photos 7 days after the entry. A deleted photo
    // cannot be brought back; false stops the daily clean-up.
    'exchange_photos' => [
        'auto_delete' => env('EXCHANGE_PHOTOS_AUTO_DELETE', true),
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

        // Wait between two statements, in milliseconds. A month is about
        // forty-five of them, and NCM's portal is read at a person's pace.
        'pause_ms' => (int) env('NCM_PAUSE_MS', 700),

        // How many in-transit orders that NCM's list no longer shows are looked
        // up one by one after each hourly pull. 0 switches it off.
        'recheck_per_run' => (int) env('NCM_RECHECK_PER_RUN', 150),
    ],

    'onboarding' => [
        // Where to reach the onboarding system beside this app, and the key both
        // read from this disk. Written by deploy-onboarding.sh, never by hand.
        'set_up_file' => storage_path('app/private/onboarding-set-up.json'),
    ],

];
