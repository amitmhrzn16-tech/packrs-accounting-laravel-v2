<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Native (APK) riders authenticate the staff-guard routes with a Sanctum
 * Bearer token instead of the SPA session cookie, and the two token kinds
 * (Staff vs User) must stay isolated to their own route groups.
 */
class StaffTokenAuthTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Staff $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Rider Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $admin->id,
        ]);

        $this->staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Ravi Rider',
            'email' => 'ravi@example.test',
            'phone' => '9812345678',
            'position' => 'rider',
            'is_active' => true,
            'can_login' => true,
            'password' => 'RiderPass!234',
            'created_by' => $admin->id,
        ]);
    }

    public function test_staff_login_with_device_name_issues_token_that_authenticates_rider_routes(): void
    {
        $response = $this->postJson('/api/auth/staff/login', [
            'email' => 'ravi@example.test',
            'password' => 'RiderPass!234',
            'device_name' => 'Packrs Mobile',
        ]);

        $response->assertOk()
            ->assertJsonPath('is_staff_account', true)
            ->assertJsonStructure(['id', 'email', 'token']);

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_type' => Staff::class,
            'tokenable_id' => $this->staff->id,
            'name' => 'Packrs Mobile',
        ]);

        $token = $response->json('token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/staff/me')
            ->assertOk()
            ->assertJsonPath('email', 'ravi@example.test');
    }

    public function test_web_staff_login_without_device_name_issues_no_token(): void
    {
        $this->postJson('/api/auth/staff/login', [
            'email' => 'ravi@example.test',
            'password' => 'RiderPass!234',
        ])->assertOk()->assertJsonMissing(['token']);
    }

    public function test_staff_token_cannot_reach_user_routes(): void
    {
        $token = $this->staff->createToken('Packrs Mobile')->plainTextToken;

        // /auth/me is a User (auth:sanctum + sanctum.user) route.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_user_token_cannot_reach_rider_routes(): void
    {
        $user = User::create([
            'name' => 'Bob',
            'email' => 'bob@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'viewer',
            'password_changed_at' => now(),
        ]);
        $token = $user->createToken('Packrs Mobile')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/staff/me')
            ->assertUnauthorized();
    }

    public function test_logout_revokes_the_staff_token(): void
    {
        $token = $this->staff->createToken('Packrs Mobile')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/staff/logout')
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_type' => Staff::class,
            'tokenable_id' => $this->staff->id,
        ]);
    }
}
