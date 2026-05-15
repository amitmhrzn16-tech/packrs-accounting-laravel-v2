<?php

use Illuminate\Support\Facades\Route;

// Serve the React SPA for all non-API routes. The HTML response itself
// must never be cached — if the browser holds onto an older copy that
// references a stale hashed bundle filename, users get the old UI forever.
Route::get('/{any?}', function () {
    return response()
        ->view('spa')
        ->header('Cache-Control', 'no-cache, no-store, must-revalidate')
        ->header('Pragma', 'no-cache')
        ->header('Expires', '0');
})->where('any', '.*');
