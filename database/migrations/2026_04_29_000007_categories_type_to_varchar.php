<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Widen categories.type from enum('income','expense') to varchar(50) so that
 * the same table can hold module-scoped category taxonomies (e.g. staff,
 * salary, advances) without losing the income/expense rows that drive
 * transactions and reporting.
 *
 * Validation of the allowed set lives in CategoryController, not the schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `categories` MODIFY `type` VARCHAR(50) NOT NULL");
        } else {
            Schema::table('categories', function (Blueprint $table) {
                $table->string('type', 50)->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `categories` MODIFY `type` ENUM('income','expense') NOT NULL");
        } else {
            Schema::table('categories', function (Blueprint $table) {
                $table->string('type')->change();
            });
        }
    }
};
