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
