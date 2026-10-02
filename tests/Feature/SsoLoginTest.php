<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SsoLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        config([
            'sso.client_id' => 'packrs-accounting',
            'sso.dms_base_url' => 'https://dms.test',
            'sso.shared_redirect_token' => 'shared-secret',
            'sso.default_role' => 'viewer',
            'sso.post_login_path' => '/dashboard',
        ]);
    }

    public function test_login_with_dms_redirects_to_minted_url(): void
    {
        Http::fake([
            'https://dms.test/api/sso/packrs-accounting/login-intent' => Http::response([
                'intent' => 'abc',
                'login_url' => 'https://dms.test/sso/packrs-accounting/login?intent=abc',
                'expires_at' => now()->addMinutes(5)->timestamp,
                'client' => 'packrs-accounting',
            ], 200),
        ]);

        $this->get('/sso/login-with-dms')
            ->assertRedirect('https://dms.test/sso/packrs-accounting/login?intent=abc');
    }

    public function test_login_with_dms_denied_when_not_configured(): void
    {
        config(['sso.dms_base_url' => null]);

        $this->get('/sso/login-with-dms')
            ->assertRedirect('/login?sso=denied');
    }

    public function test_login_with_dms_denied_when_client_id_missing(): void
    {
        config(['sso.client_id' => '']);

        $this->get('/sso/login-with-dms')
            ->assertRedirect('/login?sso=denied');
    }

    public function test_sso_config_exposes_public_flags(): void
    {
        $this->getJson('/sso/config')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('dms_base_url', 'https://dms.test')
            ->assertJsonMissingPath('shared_redirect_token')
            ->assertJsonMissingPath('client_id');
    }

    public function test_sso_login_provisions_new_viewer_and_redirects_to_dashboard(): void
    {
        Http::fake([
            'https://dms.test/api/sso/packrs-accounting/validate' => Http::response([
                'valid' => true,
                'client' => 'packrs-accounting',
                'email' => 'sso.user@example.test',
                'username' => 'ssouser',
                'full_name' => 'SSO User',
                'phone' => '9800000000',
                'country_code' => '+977',
                'is_vendor' => false,
                'vendor' => null,
            ], 200),
        ]);

        $this->get('/sso/login?token=fake-jwt')
            ->assertRedirect('/dashboard?sso=ok');

        $user = User::where('email', 'sso.user@example.test')->first();
        $this->assertNotNull($user);
        $this->assertSame('viewer', $user->role);
        $this->assertSame('SSO User', $user->name);
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('company_users', ['user_id' => $user->id]);

        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('email', 'sso.user@example.test')
            ->assertJsonPath('role', 'viewer');
    }

    public function test_sso_login_reuses_existing_user_and_keeps_role(): void
    {
        $existing = User::create([
            'name' => 'Existing Accountant',
            'email' => 'acct@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'accountant',
            'password_changed_at' => now(),
        ]);

        Http::fake([
            'https://dms.test/api/sso/packrs-accounting/validate' => Http::response([
                'valid' => true,
                'client' => 'packrs-accounting',
                'email' => 'acct@example.test',
                'username' => 'acct',
                'full_name' => 'Existing Accountant',
                'phone' => '',
                'country_code' => '',
                'is_vendor' => false,
                'vendor' => null,
            ], 200),
        ]);

        $this->get('/sso/login?token=fake-jwt')
            ->assertRedirect('/dashboard?sso=ok');

        $this->assertSame(1, User::where('email', 'acct@example.test')->count());
        $this->assertSame('accountant', $existing->fresh()->role);
        $this->assertAuthenticatedAs($existing);
    }

    public function test_sso_login_fails_on_invalid_token(): void
    {
        Http::fake([
            'https://dms.test/api/sso/packrs-accounting/validate' => Http::response([
                'valid' => false,
            ], 200),
        ]);

        $this->get('/sso/login?token=bad')
            ->assertRedirect('/login?sso=failed');

        $this->assertGuest();
    }

    public function test_sso_login_fails_when_validate_client_mismatches(): void
    {
        Http::fake([
            'https://dms.test/api/sso/packrs-accounting/validate' => Http::response([
                'valid' => true,
                'client' => 'vendor-shop',
                'email' => 'sso.user@example.test',
                'username' => 'ssouser',
                'full_name' => 'SSO User',
                'phone' => '',
                'country_code' => '',
            ], 200),
        ]);

        $this->get('/sso/login?token=fake-jwt')
            ->assertRedirect('/login?sso=failed');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'sso.user@example.test']);
    }

    public function test_sso_vendor_login_creates_company_and_assigns_company_admin(): void
    {
        Http::fake([
            'https://dms.test/api/sso/packrs-accounting/validate' => Http::response([
                'valid' => true,
                'client' => 'packrs-accounting',
                'email' => 'vendor.owner@example.test',
                'username' => 'vendorowner',
                'full_name' => 'Vendor Owner',
                'phone' => '9811111111',
                'country_code' => '+977',
                'is_vendor' => true,
                'vendor' => [
                    'id' => 17,
                    'name' => 'Test Vendor 1',
                    'email' => 'shop@example.test',
                    'phone' => '9822222222',
                    'country_code' => '+977',
                    'address' => 'Street 1',
                    'city' => 'Kathmandu',
                    'postal_code' => '43000',
                ],
            ], 200),
        ]);

        $this->get('/sso/login?token=fake-jwt')
            ->assertRedirect('/dashboard?sso=ok');

        $user = User::where('email', 'vendor.owner@example.test')->first();
        $this->assertNotNull($user);
        $this->assertSame('viewer', $user->role);

        $company = Company::where('name', 'Test Vendor 1')->first();
        $this->assertNotNull($company);

        $this->assertDatabaseHas('company_users', [
            'company_id' => $company->id,
            'user_id' => $user->id,
            'role' => 'company_admin',
        ]);
        $this->assertTrue(
            CompanyUserModule::where('company_id', $company->id)
                ->where('user_id', $user->id)
                ->exists()
        );
    }

    public function test_sso_vendor_login_is_idempotent_and_reuses_company(): void
    {
        Http::fake([
            'https://dms.test/api/sso/packrs-accounting/validate' => Http::response([
                'valid' => true,
                'client' => 'packrs-accounting',
                'email' => 'vendor.owner@example.test',
                'username' => 'vendorowner',
                'full_name' => 'Vendor Owner',
                'phone' => '9811111111',
                'country_code' => '+977',
                'is_vendor' => true,
                'vendor' => [
                    'id' => 17,
                    'name' => 'Test Vendor 1',
                    'email' => 'shop@example.test',
                    'phone' => '9822222222',
                    'country_code' => '+977',
                    'address' => 'Street 1',
                    'city' => 'Kathmandu',
                    'postal_code' => '43000',
                ],
            ], 200),
        ]);

        $this->get('/sso/login?token=fake-jwt')->assertRedirect('/dashboard?sso=ok');
        $this->get('/sso/login?token=fake-jwt')->assertRedirect('/dashboard?sso=ok');

        $this->assertSame(1, Company::where('name', 'Test Vendor 1')->count());
        $this->assertSame(1, User::where('email', 'vendor.owner@example.test')->count());
        $user = User::where('email', 'vendor.owner@example.test')->first();
        $this->assertSame(1, CompanyUser::where('user_id', $user->id)->count());
    }
}
