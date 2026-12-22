<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When an exchange's photos were deleted by the seven-day clean-up.
 *
 * Without it an entry whose photo has been cleaned up looks exactly like one
 * the rider never photographed, and the office would chase the rider for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exchange_orders', function (Blueprint $table) {
            $table->timestamp('photos_deleted_at')->nullable()->after('verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('exchange_orders', function (Blueprint $table) {
            $table->dropColumn('photos_deleted_at');
        });
    }
};
