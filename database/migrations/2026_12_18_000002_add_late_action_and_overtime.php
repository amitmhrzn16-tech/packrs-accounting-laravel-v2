<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What lateness costs, and what staying on earns.
 *
 * Both defaults keep every company exactly where it was: lateness still halves
 * the day, and overtime is off until somebody chooses how to count it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // half_day | report_only
            $table->string('late_action', 20)->default('half_day')->after('attendance_grace_minutes');
            // off | after_shift | daily_hours
            $table->string('overtime_mode', 20)->default('off')->after('late_action');
            $table->decimal('overtime_daily_hours', 4, 2)->default(8)->after('overtime_mode');
            $table->unsignedSmallInteger('overtime_min_minutes')->default(30)->after('overtime_daily_hours');
            $table->unsignedSmallInteger('overtime_round_minutes')->default(15)->after('overtime_min_minutes');
            // Null is no cap.
            $table->unsignedSmallInteger('overtime_max_minutes')->nullable()->default(240)->after('overtime_round_minutes');
        });

        Schema::table('attendances', function (Blueprint $table) {
            // Minutes past the grace period, as OfficeAttendanceRules counts them.
            $table->unsignedSmallInteger('late_minutes')->default(0)->after('hours');
            $table->unsignedSmallInteger('overtime_minutes')->default(0)->after('late_minutes');
            // Null when there is none, else pending | approved | rejected.
            $table->string('overtime_status', 20)->nullable()->after('overtime_minutes');
            $table->unsignedSmallInteger('overtime_approved_minutes')->nullable()->after('overtime_status');
            $table->uuid('overtime_reviewed_by')->nullable()->after('overtime_approved_minutes');
            $table->timestamp('overtime_reviewed_at')->nullable()->after('overtime_reviewed_by');

            $table->foreign('overtime_reviewed_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropForeign(['overtime_reviewed_by']);
            $table->dropColumn([
                'late_minutes', 'overtime_minutes', 'overtime_status',
                'overtime_approved_minutes', 'overtime_reviewed_by', 'overtime_reviewed_at',
            ]);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn([
                'late_action', 'overtime_mode', 'overtime_daily_hours',
                'overtime_min_minutes', 'overtime_round_minutes', 'overtime_max_minutes',
            ]);
        });
    }
};
