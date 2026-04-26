<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Allow logging from background tasks / system actions where no auth user exists.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE entry_logs MODIFY performed_by CHAR(36) NULL');
        } else {
            Schema::table('entry_logs', function (Blueprint $table) {
                $table->uuid('performed_by')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE entry_logs MODIFY performed_by CHAR(36) NOT NULL');
        } else {
            Schema::table('entry_logs', function (Blueprint $table) {
                $table->uuid('performed_by')->nullable(false)->change();
            });
        }
    }
};
