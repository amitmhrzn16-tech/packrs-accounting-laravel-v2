<?php

use App\Support\CompanyFeature;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Grants every existing company member all 6 actions on every grantable
 * feature so nobody loses access when action-level permissions go live.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $rows = [];

        foreach (DB::table('company_users')->get(['company_id', 'user_id']) as $m) {
            foreach (CompanyFeature::GRANTABLE as $module) {
                foreach (CompanyFeature::ACTIONS as $action) {
                    $rows[] = [
                        'company_id' => $m->company_id,
                        'user_id' => $m->user_id,
                        'module_key' => $module,
                        'action' => $action,
                        'granted_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('company_user_modules')->insert($chunk);
        }
    }

    public function down(): void
    {
        // No-op.
    }
};
