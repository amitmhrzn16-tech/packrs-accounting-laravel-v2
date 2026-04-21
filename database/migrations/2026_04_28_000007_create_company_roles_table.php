<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('key', 50);
            $table->string('label', 100);
            $table->boolean('is_system')->default(false);
            $table->timestamps();

            $table->unique(['company_id', 'key'], 'company_roles_unique');
        });

        $now = now();
        $seeds = [
            ['key' => 'company_admin', 'label' => 'Company Admin'],
            ['key' => 'accountant', 'label' => 'Accountant'],
            ['key' => 'viewer', 'label' => 'Viewer'],
        ];

        $companyIds = DB::table('companies')->pluck('id');
        foreach ($companyIds as $cid) {
            foreach ($seeds as $s) {
                DB::table('company_roles')->insert([
                    'company_id' => $cid,
                    'key' => $s['key'],
                    'label' => $s['label'],
                    'is_system' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_roles');
    }
};
