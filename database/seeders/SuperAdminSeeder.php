<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('SUPERADMIN_EMAIL', 'superadmin@packrs.test');
        $name = env('SUPERADMIN_NAME', 'Super Admin');
        $password = env('SUPERADMIN_PASSWORD', 'SuperAdmin@123');

        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password_hash' => Hash::make($password),
                'role' => 'super_admin',
                'password_changed_at' => now(),
                'must_change_password' => true,
            ]
        );

        $this->command?->info("Super admin ready: {$user->email}");
    }
}
