<?php

namespace App\Console\Commands;

use App\Models\NcmConfig;
use App\Services\Ncm\NcmSyncService;
use App\Services\Ncm\NcmTransferBooks;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Pulls Nepal Can Move vendor orders and reconciles released COD against the
 * company's COD cashouts.
 *
 * Scheduled hourly (routes/console.php). Re-pulling a range is idempotent —
 * NcmSyncService refreshes each order in place, keyed on the NCM order id — so
 * a wide lookback is cheap and catches the release event on orders that were
 * already fetched while still in transit.
 *
 *   php artisan ncm:sync                          # last 30 days, every enabled company
 *   php artisan ncm:sync --days=7
 *   php artisan ncm:sync --from=2026-07-01 --to=2026-07-28
 *   php artisan ncm:sync --company=<uuid>
 */
class SyncNcmOrders extends Command
{
    protected $signature = 'ncm:sync
        {--from= : Start of the range (Y-m-d). Defaults to --days before --to}
        {--to= : End of the range (Y-m-d). Defaults to today}
        {--days= : How many days back to pull, ending at --to}
        {--company= : Restrict to one company id}
        {--force : Run even when live sync is disabled by config}';

    protected $description = 'Fetch NCM vendor orders and reconcile released COD against COD cashouts';

    public function handle(NcmSyncService $sync): int
    {
        if (! config('services.ncm.live_sync') && ! $this->option('force')) {
            $this->warn('NCM live sync is off (NCM_LIVE_SYNC_ENABLED=false). Use --force to override.');

            return self::SUCCESS;
        }

        $configs = NcmConfig::query()
            ->where('sync_enabled', true)
            ->when($this->option('company'), fn ($q, $id) => $q->where('company_id', $id))
            ->get()
            // Enough to work with: either an API token, or the portal login.
            //
            // This used to demand a token, which is the wrong question for the
            // client this app actually runs. NCM_CLIENT defaults to `portal`,
            // and the portal feeds — order history, the COD position and the
            // settlement statements — need the portal email and password and
            // nothing else. A company set up with portal credentials and no
            // token was therefore skipped by every scheduled run, so its COD
            // transfers were never fetched at all while the manual Run Sync
            // button, which has no such check, worked perfectly. That gap is
            // what made the settlements look like a feature that did not work.
            ->filter(fn (NcmConfig $c) => filled($c->getRawOriginal('api_token'))
                || (filled($c->getRawOriginal('portal_password')) && filled($c->portal_email)));

        if ($configs->isEmpty()) {
            $this->info('No companies have NCM sync enabled and configured.');

            return self::SUCCESS;
        }

        $to = $this->option('to')
            ? CarbonImmutable::parse($this->option('to'))->startOfDay()
            : CarbonImmutable::now()->startOfDay();

        $days = max(1, (int) ($this->option('days') ?: config('services.ncm.lookback_days', 30)));

        $from = $this->option('from')
            ? CarbonImmutable::parse($this->option('from'))->startOfDay()
            : $to->subDays($days - 1);

        $failures = 0;

        foreach ($configs as $config) {
            try {
                $log = $sync->sync($config, $from->toDateString(), $to->toDateString(), 'scheduled');

                if ($log->status === 'failed') {
                    $failures++;
                    $this->error("[{$config->company_id}] {$log->error_message}");

                    continue;
                }

                $this->info(sprintf(
                    '[%s] %s → %s: %d fetched, %d new, %d updated, %d matched',
                    $config->company_id,
                    $from->toDateString(),
                    $to->toDateString(),
                    $log->fetched_count,
                    $log->created_count,
                    $log->updated_count,
                    $log->matched_count,
                ));

                // The order pull only says what was delivered. Without these
                // two, a scheduled run would leave "pending" as every order
                // ever delivered and never record a release — automating the
                // least useful half. Failure here doesn't fail the run: the
                // orders are still worth having.
                $position = $sync->refreshCodPosition($config);

                if ($position['ok']) {
                    $this->enterTransfers($config);

                    $this->info(sprintf(
                        '[%s] COD: pending %s over %d order(s); %d transfer(s) seen, %d new; %d settlement(s) detailed, %d order(s) released',
                        $config->company_id,
                        number_format($position['pending']['net'], 2),
                        $position['pending']['orders'],
                        $position['transfers_seen'],
                        $position['transfers_new'],
                        $position['details']['transfers'],
                        $position['details']['orders_released'],
                    ));
                } else {
                    // Kept on the config as well as said here, because nobody
                    // reads an hourly cron's output and the screen is where
                    // somebody will be wondering why there are no settlements.
                    $this->warn("[{$config->company_id}] COD position not refreshed: {$position['error']}");
                }

                // Last, so the slow part holds nothing else up. Not after a
                // refused COD read either: NCM is not answering, and this would
                // be a hundred more requests at it.
                if ($position['ok']) {
                    $rechecked = $sync->recheckLeftBehind($config, $log->id);

                    $this->info(sprintf(
                        '[%s] In transit: %d order(s) gone from NCM\'s list looked up, %d no longer in transit, %d not read',
                        $config->company_id, $rechecked['checked'], $rechecked['settled'], $rechecked['failed'],
                    ));
                }
            } catch (\Throwable $e) {
                // sync() records its own failures; this catches anything that
                // escapes it so one company can't stop the rest.
                $failures++;
                Log::error('NCM scheduled sync threw', [
                    'company_id' => $config->company_id,
                    'error' => $e->getMessage(),
                ]);
                $this->error("[{$config->company_id}] {$e->getMessage()}");
            }
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Put new transfers into the books, for a company that switched it on.
     *
     * Its own failure, kept off the sync's: the transfers are stored either
     * way, and the page shows each one that is not in the books yet.
     */
    private function enterTransfers(NcmConfig $config): void
    {
        if (! $config->enter_transfers || ! $config->enter_from) {
            return;
        }

        $books = app(NcmTransferBooks::class);
        $userId = $books->actingUser($config);

        if (! $userId) {
            return;
        }

        try {
            // Far enough back to pick up a statement that would not load the
            // first time, and never before the day somebody chose.
            $from = max(
                $config->enter_from->toDateString(),
                CarbonImmutable::now()->subDays(45)->toDateString(),
            );
            $done = $books->enter($config, $from, null, $userId);

            $this->info(sprintf(
                '[%s] Books: %d transfer(s) entered as %d pending entr(ies), %d to check, %d waiting for a statement',
                $config->company_id, $done['transfers'], $done['entries'], $done['check'], $done['waiting'],
            ));
        } catch (\Throwable $e) {
            Log::error('NCM transfers could not be entered in the books', [
                'company_id' => $config->company_id,
                'error' => $e->getMessage(),
            ]);
            $this->warn("[{$config->company_id}] Transfers not entered in the books: {$e->getMessage()}");
        }
    }
}
