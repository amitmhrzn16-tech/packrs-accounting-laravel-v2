<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_cash_payments', function (Blueprint $table) {
            $table->json('lines')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('daily_cash_payments', function (Blueprint $table) {
            $table->dropColumn('lines');
        });
    }
};
