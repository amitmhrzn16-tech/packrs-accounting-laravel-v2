<?php

use App\Models\Company;
use App\Models\DmsSyncConfig;
use Illuminate\Database\Migrations\Migration;

/**
 * Stop the DMS sync drafting settlements for Kumari Express.
 *
 * The sync drafts one pending cashout per vendor per date, carrying what was
 * collected and the commission, and deliberately leaving the payment at nought
 * — what is actually paid is a person's decision, not the sync's. That rule is
 * sound for a courier working from those drafts. For one that is not, the COD
 * Cashout page fills with rows reading zero and the real settlements are lost
 * among them.
 *
 * `sync_cod_cashouts` is the setting that writes them, so switching it off is
 * the whole fix for everything still to come.
 *
 * ─── AND NOTHING IS DELETED ─────────────────────────────────────────────────
 * The drafts already on file are left exactly as they are. They are pending
 * rows in the table that also holds money that moved, some of them may be ones
 * somebody means to fill in and settle, and a migration cannot tell those from
 * clutter. Clearing a page is worth nothing set against removing a settlement
 * somebody was going to complete, and the page can be cleared by hand in a way
 * this cannot be undone.
 *
 * They can be removed later, once whoever knows has looked at them.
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

        DmsSyncConfig::whereIn('company_id', $companies)
            ->update(['sync_cod_cashouts' => false]);
    }

    public function down(): void
    {
        // Turning the drafting back on is a decision for whoever wants the
        // drafts, made on the settings page rather than by a rollback.
    }
};
