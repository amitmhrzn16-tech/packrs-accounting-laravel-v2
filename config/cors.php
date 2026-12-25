<?php

return [

    'paths' => [
        'api/*',
        'sanctum/csrf-cookie',
        'login',
        'logout',
    ],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_unique(array_filter(array_merge(
        [env('FRONTEND_URL', 'http://localhost:5173')],
        env('APP_URL') ? [rtrim((string) env('APP_URL'), '/')] : [],
    )))),

    // The packaged mobile app (Capacitor) runs from WebView origin
    // https://localhost and talks to the production API in token/Bearer mode,
    // so this origin MUST be allowed in ALL environments (including production)
    // or APK login fails with a CORS "network error". Token auth (not cookies)
    // means there's no credential-theft vector via this origin, and the cookie
    // SPA is separately protected by SameSite. See docs/mobile-apk.md.
    'allowed_origins_patterns' => [
        '#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#',
        // The iPhone app's own address. Only an installed app can have it.
        '#^capacitor://localhost$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,
];
