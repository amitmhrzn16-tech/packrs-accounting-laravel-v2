<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Give a vendor its own books.
 *
 * Until now a vendor was a contact record inside the courier's company: a name,
 * a phone, a bank account. There was nowhere for ABC Company to log in, no
 * chart of accounts of its own, and no way for the COD the courier collected on
 * its behalf to become ABC's sales.
 *
 * A vendor portal is a real Company in the same install, linked back to the
 * courier's vendor row. Same tenancy model as every other company — modules,
 * chart of accounts, users, dashboard — so nothing about it is a special case
 * except that something else provisioned it.
 *
 * Two columns and one setting:
 *
 *  - `vendors.portal_company_id` — the vendor's own company, once provisioned.
 *  - `vendors.portal_profile`    — the chart-of-accounts template chosen for it
 *    at creation, kept so the choice is auditable after the fact.
 *  - `dms_sync_configs.cashout_sync_mode` — how the vendor wants the courier's
 *    completed cashouts to land in its books. The vendor's call, not the
 *    courier's, so it lives on the vendor's own config.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->uuid('portal_company_id')->nullable()->after('vendor_type');
            $table->string('portal_profile')->nullable()->after('portal_company_id');

            $table->foreign('portal_company_id')->references('id')->on('companies')->nullOnDelete();
            $table->index('portal_company_id');
        });

        Schema::table('dms_sync_configs', function (Blueprint $table) {
            // pending      — mirror as a pending receipt for the vendor to approve
            // auto_approve — mirror already approved
            // notify       — record nothing; the vendor enters it themselves
            $table->string('cashout_sync_mode')->default('pending')->after('sync_cod_cashouts');
        });

        // Where a courier already has a linked vendor account pointing at an
        // in-app vendor, that vendor is the one a portal would belong to. No
        // data to backfill yet — portals are created explicitly.
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn('cashout_sync_mode');
        });

        Schema::table('vendors', function (Blueprint $table) {
            $table->dropForeign(['portal_company_id']);
            $table->dropIndex(['portal_company_id']);
            $table->dropColumn(['portal_company_id', 'portal_profile']);
        });
    }
};
