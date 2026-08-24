<?php

namespace App\Console\Commands;

use App\Services\MarketingCodSync;
use Illuminate\Console\Command;

/**
 * Pushes new / changed COD cashouts to the external marketing site.
 *
 * Scheduled every fifteen minutes (see routes/console.php). No-ops silently
 * until MARKETING_SYNC_URL is configured. Run --dry-run to preview how many
 * rows would be sent without posting or marking anything.
 *
 * Examples:
 *   php artisan marketing:sync-cod-cashouts
 *   php artisan marketing:sync-cod-cashouts --dry-run
 *   php artisan marketing:sync-cod-cashouts --limit=50
 */
class SyncCodCashoutsToMarketing extends Command
{
    protected $signature = 'marketing:sync-cod-cashouts
        {--limit=200 : Max rows to push in one run}
        {--dry-run : Report what would be sent without posting or marking}';

    protected $description = 'Push new/changed COD cashouts to the external marketing site.';

    public function handle(MarketingCodSync $sync): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        $result = $sync->run($limit, $dryRun);

        if (! $result['configured'] && ! $dryRun) {
            $this->warn('MARKETING_SYNC_URL is not set — skipped. '
                ."{$result['found']} cashout(s) are waiting and will flush once the URL is configured.");

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info("Dry run: {$result['found']} cashout(s) would be pushed (nothing posted or marked).");

            return self::SUCCESS;
        }

        $this->info("Pushed {$result['sent']} of {$result['found']} pending cashout(s) to the marketing site.");

        return self::SUCCESS;
    }
}
