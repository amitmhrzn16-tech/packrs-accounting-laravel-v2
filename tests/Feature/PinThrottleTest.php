<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserPin;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PIN unlock must be rate-limited PER USER, not via the login limiter (whose
 * per-email cap collapses to a shared ''-bucket for the email-less PIN payload
 * and would throttle the whole app to a handful of unlocks per minute).
 */
class PinThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPin(string $email): User
    {
        $this->seed([PermissionSeeder::class]);

        $user = User::create([
            'name' => 'PIN User',
            'email' => $email,
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin',
            'password_changed_at' => now(),
        ]);

        UserPin::create([
            'user_id' => $user->id,
            'pin_hash' => Hash::make('1234'),
            'is_set' => true,
        ]);

        return $user;
    }

    public function test_pin_verify_throttles_after_ten_attempts_for_one_user(): void
    {
        $user = $this->userWithPin('pin-a@example.test');
        Sanctum::actingAs($user);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/user/pin/verify', ['pin' => '9999'])
                ->assertStatus(403); // wrong PIN — reached the controller, not throttled
        }

        $this->postJson('/api/user/pin/verify', ['pin' => '9999'])
            ->assertStatus(429); // 11th within the minute is throttled
    }

    public function test_pin_verify_throttle_is_isolated_between_users(): void
    {
        $userA = $this->userWithPin('pin-x@example.test');
        Sanctum::actingAs($userA);
        for ($i = 0; $i < 12; $i++) {
            $this->postJson('/api/user/pin/verify', ['pin' => '9999']);
        }
        // A is now throttled.
        $this->postJson('/api/user/pin/verify', ['pin' => '9999'])->assertStatus(429);

        // A different user is unaffected — proves per-user keying, not a shared bucket.
        $userB = $this->userWithPin('pin-y@example.test');
        Sanctum::actingAs($userB);
        $this->postJson('/api/user/pin/verify', ['pin' => '9999'])->assertStatus(403);
    }
}
