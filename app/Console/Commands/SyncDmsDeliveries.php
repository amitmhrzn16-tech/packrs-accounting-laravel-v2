<?php

namespace App\Console\Commands;

use App\Models\DmsSyncConfig;
use App\Services\Dms\DmsSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Pulls DMS deliveries and reconciles them against rider daily collections.
 *
 * Scheduled hourly (routes/console.php). Re-syncing the same date is
 * idempotent — DmsSyncService clears that date's rows before rewriting them —
 * so running every hour keeps the day's figures current as deliveries land,
 * rather than only being right once at midnight.
 *
 *   php artisan dms:sync                      # today, every enabled company
 *   php artisan dms:sync --date=2026-07-27
 *   php artisan dms:sync --company=<uuid>
 *   php artisan dms:sync --days=3             # today and the 2 days before
 */
class SyncDmsDeliveries extends Command
{
    protected $signature = 'dms:sync
        {--date= : Sync this date (Y-m-d) instead of today}
        {--days=1 : Sync this many days back, ending at --date/today}
        {--company= : Restrict to one company id}
        {--force : Run even when the schedule is disabled by config}';

    protected $description = 'Fetch DMS deliveries and reconcile them against rider daily collections';

    public function handle(DmsSyncService $sync): int
    {
        if (! config('services.dms.live_sync') && ! $this->option('force')) {
            $this->warn('DMS live sync is off (DMS_LIVE_SYNC_ENABLED=false). Use --force to override.');

            return self::SUCCESS;
        }

        $configs = DmsSyncConfig::query()
            ->where('sync_enabled', true)
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', $id))
            ->get()
            // A company can have sync_enabled with no credential saved yet;
            // attempting it would just log a failure every hour.
            ->filter(fn (DmsSyncConfig $c) => filled($c->dms_base_url) && filled($c->getRawOriginal('dms_password')));

        if ($configs->isEmpty()) {
            $this->info('No companies have DMS sync enabled and configured.');

            return self::SUCCESS;
        }

        $end = $this->option('date')
            ? CarbonImmutable::parse($this->option('date'))->startOfDay()
            : CarbonImmutable::now()->startOfDay();

        $days = max(1, (int) $this->option('days'));
        $failures = 0;

        foreach ($configs as $config) {
            for ($i = 0; $i < $days; $i++) {
                $date = $end->subDays($i)->toDateString();

                try {
                    $log = $sync->sync($config, $date, 'scheduled');

                    if ($log->status === 'failed') {
                        $failures++;
                        $this->error("[{$config->company_id}] {$date}: {$log->error_message}");

                        continue;
                    }

                    $this->info(sprintf(
                        '[%s] %s: %d matched, %d new',
                        $config->company_id, $date, $log->matched_count, $log->new_count,
                    ));
                } catch (\Throwable $e) {
                    // sync() records its own failures; this catches anything
                    // that escapes it so one company can't stop the rest.
                    $failures++;
                    Log::error('DMS scheduled sync threw', [
                        'company_id' => $config->company_id,
                        'date' => $date,
                        'error' => $e->getMessage(),
                    ]);
                    $this->error("[{$config->company_id}] {$date}: {$e->getMessage()}");
                }
            }
        }

        // Non-zero on failure so a scheduler alert can pick it up, without
        // hiding the runs that did succeed.
        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
