<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advance_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('advance_payments', 'recovery_deadline')) {
                $table->date('recovery_deadline')->nullable();
            }
            if (!Schema::hasColumn('advance_payments', 'interest_rate')) {
                $table->decimal('interest_rate', 5, 2)->default(0);
            }
            if (!Schema::hasColumn('advance_payments', 'monthly_deduction')) {
                $table->decimal('monthly_deduction', 20, 2)->nullable();
            }
            if (!Schema::hasColumn('advance_payments', 'notes')) {
                $table->text('notes')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('advance_payments', function (Blueprint $table) {
            $table->dropColumn(['recovery_deadline', 'interest_rate', 'monthly_deduction', 'notes']);
        });
    }
};
