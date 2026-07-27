<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Push new/changed COD cashouts to the external marketing site. No-ops until
// MARKETING_SYNC_URL is set, so it is safe to leave scheduled before go-live.
// Requires the system cron to run `php artisan schedule:run` every minute.
Schedule::command('marketing:sync-cod-cashouts')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Pull DMS deliveries and reconcile them against rider daily collections.
//
// Hourly rather than daily: re-syncing a date is idempotent (the service
// rewrites that date's rows), so the day's figures stay current as deliveries
// land instead of only being right after midnight.
//
// The run is a headless login + paged HTML fetch against the DMS, so
// withoutOverlapping matters — a slow DMS must not stack runs on top of each
// other. Skipped entirely unless DMS_SCHEDULE_ENABLED and DMS_LIVE_SYNC_ENABLED
// are both on, and the command itself no-ops when no company is configured.
Schedule::command('dms:sync')
    ->hourly()
    ->withoutOverlapping(30)
    ->skip(fn () => ! config('services.dms.schedule_enabled') || ! config('services.dms.live_sync'));
