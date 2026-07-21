<?php

namespace Tests\Feature;

use App\Models\LoginHistory;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
    }

    public function test_registration_creates_user_and_starts_session(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Alice Accountant',
            'email' => 'alice@example.test',
            'password' => 'StrongPass!234',
            'password_confirmation' => 'StrongPass!234',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['id', 'name', 'email', 'role', 'two_factor_enabled'])
            ->assertJsonMissing(['token']);

        $this->assertDatabaseHas('users', ['email' => 'alice@example.test']);
        $this->assertAuthenticated();
    }

    public function test_login_returns_no_token_and_creates_session(): void
    {
        $user = User::create([
            'name' => 'Bob',
            'email' => 'bob@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'viewer',
            'password_changed_at' => now(),
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'bob@example.test',
            'password' => 'StrongPass!234',
        ]);

        $response->assertOk()
            ->assertJsonMissing(['token']);

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('login_history', [
            'email' => 'bob@example.test',
            'success' => true,
        ]);
    }

    public function test_login_with_device_name_issues_bearer_token(): void
    {
        $user = User::create([
            'name' => 'Mona Mobile',
            'email' => 'mona@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'viewer',
            'password_changed_at' => now(),
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'mona@example.test',
            'password' => 'StrongPass!234',
            'device_name' => 'Packrs Mobile',
        ]);

        $response->assertOk()->assertJsonStructure(['id', 'email', 'token']);
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'Packrs Mobile',
        ]);

        // The minted token must authenticate the Bearer-protected API.
        $token = $response->json('token');
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('email', 'mona@example.test');
    }

    public function test_me_endpoint_requires_auth(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_logout_endpoint_returns_ok(): void
    {
        $user = User::create([
            'name' => 'Carol',
            'email' => 'carol@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'viewer',
            'password_changed_at' => now(),
        ]);

        $this->actingAs($user);
        $this->postJson('/api/auth/logout')->assertOk();
    }

    public function test_bad_credentials_records_failure(): void
    {
        $user = User::create([
            'name' => 'Dave',
            'email' => 'dave@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'viewer',
            'password_changed_at' => now(),
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'dave@example.test',
            'password' => 'WrongPass!234',
        ])->assertStatus(422);

        $this->assertEquals(1, LoginHistory::where('email', 'dave@example.test')->where('success', false)->count());
        $this->assertEquals(1, $user->fresh()->failed_login_count);
    }

    public function test_registration_rejects_weak_password(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Weak',
            'email' => 'weak@example.test',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
