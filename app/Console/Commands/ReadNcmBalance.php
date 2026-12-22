<?php

namespace App\Console\Commands;

use App\Models\NcmBalanceLink;
use App\Models\NcmConfig;
use App\Services\Ncm\NcmRefused;
use App\Services\Ncm\PortalNcmClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Read NCM's pending COD for every company with a balance link that is due.
 *
 * Runs every minute and sends nothing to NCM unless a link is due, which is
 * every half hour of the day (see NcmBalanceLink::due). Lighter than ncm:sync:
 * one sign-in and two pages, no orders and no transfers, and it keeps its
 * figures to itself, so it cannot disturb the sync or the books.
 */
class ReadNcmBalance extends Command
{
    protected $signature = 'ncm:read-balance';

    protected $description = 'Read the NCM balance for the private balance links that are due';

    public function handle(PortalNcmClient $portal): int
    {
        // Asked here as well as in the schedule: this is the switch that stops
        // all unattended NCM traffic, however the command was started.
        if (! config('services.ncm.live_sync')) {
            $this->warn('NCM live sync is off (NCM_LIVE_SYNC_ENABLED=false).');

            return self::SUCCESS;
        }

        $failures = 0;

        foreach (NcmBalanceLink::where('enabled', true)->whereNull('stopped_at')->get() as $link) {
            if (! $link->due(now())) {
                continue;
            }

            $failures += $this->read($link, $portal) ? 0 : 1;
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function read(NcmBalanceLink $link, PortalNcmClient $portal): bool
    {
        // Before asking, so a run that dies half way still waits its half hour.
        $link->forceFill(['last_attempted_at' => now()])->save();

        try {
            $config = NcmConfig::where('company_id', $link->company_id)->first();

            if (! $config || blank($config->portal_email) || blank($config->getRawOriginal('portal_password'))) {
                throw new \RuntimeException('No NCM portal login is saved.');
            }

            $balance = $portal->fetchBalance($config);

            // The old figures stay up through a failure, so what is stored here
            // is always one read: never one page from now and one from before.
            $link->forceFill([
                'pending_cod' => $balance['pending']['net'],
                'pending_cod_parcels' => $balance['pending']['orders'],
                'pending_value' => $balance['value'],
                'pending_value_parcels' => $balance['undelivered'],
                'read_at' => now(),
                'refusals' => 0,
                'last_error' => null,
            ])->save();

            $this->info("[{$link->company_id}] NCM balance read.");

            return true;
        } catch (\Throwable $e) {
            $refusals = $e instanceof NcmRefused ? $link->refusals + 1 : $link->refusals;

            $link->forceFill([
                'last_error' => $e->getMessage(),
                'refusals' => $refusals,
                'stopped_at' => $refusals >= NcmBalanceLink::STOP_AFTER ? now() : null,
            ])->save();

            $this->error("[{$link->company_id}] {$e->getMessage()}");
            Log::warning('NCM balance read failed', [
                'company_id' => $link->company_id,
                'error' => $e->getMessage(),
                'refusals' => $refusals,
            ]);

            return false;
        }
    }
}
