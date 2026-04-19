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
        DB::statement('ALTER TABLE entry_logs MODIFY performed_by CHAR(36) NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE entry_logs MODIFY performed_by CHAR(36) NOT NULL');
    }
};
