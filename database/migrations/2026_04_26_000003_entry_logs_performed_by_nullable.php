<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Allow logging from background tasks / system actions where no auth user exists.
        Schema::table('entry_logs', function (Blueprint $table) {
            $table->uuid('performed_by')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('entry_logs', function (Blueprint $table) {
            $table->uuid('performed_by')->nullable(false)->change();
        });
    }
};
