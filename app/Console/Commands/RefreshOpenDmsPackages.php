<?php

namespace App\Console\Commands;

use App\Models\DmsSyncConfig;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\DmsPackageSyncService;
use App\Services\Dms\DmsVendorClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Keep parcels that are still moving up to date.
 *
 * `dms:sync` works one date at a time, which is right for the day's figures —
 * it rewrites that date's ledger and posts against it. But a parcel booked on
 * Sunday and still in transit on Wednesday belongs to no date being synced, so
 * its status froze where it was when its own date last ran. "Ongoing" and "COD
 * not settled yet" are exactly the parcels that live across dates, so on the
 * hourly run they were the one thing that never moved.
 *
 * This fetches a rolling window and stores what comes back. Nothing else: the
 * ledger and the posting are per-date and describe settled money, and
 * re-deriving them from a rolling window would post the same COD again.
 *
 *   php artisan dms:refresh-open              # last 30 days, every vendor-side config
 *   php artisan dms:refresh-open --days=7
 *   php artisan dms:refresh-open --company=<uuid>
 */
class RefreshOpenDmsPackages extends Command
{
    protected $signature = 'dms:refresh-open
        {--company= : Restrict to one company id}
        {--days=30 : How far back to look for parcels still in progress}
        {--force : Run even when DMS live sync is off}';

    protected $description = 'Re-fetch DMS parcels that have not been delivered or settled yet';

    public function handle(DmsClientFactory $clients): int
    {
        if (! config('services.dms.live_sync') && ! $this->option('force')) {
            $this->warn('DMS live sync is off (DMS_LIVE_SYNC_ENABLED=false). Use --force to override.');

            return self::SUCCESS;
        }

        $configs = DmsSyncConfig::query()
            ->where('sync_enabled', true)
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', $id))
            ->get()
            // A config can be enabled with no credential saved yet; attempting
            // it would only log a failure every hour.
            ->filter(fn (DmsSyncConfig $c) => filled($c->dms_base_url)
                && (filled($c->getRawOriginal('dms_password')) || filled($c->getRawOriginal('dms_api_key'))));

        if ($configs->isEmpty()) {
            $this->info('No companies have DMS sync enabled and configured.');

            return self::SUCCESS;
        }

        $to = Carbon::now()->toDateString();
        $from = Carbon::now()->subDays(max(1, (int) $this->option('days')))->toDateString();
        $failed = 0;

        foreach ($configs as $config) {
            $client = $clients->for($config);

            // Only the vendor/package API carries parcel status. A courier
            // config on the delivery endpoint has nothing in flight to refresh.
            if (! $client instanceof DmsVendorClient) {
                continue;
            }

            try {
                $result = (new DmsPackageSyncService($client))->refreshOpen($config, $from, $to);

                $this->info(sprintf(
                    '%s: refreshed %d parcel(s) from %s to %s.',
                    $config->company_id,
                    $result['packages'],
                    $from,
                    $to,
                ));
            } catch (\Throwable $e) {
                $failed++;
                $this->error("{$config->company_id}: {$e->getMessage()}");
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
