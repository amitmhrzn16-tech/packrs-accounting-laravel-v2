<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // The original schema had `created_by_id` constrained to `users`,
        // which made it impossible to record a staff (rider) upload. Drop
        // the FK + NOT NULL so staff uploads can store NULL there and we
        // can also note which staff did the upload separately.
        Schema::table('attachments', function (Blueprint $table) {
            $driver = DB::getDriverName();
            if ($driver !== 'sqlite') {
                $table->dropForeign(['created_by_id']);
            }
            $table->uuid('created_by_id')->nullable()->change();
            $table->uuid('created_by_staff_id')->nullable()->after('created_by_id');
        });

        Schema::table('attachments', function (Blueprint $table) {
            $driver = DB::getDriverName();
            if ($driver !== 'sqlite') {
                $table->foreign('created_by_id')->references('id')->on('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $driver = DB::getDriverName();
            if ($driver !== 'sqlite') {
                $table->dropForeign(['created_by_id']);
            }
            $table->dropColumn('created_by_staff_id');
        });

        Schema::table('attachments', function (Blueprint $table) {
            $driver = DB::getDriverName();
            if ($driver !== 'sqlite') {
                $table->foreign('created_by_id')->references('id')->on('users');
            }
        });
    }
};
