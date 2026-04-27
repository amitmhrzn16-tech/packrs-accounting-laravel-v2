<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Splits the new `hr` and `attendance` features out from `staff`. Anyone who
 * currently has a grant on `staff` keeps the HR/Attendance pages they had
 * before — we copy each existing (company_id, user_id, action) staff grant
 * onto matching `hr` and `attendance` rows.
 *
 * Idempotent — relies on the unique key (company_id, user_id, module_key, action).
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $rows = DB::table('company_user_modules')
            ->where('module_key', 'staff')
            ->get(['company_id', 'user_id', 'action', 'granted_by']);

        foreach ($rows as $row) {
            foreach (['hr', 'attendance'] as $newKey) {
                DB::table('company_user_modules')->updateOrInsert(
                    [
                        'company_id' => $row->company_id,
                        'user_id' => $row->user_id,
                        'module_key' => $newKey,
                        'action' => $row->action,
                    ],
                    [
                        'granted_by' => $row->granted_by,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }
    }

    public function down(): void
    {
        DB::table('company_user_modules')
            ->whereIn('module_key', ['hr', 'attendance'])
            ->delete();
    }
};
