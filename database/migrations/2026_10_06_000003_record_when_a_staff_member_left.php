<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When somebody left, so the attendance sheet can stop listing them.
 *
 * `is_active` already took a leaver off the sheet, and it is the wrong lever
 * for it in one specific way: it has no date. Deactivating somebody who left on
 * the 20th removes them from every sheet, including the first nineteen days they
 * actually worked — days that may not be marked yet, and that nobody can go back
 * and mark once the name is gone. So the choice was between a sheet listing
 * people who left months ago and a sheet that cannot be completed for the month
 * they left in.
 *
 * A date settles both. `left_on` is the person's last working day: they appear
 * on that day's sheet and every earlier one, and on none after it.
 *
 * Deliberately separate from `is_active`, which stays what it is — the switch
 * that stops a login, keeps somebody out of new pickers, and hides them from
 * the staff list. Somebody working out their notice is still active and has a
 * leaving date; somebody suspended is inactive and has none. Collapsing the two
 * would mean a final salary run could not see a person it still has to pay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->date('left_on')->nullable()->after('join_date');
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropColumn('left_on');
        });
    }
};
