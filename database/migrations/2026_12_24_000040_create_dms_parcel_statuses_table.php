<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every parcel of the shops whose statuses are followed, prepaid ones included.
 *
 * Kept apart from dms_packages, which feeds the books and so has only COD
 * parcels, and only while they are open or delivered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_vendor_accounts', function (Blueprint $table) {
            $table->boolean('track_parcels')->default(false);
        });

        Schema::create('dms_parcel_statuses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('dms_vendor_account_id')->constrained('dms_vendor_accounts')->cascadeOnDelete();
            $table->string('package_number');
            $table->string('vendor_name');
            $table->string('vendor_key');
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->string('status', 100);
            $table->string('package_type')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->date('created_date')->nullable();
            $table->dateTime('read_at');

            $table->unique(['company_id', 'package_number']);
            $table->index(['company_id', 'vendor_key', 'created_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dms_parcel_statuses');
        Schema::table('dms_vendor_accounts', function (Blueprint $table) {
            $table->dropColumn('track_parcels');
        });
    }
};
