<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('transactions', 'vehicle_id')) {
                $table->unsignedBigInteger('vehicle_id')->nullable()->after('staff_id');
                $table->foreign('vehicle_id')->references('id')->on('fixed_assets')->nullOnDelete();
                $table->index(['company_id', 'vehicle_id']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (Schema::hasColumn('transactions', 'vehicle_id')) {
                $table->dropForeign(['vehicle_id']);
                $table->dropIndex(['company_id', 'vehicle_id']);
                $table->dropColumn('vehicle_id');
            }
        });
    }
};
