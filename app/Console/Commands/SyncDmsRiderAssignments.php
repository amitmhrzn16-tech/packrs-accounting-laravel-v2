<?php

namespace App\Console\Commands;

use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncLog;
use App\Services\Dms\DmsRiderAssignmentSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Pull which rider has which parcel from the DMS and settle each rider's day.
 *
 * Reads the Deliveries report (which names the rider) for the last few days,
 * stores one assignment per parcel, and rebuilds each rider's settlement:
 * delivered COD against what they handed in. With the company's
 * `post_rider_settlements` switch on, each settlement also gets a draft journal
 * entry for a person to post. See RiderSettlementService.
 *
 * Scheduled hourly (routes/console.php) and safe to re-run: assignments are
 * keyed on the parcel, settlements on rider and day, and a posted entry is
 * never changed.
 *
 *   php artisan dms:sync-riders                     # today
 *   php artisan dms:sync-riders --requested         # days asked for on the page
 *   php artisan dms:sync-riders --date=2026-12-18
 *   php artisan dms:sync-riders --days=7 --company=<uuid>
 */
class SyncDmsRiderAssignments extends Command
{
    protected $signature = 'dms:sync-riders
        {--date= : Last day to sync (Y-m-d), default today}
        {--days=1 : How many days back, ending at --date}
        {--requested : Only the days someone asked for from the Rider COD check page}
        {--company= : Restrict to one company id}
        {--force : Run even when DMS live sync is off}';

    protected $description = 'Fetch DMS rider assignments and settle each rider\'s COD for the day';

    public function handle(DmsRiderAssignmentSyncService $sync): int
    {
        if (! config('services.dms.live_sync') && ! $this->option('force')) {
            $this->warn('DMS live sync is off (DMS_LIVE_SYNC_ENABLED=false). Use --force to override.');

            return self::SUCCESS;
        }

        $configs = DmsSyncConfig::query()
            ->where('sync_enabled', true)
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', $id))
            ->get()
            // Riders are the courier's; a vendor shop's connection has none.
            ->reject(fn (DmsSyncConfig $c) => $c->isVendorSide())
            ->filter(fn (DmsSyncConfig $c) => filled($c->dms_base_url)
                && (filled($c->getRawOriginal('dms_password')) || filled($c->getRawOriginal('dms_api_key'))));

        if ($configs->isEmpty()) {
            $this->info('No courier companies have DMS sync enabled and configured.');

            return self::SUCCESS;
        }

        $to = $this->option('date')
            ? CarbonImmutable::parse($this->option('date'))->startOfDay()
            : CarbonImmutable::now()->startOfDay();
        $from = $to->subDays(max(1, (int) $this->option('days')) - 1);

        $failures = 0;

        foreach ($configs as $config) {
            // A day somebody asked for from the page. Taken off the config
            // before the fetch, so a second press while this one runs is a new
            // request rather than lost.
            if ($this->option('requested')) {
                if ($config->riders_requested_from === null) {
                    continue;
                }

                $from = CarbonImmutable::parse($config->riders_requested_from->toDateString());
                $to = CarbonImmutable::parse(($config->riders_requested_to ?? $config->riders_requested_from)->toDateString());

                $config->forceFill([
                    'riders_requested_from' => null,
                    'riders_requested_to' => null,
                ])->save();
            }

            $log = DmsSyncLog::create([
                'config_id' => $config->id,
                'sync_type' => 'riders',
                'status' => 'running',
                'sync_date' => $to->toDateString(),
                'started_at' => now(),
            ]);

            try {
                $result = $sync->sync($config, $from->toDateString(), $to->toDateString(), $log->id);

                $matched = DmsRiderSettlement::where('company_id', $config->company_id)
                    ->whereDateFrom('date', $from->toDateString())
                    ->whereDateUpTo('date', $to->toDateString())
                    ->where('status', DmsRiderSettlement::STATUS_MATCHED)
                    ->count();

                $drafted = DmsRiderSettlement::where('company_id', $config->company_id)
                    ->whereDateFrom('date', $from->toDateString())
                    ->whereDateUpTo('date', $to->toDateString())
                    ->where('posting_status', DmsRiderSettlement::POSTING_DRAFT)
                    ->count();

                $log->update([
                    'status' => 'completed',
                    'package_count' => $result['assignments'],
                    'matched_count' => $matched,
                    'new_count' => $result['settlements'] - $matched,
                    'posted_count' => $drafted,
                    'completed_at' => now(),
                ]);

                $this->info(sprintf(
                    '[%s] %s to %s: %d parcel(s) with a rider, %d reassigned, %d rider-day(s), %d matched, %d draft entr(ies).',
                    $config->company_id,
                    $from->toDateString(),
                    $to->toDateString(),
                    $result['assignments'],
                    $result['reassigned'],
                    $result['settlements'],
                    $matched,
                    $drafted,
                ));
            } catch (\Throwable $e) {
                $failures++;
                $log->update([
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'completed_at' => now(),
                ]);
                $this->error("[{$config->company_id}] {$e->getMessage()}");
            }
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
