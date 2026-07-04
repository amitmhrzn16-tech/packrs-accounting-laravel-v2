<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Master Dashboard Snapshot Auth
    |--------------------------------------------------------------------------
    |
    | Static shared secret presented by the Master Dashboard when it calls
    | GET /api/dashboard/snapshot. Generate with:
    |   php -r "echo bin2hex(random_bytes(32));"
    |
    | DASHBOARD_DEFAULT_COMPANY_ID picks the tenant when the request omits
    | a ?company_id=… query string. Required for snapshot calls to succeed.
    |
    */
    'dashboard_token' => env('DASHBOARD_TOKEN'),
    'dashboard_default_company_id' => env('DASHBOARD_DEFAULT_COMPANY_ID'),
    // Optional comma-separated IP allowlist. Empty = no IP restriction.
    'dashboard_allowed_ips' => env('DASHBOARD_ALLOWED_IPS'),

    /*
    | Marketing-site COD lookup API. Separate, revocable shared secret used by
    | an external marketing site to reconcile COD cashouts by vendor name +
    | phone. MARKETING_API_DEFAULT_COMPANY_ID picks the tenant when the request
    | omits a ?company_id=… query string.
    */
    'marketing_api_token' => env('MARKETING_API_TOKEN'),
    'marketing_api_default_company_id' => env('MARKETING_API_DEFAULT_COMPANY_ID'),
    // Optional comma-separated IP allowlist. Empty = no IP restriction.
    'marketing_api_allowed_ips' => env('MARKETING_API_ALLOWED_IPS'),

    /*
    | Outbound COD cashout sync → marketing site. The scheduled command
    | marketing:sync-cod-cashouts POSTs new/changed cashouts to MARKETING_SYNC_URL
    | (Bearer MARKETING_SYNC_SECRET). Leave MARKETING_SYNC_URL empty to disable;
    | the command then no-ops and rows queue until a URL is configured.
    */
    'marketing_sync_url' => env('MARKETING_SYNC_URL'),
    'marketing_sync_secret' => env('MARKETING_SYNC_SECRET'),

    /*
    | Outbound vendor → marketing client sync. When a vendor is created/edited
    | (default company only), it is upserted into the marketing CRM's client
    | list at MARKETING_CLIENTS_URL, authed with the same MARKETING_SYNC_SECRET
    | Bearer token. Empty URL → silent no-op (safe to ship before go-live).
    */
    'marketing_clients_url' => env('MARKETING_CLIENTS_URL'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
