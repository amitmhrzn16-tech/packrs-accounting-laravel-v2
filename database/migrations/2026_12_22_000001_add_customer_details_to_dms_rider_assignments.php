<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer and package details the DMS gives for each parcel, so the
 * Rider COD check can show them when a rider's row is opened. The fetch
 * already reads them from All Packages; they were not being kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_rider_assignments', function (Blueprint $table) {
            $table->string('customer_name')->nullable()->after('vendor_name');
            $table->string('customer_phone', 50)->nullable()->after('customer_name');
            $table->text('customer_address')->nullable()->after('customer_phone');
            $table->string('package_type', 100)->nullable()->after('customer_address');
        });
    }

    public function down(): void
    {
        Schema::table('dms_rider_assignments', function (Blueprint $table) {
            $table->dropColumn(['customer_name', 'customer_phone', 'customer_address', 'package_type']);
        });
    }
};
