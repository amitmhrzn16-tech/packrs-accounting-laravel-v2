<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rider COD Check over a month, and amounts the DMS lowers after delivery.
 *
 *  - `earlier_amount` / `later_amount` / `amount_changed_at`: a parcel counted
 *    as the rider's cash whose amount the DMS has since lowered, often to 0.
 *    The sync writes the new amount over the old one, so without these nobody
 *    could see that the day once came to more.
 *  - `riders_history_next` / `riders_history_to`: past days still to be read,
 *    one at a time, in the background.
 *  - `riders_counted_from`: set when past days are read only to be looked at.
 *    Days before it are shown, and change nothing else: no rider is told to
 *    hand one in, no entry is drafted, and the ledger starts where it did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_rider_assignments', function (Blueprint $table) {
            $table->decimal('earlier_amount', 15, 2)->nullable();
            $table->decimal('later_amount', 15, 2)->nullable();
            $table->dateTime('amount_changed_at')->nullable();
        });
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->date('riders_history_next')->nullable();
            $table->date('riders_history_to')->nullable();
            $table->date('riders_counted_from')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', fn (Blueprint $table) => $table->dropColumn(['riders_history_next', 'riders_history_to', 'riders_counted_from']));
        Schema::table('dms_rider_assignments', fn (Blueprint $table) => $table->dropColumn(['earlier_amount', 'later_amount', 'amount_changed_at']));
    }
};
