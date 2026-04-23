<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            // Weekday CSV (e.g. "Monday,Thursday") — when this vendor expects payments.
            $table->string('payment_days', 128)->nullable()->after('notes');

            // Banking
            $table->string('bank_name', 100)->nullable()->after('payment_days');
            $table->string('bank_account_name', 100)->nullable()->after('bank_name');
            $table->string('bank_account_number', 50)->nullable()->after('bank_account_name');
            $table->string('bank_branch', 100)->nullable()->after('bank_account_number');

            // Khalti (Nepali digital wallet)
            $table->string('khalti_name', 100)->nullable()->after('bank_branch');
            $table->string('khalti_number', 50)->nullable()->after('khalti_name');

            // Citizenship (Nepali ID)
            $table->string('citizenship_number', 100)->nullable()->after('khalti_number');
            $table->string('citizenship_issued_place', 255)->nullable()->after('citizenship_number');
            $table->date('citizenship_issued_date')->nullable()->after('citizenship_issued_place');
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn([
                'payment_days',
                'bank_name',
                'bank_account_name',
                'bank_account_number',
                'bank_branch',
                'khalti_name',
                'khalti_number',
                'citizenship_number',
                'citizenship_issued_place',
                'citizenship_issued_date',
            ]);
        });
    }
};
