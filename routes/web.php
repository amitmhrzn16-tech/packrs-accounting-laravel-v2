<?php

use Illuminate\Support\Facades\Route;

// How to put the app on an iPhone, which takes no install file. A plain page, so
// it opens fast and before signing in. Must stay above the catch-all below.
Route::view('/iphone', 'iphone');

// Serve the React SPA for all non-API routes. The HTML response itself
// must never be cached — if the browser holds onto an older copy that
// references a stale hashed bundle filename, users get the old UI forever.
//
// `api` is excluded deliberately. Without it this catch-all answers any
// unmatched /api/* path with the SPA shell and a 200, so a client asking for
// an endpoint the server doesn't have gets HTML that parses to nothing — a
// missing route becomes an empty result rather than an error. That is how a
// not-yet-deployed endpoint looked like an empty dropdown instead of a failure.
Route::get('/{any?}', function () {
    return response()
        ->view('spa')
        ->header('Cache-Control', 'no-cache, no-store, must-revalidate')
        ->header('Pragma', 'no-cache')
        ->header('Expires', '0');
})->where('any', '^(?!api($|/)).*$');
