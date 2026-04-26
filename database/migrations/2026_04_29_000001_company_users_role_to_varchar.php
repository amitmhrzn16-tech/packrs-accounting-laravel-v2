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
            DB::statement("ALTER TABLE `company_users` MODIFY `role` VARCHAR(50) NOT NULL DEFAULT 'viewer'");
        } else {
            Schema::table('company_users', function (Blueprint $table) {
                $table->string('role', 50)->default('viewer')->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `company_users` MODIFY `role` ENUM('company_admin','accountant','viewer') NOT NULL DEFAULT 'viewer'");
        } else {
            Schema::table('company_users', function (Blueprint $table) {
                $table->string('role')->default('viewer')->change();
            });
        }
    }
};
