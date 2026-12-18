<?php

return [

    // Punches older than this are refused, so the machine's years of history
    // are not replayed into attendance when a device is first added.
    'max_age_days' => (int) env('BIOMETRIC_MAX_AGE_DAYS', 35),

    // Private disk for punch photos and clips; served only to signed-in HR.
    'disk' => env('BIOMETRIC_DISK', 'local'),
];
