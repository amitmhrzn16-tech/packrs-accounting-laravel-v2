<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->boolean('is_half_day')->default(false)->after('end_date');
            $table->string('half_day_period')->nullable()->after('is_half_day'); // first_half | second_half
            $table->decimal('days_count', 5, 2)->default(0)->after('half_day_period');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropColumn(['is_half_day', 'half_day_period', 'days_count']);
        });
    }
};
