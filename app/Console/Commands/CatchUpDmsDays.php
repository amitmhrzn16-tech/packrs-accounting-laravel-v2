<?php

namespace App\Console\Commands;

use App\Models\DmsSyncConfig;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\DmsPackageSyncService;
use App\Services\Dms\DmsVendorClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Read past days from the DMS again, for days the hourly sync missed.
 *
 * A trial by default: it lists what is stored against what the DMS says and
 * saves nothing. `--write` saves the parcels and the vendor COD rows built from
 * them. It never writes to the books and never drafts a cashout, whatever the
 * company's DMS settings say; {@see DmsPackageSyncService::catchUpDay()}.
 *
 * Running it twice is safe: a day that already matches is left as it is.
 *
 *   php artisan dms:catch-up --dates=2026-12-04,2026-12-08
 *   php artisan dms:catch-up --dates=2026-12-04,2026-12-08 --write
 */
class CatchUpDmsDays extends Command
{
    protected $signature = 'dms:catch-up
        {--dates= : The days to read (Y-m-d), separated by commas}
        {--company= : Restrict to one company id}
        {--write : Save what the DMS says; without this nothing is saved}
        {--no-wait : Do not keep clear of the hourly DMS runs}';

    protected $description = 'Compare past days with the DMS and, with --write, save what the hourly sync missed';

    /** Give up when the DMS fails this many days in a row; it is down, not slow. */
    private const FAILURES_IN_A_ROW = 3;

    public function handle(DmsClientFactory $clients): int
    {
        if (! config('services.dms.live_sync')) {
            $this->warn('DMS live sync is off (DMS_LIVE_SYNC_ENABLED=false).');

            return self::FAILURE;
        }

        $dates = $this->dates();
        if ($dates === null) {
            return self::FAILURE;
        }

        // The courier's own connection. A vendor's portal reads its own.
        $configs = DmsSyncConfig::query()
            ->where('sync_enabled', true)
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', $id))
            ->get()
            ->reject(fn (DmsSyncConfig $c) => $c->isVendorSide());

        if ($configs->isEmpty()) {
            $this->error('No courier company has DMS sync enabled.');

            return self::FAILURE;
        }

        $lock = Cache::lock('dms-catch-up', 2 * 60 * 60);
        if (! $lock->get()) {
            $this->error('A catch-up is already running.');

            return self::FAILURE;
        }

        try {
            $failed = 0;
            foreach ($configs as $config) {
                $failed += $this->catchUp($config, $clients, $dates);
            }
        } finally {
            $lock->release();
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param  string[]  $dates */
    private function catchUp(DmsSyncConfig $config, DmsClientFactory $clients, array $dates): int
    {
        $client = $clients->for($config);

        if (! $client instanceof DmsVendorClient) {
            $this->error("{$config->company_id}: this DMS connection cannot list parcels.");

            return 1;
        }

        $write = (bool) $this->option('write');
        $this->info(($write ? 'Saving' : 'Trial, nothing is saved').': '.count($dates).' day(s) for '.$config->company_id);

        $service = new DmsPackageSyncService($client);
        $rows = [];
        $failed = 0;
        $inARow = 0;

        foreach ($dates as $date) {
            $this->keepClearOfTheHourlyRuns();

            try {
                $day = $service->catchUpDay($config, $date, $write);
                $rows[] = $day;
                $inARow = 0;
                $this->line(sprintf(
                    '%s: stored %d parcels, Rs %s; DMS %d parcels, Rs %s; %s',
                    $date,
                    $day['stored_parcels'], number_format($day['stored_cod'], 2),
                    $day['dms_parcels'], number_format($day['dms_cod'], 2),
                    $day['outcome'],
                ));
            } catch (\Throwable $e) {
                $failed++;
                $this->error("{$date}: {$e->getMessage()}");

                if (++$inARow >= self::FAILURES_IN_A_ROW) {
                    $this->error('Stopped: the DMS failed '.$inARow.' days in a row.');

                    break;
                }
            }
        }

        // Only the days that change anything, so the total is what vendor
        // balances would go up by and not the gap on days left alone.
        $adds = array_filter($rows, fn (array $r) => in_array($r['outcome'], ['would add', 'saved'], true));
        $this->info(sprintf(
            '%s %d parcels and Rs %s of vendor COD over %d day(s); %d day(s) read, %d failed.',
            $write ? 'Added' : 'Would add',
            array_sum(array_map(fn ($r) => $r['dms_parcels'] - $r['stored_parcels'], $adds)),
            number_format(array_sum(array_map(fn ($r) => $r['dms_cod'] - $r['stored_cod'], $adds)), 2),
            count($adds),
            count($rows),
            $failed,
        ));

        return $failed;
    }

    /**
     * The days asked for, oldest first; null when any of them cannot be used.
     *
     * Today is refused: it belongs to the hourly sync, which would be writing
     * the same rows.
     *
     * @return string[]|null
     */
    private function dates(): ?array
    {
        $dates = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $this->option('dates'))))));

        if ($dates === []) {
            $this->error('Say which days with --dates=Y-m-d,Y-m-d.');

            return null;
        }

        foreach ($dates as $date) {
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $this->error("\"{$date}\" is not a day.");

                return null;
            }

            if ($date >= CarbonImmutable::now()->toDateString()) {
                $this->error("{$date} is not over yet; the hourly sync reads it.");

                return null;
            }
        }

        sort($dates);

        return $dates;
    }

    /**
     * Wait until none of the hourly DMS runs is due or likely still going.
     *
     * The panel answers about one request at a time. The parcels run starts on
     * the hour, the riders' at quarter past and the open parcels' at half past,
     * each for a few minutes, and a day here takes up to four.
     */
    private function keepClearOfTheHourlyRuns(): void
    {
        if ($this->option('no-wait')) {
            return;
        }

        while (true) {
            $minute = (int) now()->format('i');

            if (($minute >= 5 && $minute <= 10) || ($minute >= 21 && $minute <= 25) || ($minute >= 36 && $minute <= 55)) {
                return;
            }

            Sleep::for(20)->seconds();
        }
    }
}
