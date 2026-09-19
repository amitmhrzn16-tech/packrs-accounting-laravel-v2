<?php

namespace Tests\Feature;

use App\Models\PasswordResetToken;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Changing a password takes the old keys back.
 *
 * A password change is usually somebody saying "I think someone else has
 * this", and a reset is the recovery path for an account already in the wrong
 * hands. If the Bearer token that was minted for the mobile app keeps working
 * afterwards, neither has done anything: the person believes they have locked
 * the account and whoever had it still has it, indefinitely, because these
 * tokens do not expire.
 */
class PasswordChangeRevokesCredentialsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
    }

    private function user(string $email = 'carol@example.test'): User
    {
        return User::create([
            'name' => 'Carol',
            'email' => $email,
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'viewer',
            'password_changed_at' => now(),
        ]);
    }

    public function test_changing_a_password_revokes_other_devices(): void
    {
        $user = $this->user();

        // The phone signed in a while ago; the laptop is doing the changing.
        $phone = $user->createToken('phone')->plainTextToken;
        $laptop = $user->createToken('laptop')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$laptop}")
            ->postJson('/api/auth/change-password', [
                'current_password' => 'StrongPass!234',
                'new_password' => 'EvenStronger!567',
                'new_password_confirmation' => 'EvenStronger!567',
            ])->assertOk();

        // Only the laptop's own token survives.
        $this->assertSame(1, $user->tokens()->count());

        // And the phone's token no longer opens anything. The guard caches the
        // user it resolved on the application the test client reuses, so it
        // has to be cleared or the next request answers from that cache
        // instead of re-reading the token.
        Auth::forgetGuards();

        $this->withHeader('Authorization', "Bearer {$phone}")
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_the_device_doing_the_changing_stays_signed_in(): void
    {
        $user = $this->user();

        $current = $user->createToken('phone')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$current}")
            ->postJson('/api/auth/change-password', [
                'current_password' => 'StrongPass!234',
                'new_password' => 'EvenStronger!567',
                'new_password_confirmation' => 'EvenStronger!567',
            ])->assertOk();

        Auth::forgetGuards();

        $this->withHeader('Authorization', "Bearer {$current}")
            ->getJson('/api/auth/me')
            ->assertOk();
    }

    public function test_resetting_a_password_revokes_everything(): void
    {
        $user = $this->user();
        $user->createToken('phone');
        $user->createToken('tablet');

        $token = Str::random(64);
        PasswordResetToken::create([
            'user_id' => $user->id,
            'token' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token,
            'password' => 'EvenStronger!567',
            'password_confirmation' => 'EvenStronger!567',
        ])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_reset_also_burns_any_other_outstanding_link(): void
    {
        $user = $this->user();

        $used = Str::random(64);
        $spare = Str::random(64);

        foreach ([$used, $spare] as $raw) {
            PasswordResetToken::create([
                'user_id' => $user->id,
                'token' => hash('sha256', $raw),
                'expires_at' => now()->addHour(),
            ]);
        }

        $this->postJson('/api/auth/reset-password', [
            'token' => $used,
            'password' => 'EvenStronger!567',
            'password_confirmation' => 'EvenStronger!567',
        ])->assertOk();

        // The second link was mailed to the same inbox; if that inbox is the
        // thing that was compromised, it must not still be a way back in.
        $this->postJson('/api/auth/reset-password', [
            'token' => $spare,
            'password' => 'AttackerChoice!89',
            'password_confirmation' => 'AttackerChoice!89',
        ])->assertStatus(400);
    }

    public function test_an_admin_setting_a_password_revokes_that_users_tokens(): void
    {
        $admin = User::create([
            'name' => 'Super', 'email' => 'super@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $target = $this->user('dave@example.test');
        $target->createToken('phone');

        Sanctum::actingAs($admin);

        $this->putJson("/api/users/{$target->id}", ['password' => 'AdminChosen!234'])
            ->assertOk();

        $this->assertSame(0, $target->tokens()->count());
    }

    public function test_an_admin_cannot_set_a_password_below_the_policy(): void
    {
        $admin = User::create([
            'name' => 'Super', 'email' => 'super2@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        Sanctum::actingAs($admin);

        // Six characters used to be enough here, which made POST /users a way
        // around the policy every other path enforces.
        $this->postJson('/api/users', [
            'name' => 'Weak', 'email' => 'weak@example.test',
            'role' => 'viewer', 'password' => 'abc123',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'weak@example.test']);
    }
}
