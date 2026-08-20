<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remember which kind of business a company is.
 *
 * The chart-of-accounts template was already chosen at company creation and
 * passed to CompanyProvisioningService, which used it to seed accounts and
 * categories — and then threw it away. Nothing downstream could ask "is this a
 * courier or a clothing shop?", so every company got the same dashboard whether
 * it moved parcels or sold dresses.
 *
 * The template key is the honest answer to that question — it already encodes
 * the business model, and reusing it means there is one profile concept rather
 * than two that can disagree.
 *
 * Backfill is evidence-based rather than guessed: a company with a DMS sync
 * config is running deliveries, so it is logistics. Everything else lands on
 * `blank` (a neutral, fully generic dashboard) for an admin to set, because
 * inventing a profile for a live company would silently change what its
 * dashboard shows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('profile')->default('blank')->after('name');
        });

        // A DMS integration alone doesn't make a company a courier — a vendor
        // shop connects to the same DMS to watch its own parcels. Only a
        // courier-side config is evidence of running the deliveries.
        if (Schema::hasTable('dms_sync_configs')) {
            DB::table('companies')
                ->whereIn('id', fn ($q) => $q->select('company_id')
                    ->from('dms_sync_configs')
                    ->where('perspective', 'courier'))
                ->update(['profile' => 'logistics']);
        }
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('profile');
        });
    }
};
