<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            CurrencySeeder::class,
            PermissionSeeder::class,
            BackfillCompanyRolesSeeder::class,
            SuperAdminSeeder::class,
            // Idempotent: templates are matched on their key and updated, so
            // improving the shipped wording reaches every company while an
            // already-issued document keeps its own rendered copy.
            DocumentTemplateSeeder::class,
        ]);
    }
}
