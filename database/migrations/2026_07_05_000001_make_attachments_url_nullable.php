<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attachments stored on the private disk carry disk+path and no static `url`
 * (a fresh signed URL is minted on read), so `url` must be nullable. Without
 * this the insert fails with a NOT NULL violation and uploads 500.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->string('url')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Backfill any nulls before restoring the NOT NULL constraint so the
        // reverse migration can't fail on private-disk rows.
        \DB::table('attachments')->whereNull('url')->update(['url' => '']);

        Schema::table('attachments', function (Blueprint $table) {
            $table->string('url')->nullable(false)->change();
        });
    }
};
