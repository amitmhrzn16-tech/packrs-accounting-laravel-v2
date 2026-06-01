<?php

namespace App\Console\Commands;

use App\Models\Vendor;
use App\Services\MarketingClientSync;
use Illuminate\Console\Command;

/**
 * One-time reconciliation: push every existing vendor of the marketing-linked
 * company (MARKETING_API_DEFAULT_COMPANY_ID) to the marketing CRM. Marketing
 * dedupes on normalized phone, so this is safe to re-run. Use after go-live to
 * seed the marketing client list from current vendors.
 */
class BackfillVendorsToMarketing extends Command
{
    protected $signature = 'marketing:backfill-vendors {--dry-run : Count without sending}';

    protected $description = 'Push all existing vendors of the marketing-linked company to the marketing CRM.';

    public function handle(MarketingClientSync $sync): int
    {
        $companyId = config('app.marketing_api_default_company_id');
        if (! $companyId) {
            $this->error('MARKETING_API_DEFAULT_COMPANY_ID is not set — nothing to back-fill.');

            return self::FAILURE;
        }

        $vendors = Vendor::where('company_id', $companyId)->get();
        $this->info("Found {$vendors->count()} vendor(s) for company {$companyId}.");

        if ($this->option('dry-run') || $vendors->isEmpty()) {
            return self::SUCCESS;
        }

        $sent = $sync->pushMany($vendors);
        $this->info("Pushed {$sent}/{$vendors->count()} vendor(s) to the marketing CRM.");

        return $sent === $vendors->count() ? self::SUCCESS : self::FAILURE;
    }
}
