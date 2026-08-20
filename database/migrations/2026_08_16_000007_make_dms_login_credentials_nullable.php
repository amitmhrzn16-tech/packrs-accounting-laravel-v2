<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A DMS connection doesn't always have a username and password.
 *
 * `dms_username` and `dms_password` were NOT NULL from when every connection
 * meant driving a login form. Two cases have since made that wrong:
 *
 *  - a DMS that issues a static API key instead of a login. The controller
 *    already accepts a key with no username, but creating such a config from
 *    scratch would have failed on the constraint — the existing rows only got
 *    away with it because they were updates over a row that already had one.
 *  - a vendor portal, provisioned with the courier's endpoints but deliberately
 *    without the courier's credential; the vendor supplies its own key later.
 *
 * Nothing is lost by relaxing this: HttpDmsClient already refuses to run when a
 * config has neither a key nor a username, and says so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('dms_username')->nullable()->change();
            $table->string('dms_password')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rows legitimately holding nulls would block the constraint coming
        // back, so give them a placeholder rather than failing the rollback.
        \Illuminate\Support\Facades\DB::table('dms_sync_configs')
            ->whereNull('dms_username')->update(['dms_username' => '']);
        \Illuminate\Support\Facades\DB::table('dms_sync_configs')
            ->whereNull('dms_password')->update(['dms_password' => '']);

        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('dms_username')->nullable(false)->change();
            $table->string('dms_password')->nullable(false)->change();
        });
    }
};
