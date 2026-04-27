<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('salary_payments', 'bonus_lines')) {
                $table->json('bonus_lines')->nullable();
            }
            if (! Schema::hasColumn('salary_payments', 'deduction_lines')) {
                $table->json('deduction_lines')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('salary_payments', function (Blueprint $table) {
            if (Schema::hasColumn('salary_payments', 'bonus_lines')) {
                $table->dropColumn('bonus_lines');
            }
            if (Schema::hasColumn('salary_payments', 'deduction_lines')) {
                $table->dropColumn('deduction_lines');
            }
        });
    }
};
