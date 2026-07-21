<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supports the bidirectional vendor <-> marketing-client sync: business_type is
 * the industry category mirrored from marketing's clients.business_type. It is
 * distinct from vendor_type (the relationship class — 'vendor'/'client'), which
 * stays accounting-internal and is never synced.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->string('business_type', 120)->nullable()->after('vendor_type');
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn('business_type');
        });
    }
};
