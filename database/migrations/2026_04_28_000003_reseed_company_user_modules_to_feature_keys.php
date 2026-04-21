<?php

use App\Support\CompanyFeature;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Replaces the prior module-key grants (gl/ar/payroll/etc.) with the new
 * sidebar feature keys (income/expenses/salary/etc.). Every existing member
 * gets every grantable feature so no one loses access silently.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('company_user_modules')->delete();

        $members = DB::table('company_users')->get(['company_id', 'user_id']);

        foreach ($members as $m) {
            foreach (CompanyFeature::GRANTABLE as $key) {
                DB::table('company_user_modules')->insert([
                    'company_id' => $m->company_id,
                    'user_id' => $m->user_id,
                    'module_key' => $key,
                    'granted_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // No-op: cannot recover the previous key set deterministically.
    }
};
