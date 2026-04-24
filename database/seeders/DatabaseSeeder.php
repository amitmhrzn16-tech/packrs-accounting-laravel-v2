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
        ]);
    }
}
