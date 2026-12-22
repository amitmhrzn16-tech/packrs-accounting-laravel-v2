<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which part of the Rider COD check a parcel belongs to.
 *
 *   cash                 delivered (also once verified or invoiced): owed in
 *   cancelled, online_pay, online_pay_vendor
 *                        that day's parcels shown apart, not cash owed
 *   ready_to_deliver, postponed, call_not_received, location_change
 *                        still with the rider, shown until the status changes
 *   moved_on             was one of those four and has since changed
 *
 * Rows stored before this column read null, and are treated as cash: the old
 * fetch kept delivered parcels only.
 *
 * taken_back_on is the day a parcel was counted as delivered before somebody
 * moved it back to Postponed, Cancelled or another status: it is not counted
 * any more, and the page lists it on that day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_rider_assignments', function (Blueprint $table) {
            $table->string('cod_group', 30)->nullable()->after('is_delivered')->index();
            $table->date('taken_back_on')->nullable()->after('cod_group');
        });
    }

    public function down(): void
    {
        Schema::table('dms_rider_assignments', function (Blueprint $table) {
            $table->dropIndex(['cod_group']);
            $table->dropColumn(['cod_group', 'taken_back_on']);
        });
    }
};
