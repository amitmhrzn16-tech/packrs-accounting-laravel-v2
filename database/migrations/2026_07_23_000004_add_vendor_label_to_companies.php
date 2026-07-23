<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-company label for the "Vendors / Clients" area, so a retail company can
 * call them "Suppliers" and a courier company "Clients". Null falls back to
 * the default "Vendors / Clients".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'vendor_label')) {
                $table->string('vendor_label')->nullable()->after('slack_modules');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'vendor_label')) {
                $table->dropColumn('vendor_label');
            }
        });
    }
};
