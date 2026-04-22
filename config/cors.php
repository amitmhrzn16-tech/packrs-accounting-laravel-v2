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

    // Allow any localhost / 127.0.0.1 port (dev convenience; tighten in prod).
    'allowed_origins_patterns' => [
        '#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,
];
