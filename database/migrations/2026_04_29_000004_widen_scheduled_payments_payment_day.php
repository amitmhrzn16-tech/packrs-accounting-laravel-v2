<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE `scheduled_payments` MODIFY `payment_day` VARCHAR(128) NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE `scheduled_payments` MODIFY `payment_day` VARCHAR(20) NULL");
    }
};
