<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            if (! Schema::hasColumn('cod_cashouts', 'staff_id')) {
                $table->uuid('staff_id')->nullable()->after('vendor_name');
                $table->foreign('staff_id')->references('id')->on('staff')->nullOnDelete();
                $table->index(['company_id', 'staff_id']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            if (Schema::hasColumn('cod_cashouts', 'staff_id')) {
                $table->dropForeign(['staff_id']);
                $table->dropIndex(['company_id', 'staff_id']);
                $table->dropColumn('staff_id');
            }
        });
    }
};
