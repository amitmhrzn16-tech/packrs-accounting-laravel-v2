<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `scheduled_payments` MODIFY `payment_day` VARCHAR(128) NULL");
        } else {
            Schema::table('scheduled_payments', function (Blueprint $table) {
                $table->string('payment_day', 128)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `scheduled_payments` MODIFY `payment_day` VARCHAR(20) NULL");
        } else {
            Schema::table('scheduled_payments', function (Blueprint $table) {
                $table->string('payment_day', 20)->nullable()->change();
            });
        }
    }
};
