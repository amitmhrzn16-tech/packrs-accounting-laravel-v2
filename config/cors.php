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

    // Allow any localhost / 127.0.0.1 port for dev convenience ONLY. In
    // production this pattern is dropped so the allowed origins are strictly
    // FRONTEND_URL / APP_URL.
    'allowed_origins_patterns' => env('APP_ENV', 'production') === 'production'
        ? []
        : ['#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#'],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,
];
