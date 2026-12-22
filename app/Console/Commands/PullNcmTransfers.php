<?php

namespace App\Console\Commands;

use App\Models\NcmConfig;
use App\Services\Ncm\NcmSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Pull NCM's COD transfers for the dates somebody asked for on the NCM page.
 *
 * Runs every minute and does nothing, and sends nothing to NCM, unless a range
 * is waiting. It only reads and stores: what goes into the books is decided on
 * the page, or by the hourly sync when that is switched on.
 *
 *   php artisan ncm:pull-transfers
 *   php artisan ncm:pull-transfers --from=2026-11-01 --to=2026-11-30 --company=<uuid>
 */
class PullNcmTransfers extends Command
{
    protected $signature = 'ncm:pull-transfers
        {--from= : Start of a range to pull now (Y-m-d), instead of what was asked for on the page}
        {--to= : End of that range (Y-m-d)}
        {--company= : Restrict to one company id}';

    protected $description = 'Fetch NCM COD transfers and their statements for a requested range';

    public function handle(NcmSyncService $sync): int
    {
        if (! config('services.ncm.live_sync')) {
            $this->warn('NCM live sync is off (NCM_LIVE_SYNC_ENABLED=false).');

            return self::SUCCESS;
        }

        $direct = $this->option('from') && $this->option('to');
        $failures = 0;

        $configs = NcmConfig::query()
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', $id))
            ->when(! $direct, fn ($q) => $q->whereNotNull('transfers_requested_from'))
            ->get()
            ->filter(fn (NcmConfig $c) => filled($c->portal_email)
                && filled($c->getRawOriginal('portal_password')));

        foreach ($configs as $config) {
            $from = $direct ? $this->option('from') : $config->transfers_requested_from->toDateString();
            $to = $direct ? $this->option('to') : ($config->transfers_requested_to ?? $config->transfers_requested_from)->toDateString();
            $asked = $config->transfers_requested_at?->toDateTimeString();
            $error = null;

            try {
                $result = $sync->pullTransfers($config, $from, $to);
                $details = $result['details'];

                if ($details['failed'] > 0) {
                    $error = "{$details['failed']} of {$details['transfers']} NCM statement(s) could not be read. Pull the same dates again to retry only those.";
                }

                $this->info(sprintf(
                    '[%s] %s to %s: %d transfer(s), %d new, %d statement(s) read, %d failed',
                    $config->company_id, $from, $to,
                    $result['transfers_seen'], $result['transfers_new'],
                    $details['transfers'] - $details['failed'], $details['failed'],
                ));
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }

            if ($error !== null) {
                $failures++;
                $this->error("[{$config->company_id}] {$error}");
                Log::warning('NCM transfer pull failed', ['company_id' => $config->company_id, 'error' => $error]);
            }

            // Tried once and taken off, whatever came of it. A request left on
            // after a failure would sign in to NCM again every minute, which is
            // how an account gets blocked. A range asked for while this one ran
            // has a later time on it and stays.
            $fresh = $config->fresh();
            $same = $fresh->transfers_requested_at?->toDateTimeString() === $asked;

            $fresh->forceFill([
                'cod_last_error' => $error,
                'cod_last_attempted_at' => now(),
                'transfers_pulled_at' => now(),
            ] + ($same && ! $direct ? [
                'transfers_requested_from' => null,
                'transfers_requested_to' => null,
            ] : []))->save();
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
