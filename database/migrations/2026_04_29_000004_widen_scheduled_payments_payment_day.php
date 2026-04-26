<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_payments', function (Blueprint $table) {
            $table->string('payment_day', 128)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_payments', function (Blueprint $table) {
            $table->string('payment_day', 20)->nullable()->change();
        });
    }
};
