<?php

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsSyncConfig;
use Illuminate\Database\Migrations\Migration;

/**
 * Take the DMS-drafted settlements off Kumari Express, and stop drafting more.
 *
 * The sync drafts one pending cashout per vendor per date, carrying what was
 * collected and the commission, and deliberately leaving the payment at nought
 * — what is actually paid is a person's decision, not the sync's. That is a
 * reasonable rule for a courier working from those drafts, and no use at all to
 * one that is not: the COD Cashout page fills with rows reading zero and the
 * real settlements are lost among them.
 *
 * So this removes them for that company and switches the drafting off, which is
 * the setting that put them there. Without the second half the next hourly sync
 * would simply write them again.
 *
 * Deliberately narrow. Only:
 *
 *   • that one company,
 *   • only rows the sync itself wrote, keyed `DMS-<date>-<vendor>`,
 *   • only while still `pending`.
 *
 * Anything settled, cancelled, or entered by a person is left exactly as it is.
 * A draft somebody has since completed is a real settlement now and none of
 * this applies to it.
 *
 * Deleted through the model rather than the query builder so the observers run:
 * a cashout that reached a vendor's portal takes its mirrored copy with it
 * instead of leaving an orphan behind.
 */
return new class extends Migration
{
    public function up(): void
    {
        $companies = Company::withoutGlobalScopes()
            ->where('name', 'like', 'Kumari Express%')
            ->pluck('id');

        if ($companies->isEmpty()) {
            return;
        }

        CodCashout::withoutGlobalScopes()
            ->whereIn('company_id', $companies)
            ->where('reference_no', 'like', 'DMS-%')
            ->where('status', 'pending')
            ->orderBy('id')
            ->chunkById(200, function ($cashouts) {
                foreach ($cashouts as $cashout) {
                    $cashout->delete();
                }
            });

        // The setting that wrote them. Left on, the next sync rewrites them.
        DmsSyncConfig::whereIn('company_id', $companies)
            ->update(['sync_cod_cashouts' => false]);
    }

    public function down(): void
    {
        // The drafts are not recreated: they were derived from a sync that can
        // derive them again, and inventing rows to reverse a deletion would put
        // back zeroes nobody wanted. Turning the setting back on is a decision
        // for whoever wants the drafts, made on the settings page.
    }
};
