<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE `company_users` MODIFY `role` VARCHAR(50) NOT NULL DEFAULT 'viewer'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE `company_users` MODIFY `role` ENUM('company_admin','accountant','viewer') NOT NULL DEFAULT 'viewer'");
    }
};
