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

// Pull Nepal Can Move vendor orders and reconcile released COD against the
// company's COD cashouts.
//
// Hourly with a 30-day lookback: re-pulling a range is idempotent (orders are
// refreshed in place by NCM order id), and NCM releases COD days after
// delivery, so a narrow window would never see the payment land.
//
// Off by default — both NCM_SCHEDULE_ENABLED and NCM_LIVE_SYNC_ENABLED must be
// set before this contacts NCM at all.
Schedule::command('ncm:sync')
    ->hourly()
    ->withoutOverlapping(30)
    ->skip(fn () => ! config('services.ncm.schedule_enabled') || ! config('services.ncm.live_sync'));

// Pull from every connection that has it switched on. Each connection is a row
// somebody created in Settings, so there is nothing to gate on env here — a
// company with no connections makes this a no-op query and nothing else.
//
// Every fifteen minutes to match the marketing push, and withoutOverlapping
// because a slow partner must not stack runs.
Schedule::command('integrations:pull')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Drain the vendor-shop webhook outbox — package movements and settlements the
// shops have not been told about yet.
//
// Every five minutes rather than every fifteen: a shop's ledger is stale from
// the moment a parcel is handed over, and this is the only path that closes
// that gap. Cheap when idle — one indexed query returning nothing.
//
// Nothing to gate on env. The work exists only where somebody switched a
// connection's webhook on, and withoutOverlapping keeps a slow shop from
// stacking runs.
Schedule::command('vendor-shop:deliver-webhooks')
    ->everyFiveMinutes()
    ->withoutOverlapping();
