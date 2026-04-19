<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'payroll_default_deductions')) {
                $table->json('payroll_default_deductions')->nullable();
            }
            if (!Schema::hasColumn('companies', 'payroll_default_bonuses')) {
                $table->json('payroll_default_bonuses')->nullable();
            }
            if (!Schema::hasColumn('companies', 'notification_email')) {
                $table->string('notification_email')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn([
                'payroll_default_deductions',
                'payroll_default_bonuses',
                'notification_email',
            ]);
        });
    }
};
