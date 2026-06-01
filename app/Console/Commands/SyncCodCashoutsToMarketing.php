<?php

namespace App\Console\Commands;

use App\Models\CodCashout;
use App\Services\MarketingCashoutSync;
use Illuminate\Console\Command;

/**
 * Safety-net sweep for the marketing mirror. The primary path is the live
 * "on approve" push in CodCashoutController; this command resends anything
 * that push missed (marketing was down) or that changed after it was synced.
 *
 * Not scheduled by default — run it manually after an outage, or wire it
 * into routes/console.php on an interval if you want belt-and-braces.
 *
 * Eligible rows:
 *   - status = completed and never synced (an approve-time push that failed), OR
 *   - already synced but updated since (e.g. a later rejection/edit) so the
 *     marketing side stays consistent.
 */
class SyncCodCashoutsToMarketing extends Command
{
    protected $signature = 'cod-cashouts:sync-marketing {--dry-run : Report eligible rows without sending}';

    protected $description = 'Resend approved COD cashouts to the marketing system that the on-approve push missed or that changed since.';

    public function handle(MarketingCashoutSync $sync): int
    {
        $query = CodCashout::query()
            ->where(function ($q) {
                $q->where(function ($q) {
                    $q->whereNull('marketing_synced_at')->where('status', 'completed');
                })->orWhere(function ($q) {
                    $q->whereNotNull('marketing_synced_at')
                        ->whereColumn('updated_at', '>', 'marketing_synced_at');
                });
            })
            ->orderBy('id');

        $total = $query->count();

        if ($total === 0) {
            $this->info('Nothing to sync — marketing is up to date.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info("[DRY-RUN] {$total} cashout(s) eligible to resend.");

            return self::SUCCESS;
        }

        $synced = $sync->pushMany($query->get());
        $this->info("Synced {$synced}/{$total} cashout(s) to marketing.");

        return $synced === $total ? self::SUCCESS : self::FAILURE;
    }
}
