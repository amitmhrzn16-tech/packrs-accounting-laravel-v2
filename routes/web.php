<?php

use App\Http\Controllers\SsoController;
use Illuminate\Support\Facades\Route;

// Login page “Login via DMS”: mint a DMS login URL with the shared token, then redirect the browser to DMS.
Route::get('/sso/login-with-dms', [SsoController::class, 'loginWithDms'])
    ->middleware(['throttle:10,1', 'sso.referrer'])
    ->name('sso.login-with-dms');

// DMS returns here with ?token=…; validate, create session, redirect to SPA (AuthContext → /api/auth/me).
Route::get('/sso/login', [SsoController::class, 'login'])
    ->middleware(['throttle:10,1', 'sso.referrer'])
    ->name('sso.login');

// Public SSO UI flags for the SPA (Vite :5173 has no spa.blade.php inject).
Route::get('/sso/config', [SsoController::class, 'config'])
    ->middleware(['throttle:60,1'])
    ->name('sso.config');

// Serve the React SPA for all non-API routes. The HTML response itself
// must never be cached — if the browser holds onto an older copy that
// references a stale hashed bundle filename, users get the old UI forever.
//
// `api` is excluded deliberately. Without it this catch-all answers any
// unmatched /api/* path with the SPA shell and a 200, so a client asking for
// an endpoint the server doesn't have gets HTML that parses to nothing — a
// missing route becomes an empty result rather than an error. That is how a
// not-yet-deployed endpoint looked like an empty dropdown instead of a failure.
//
// SSO routes above must stay registered first so /sso/* is not swallowed by
// this SPA shell.
Route::get('/{any?}', function () {
    return response()
        ->view('spa')
        ->header('Cache-Control', 'no-cache, no-store, must-revalidate')
        ->header('Pragma', 'no-cache')
        ->header('Expires', '0');
})->where('any', '^(?!api($|/)).*$');
