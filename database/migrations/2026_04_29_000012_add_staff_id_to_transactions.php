<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('transactions', 'staff_id')) {
                $table->uuid('staff_id')->nullable()->after('payment_method');
                $table->foreign('staff_id')->references('id')->on('staff')->nullOnDelete();
                $table->index(['company_id', 'staff_id']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (Schema::hasColumn('transactions', 'staff_id')) {
                $table->dropForeign(['staff_id']);
                $table->dropIndex(['company_id', 'staff_id']);
                $table->dropColumn('staff_id');
            }
        });
    }
};
