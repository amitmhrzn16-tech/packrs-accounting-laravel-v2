<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The DMS invoice a followed shop's parcel was settled on. The next reading fills it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_parcel_statuses', function (Blueprint $table) {
            $table->string('invoice_no', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dms_parcel_statuses', function (Blueprint $table) {
            $table->dropColumn('invoice_no');
        });
    }
};
