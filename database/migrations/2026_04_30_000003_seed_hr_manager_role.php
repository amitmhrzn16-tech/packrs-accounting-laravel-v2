<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $companyIds = DB::table('companies')->pluck('id');

        foreach ($companyIds as $cid) {
            $exists = DB::table('company_roles')
                ->where('company_id', $cid)
                ->where('key', 'hr_manager')
                ->exists();
            if ($exists) {
                continue;
            }
            DB::table('company_roles')->insert([
                'company_id' => $cid,
                'key' => 'hr_manager',
                'label' => 'HR Manager',
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('company_roles')
            ->where('key', 'hr_manager')
            ->where('is_system', true)
            ->delete();
    }
};
