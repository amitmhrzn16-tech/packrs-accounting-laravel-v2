<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fine for each day absent without approved leave, on top of losing the
 * day's pay. Off until a company chooses one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // off | amount (money per day) | days (extra days' pay per day)
            $table->string('absence_fine_mode', 20)->default('off')->after('late_action');
            $table->decimal('absence_fine_value', 10, 2)->default(0)->after('absence_fine_mode');
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['absence_fine_mode', 'absence_fine_value']));
    }
};
