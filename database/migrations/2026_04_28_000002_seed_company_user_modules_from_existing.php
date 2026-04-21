<?php

use App\Models\CompanyModule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $coreModules = CompanyModule::CORE_MODULES;
        $now = now();

        $companyUsers = DB::table('company_users')->get(['company_id', 'user_id']);

        foreach ($companyUsers as $cu) {
            $enabledKeys = DB::table('company_modules')
                ->where('company_id', $cu->company_id)
                ->where('enabled', true)
                ->pluck('module_key')
                ->all();

            $modules = array_values(array_unique(array_merge($coreModules, $enabledKeys)));

            foreach ($modules as $key) {
                DB::table('company_user_modules')->updateOrInsert(
                    [
                        'company_id' => $cu->company_id,
                        'user_id' => $cu->user_id,
                        'module_key' => $key,
                    ],
                    [
                        'granted_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }
    }

    public function down(): void
    {
        // Reversible only as "wipe all grants" — explicit truncate is safer
        // to leave to ops; leaving this a no-op.
    }
};
