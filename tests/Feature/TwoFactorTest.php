<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\LoginHistory;
use App\Models\Staff;
use App\Models\TwoFactorRecoveryCode;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Signing in with a code from Google Authenticator after the password.
 *
 * Each request here starts with no remembered guard, as a real one does: the
 * browser is known by its session, the phone app by its token, and a second
 * factor given on one must not count on the other.
 */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'StrongPass!234';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        config(['sanctum.stateful' => ['books.example.test']]);
        // The middle of a half minute, so no test straddles two codes.
        $this->travelTo(now()->startOfMinute()->addSeconds(10));

        $this->user = $this->person('asha@example.test', 'accountant');
    }

    // ── Setting it up ───────────────────────────────────────────────────────

    public function test_setting_up_shows_a_key_and_asks_for_nothing_until_a_code_is_confirmed(): void
    {
        $this->signIn();

        $setup = $this->browser('POST', '/api/auth/2fa/enable')->assertOk()->json();

        $this->assertSame(32, strlen($setup['secret']));
        $this->assertStringStartsWith('otpauth://totp/', $setup['otpauth_url']);
        $this->assertStringContainsString('secret='.$setup['secret'], $setup['otpauth_url']);
        $this->assertStringContainsString('<svg', $setup['qr_code_svg']);

        // Closed the page halfway: they still sign in with the password alone.
        $this->assertFalse($this->user->fresh()->hasTwoFactorEnabled());
        $this->newBrowser();
        $this->signIn()->assertOk();
    }

    /** The name the phone shows. It used to be encoded twice, as "Packrs%20Accounting". */
    public function test_the_phone_shows_the_apps_name_as_written(): void
    {
        config(['app.name' => 'Packrs Accounting']);
        $this->signIn();

        $url = $this->browser('POST', '/api/auth/2fa/enable')->json('otpauth_url');

        $this->assertStringContainsString('Packrs%20Accounting', $url);
        $this->assertStringNotContainsString('%2520', $url);
    }

    public function test_a_wrong_code_does_not_turn_it_on(): void
    {
        $this->signIn();
        $secret = $this->browser('POST', '/api/auth/2fa/enable')->json('secret');

        $this->browser('POST', '/api/auth/2fa/confirm', ['code' => $this->wrongCode($secret)])
            ->assertStatus(422);

        $this->assertFalse($this->user->fresh()->hasTwoFactorEnabled());
    }

    public function test_confirming_turns_it_on_gives_ten_backup_codes_and_keeps_this_browser_signed_in(): void
    {
        $this->signIn();
        [, $codes] = $this->setUpTwoFactor();

        $this->assertCount(10, array_unique($codes));
        $this->browser('GET', '/api/auth/me')->assertOk()->assertJsonPath('two_factor_enabled', true);
        $this->browser('GET', '/api/user/pin')->assertOk();
        $this->browser('GET', '/api/auth/2fa')->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('recovery_codes_left', 10);
    }

    // ── Signing in ──────────────────────────────────────────────────────────

    public function test_the_password_alone_is_answered_with_a_request_for_the_code(): void
    {
        $this->withTwoFactor();

        $this->signIn()->assertStatus(202)->assertExactJson(['two_factor_required' => true]);

        $this->browser('GET', '/api/auth/me')->assertUnauthorized();
        $this->assertSame(0, $this->user->fresh()->failed_login_count);
    }

    public function test_the_right_code_signs_in(): void
    {
        [$secret] = $this->withTwoFactor();

        $this->signIn(['totp_code' => $this->code($secret)])->assertOk()
            ->assertJsonPath('email', $this->user->email)
            ->assertJsonMissingPath('token');

        $this->browser('GET', '/api/user/pin')->assertOk();
        $this->assertDatabaseHas('login_history', [
            'email' => $this->user->email, 'success' => true, 'totp_used' => true, 'reason' => null,
        ]);
    }

    public function test_the_code_may_be_typed_with_the_space_the_app_shows(): void
    {
        [$secret] = $this->withTwoFactor();
        $code = $this->code($secret);

        $this->signIn(['totp_code' => substr($code, 0, 3).' '.substr($code, 3)])->assertOk();
    }

    public function test_a_wrong_code_is_refused_and_counted(): void
    {
        [$secret] = $this->withTwoFactor();

        $this->signIn(['totp_code' => $this->wrongCode($secret)])
            ->assertStatus(422)->assertJsonValidationErrors('totp_code');

        $this->browser('GET', '/api/auth/me')->assertUnauthorized();
        $this->assertSame(1, $this->user->fresh()->failed_login_count);
        $this->assertDatabaseHas('login_history', ['success' => false, 'reason' => 'bad_totp']);
    }

    public function test_a_code_just_past_its_half_minute_still_works_and_an_old_one_does_not(): void
    {
        [$secret] = $this->withTwoFactor();
        $code = $this->code($secret);

        // Slow typing, or a phone whose clock is a little behind.
        $this->travel(30)->seconds();
        $this->signIn(['totp_code' => $code])->assertOk();

        $this->newBrowser();
        $code = $this->code($secret);
        $this->travel(90)->seconds();
        $this->signIn(['totp_code' => $code])->assertStatus(422)->assertJsonValidationErrors('totp_code');
    }

    public function test_a_code_works_once(): void
    {
        [$secret] = $this->withTwoFactor();
        $code = $this->code($secret);

        $this->signIn(['totp_code' => $code])->assertOk();

        $this->newBrowser();
        $this->signIn(['totp_code' => $code])->assertStatus(422);

        $this->travel(30)->seconds();
        $this->signIn(['totp_code' => $this->code($secret)])->assertOk();
    }

    public function test_a_right_code_does_not_make_up_for_a_wrong_password(): void
    {
        [$secret] = $this->withTwoFactor();

        $this->signIn(['totp_code' => $this->code($secret), 'password' => 'WrongPass!234'])
            ->assertStatus(422)->assertJsonValidationErrors('email')->assertJsonMissingValidationErrors('totp_code');
    }

    public function test_five_wrong_codes_lock_the_account_even_for_the_right_one(): void
    {
        [$secret] = $this->withTwoFactor();

        for ($i = 0; $i < 5; $i++) {
            $this->signIn(['totp_code' => $this->wrongCode($secret)])->assertStatus(422);
        }

        $this->assertTrue($this->user->fresh()->isLocked());
        $this->signIn(['totp_code' => $this->code($secret)])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->travel(16)->minutes();
        $this->signIn(['totp_code' => $this->code($secret)])->assertOk();
    }

    public function test_someone_who_never_turned_it_on_signs_in_as_before(): void
    {
        $this->signIn()->assertOk()->assertJsonPath('two_factor_enabled', false);
        $this->browser('GET', '/api/user/pin')->assertOk();
    }

    // ── Backup codes ────────────────────────────────────────────────────────

    public function test_a_backup_code_signs_in_once_and_says_how_many_are_left(): void
    {
        [, $codes] = $this->withTwoFactor();

        $this->signIn(['recovery_code' => $codes[3]])->assertOk()
            ->assertJsonPath('recovery_codes_left', 9);
        $this->browser('GET', '/api/user/pin')->assertOk();
        $this->assertDatabaseHas('login_history', ['success' => true, 'reason' => 'recovery_code']);

        $this->newBrowser();
        $this->signIn(['recovery_code' => $codes[3]])
            ->assertStatus(422)->assertJsonValidationErrors('recovery_code');

        // The other nine are untouched.
        $this->signIn(['recovery_code' => $codes[4]])->assertOk()->assertJsonPath('recovery_codes_left', 8);
    }

    public function test_a_backup_code_may_be_typed_in_capitals_without_its_dash(): void
    {
        [, $codes] = $this->withTwoFactor();

        $this->signIn(['recovery_code' => ' '.strtoupper(str_replace('-', ' ', $codes[0]))])->assertOk();
    }

    public function test_wrong_backup_codes_count_towards_the_lock(): void
    {
        $this->withTwoFactor();

        $this->signIn(['recovery_code' => 'aaaaa-aaaaa'])->assertStatus(422);
        $this->signIn(['recovery_code' => '-----'])->assertStatus(422);

        $this->assertSame(2, $this->user->fresh()->failed_login_count);
    }

    public function test_one_persons_backup_code_does_not_open_anothers_account(): void
    {
        [, $codes] = $this->withTwoFactor();
        $other = $this->person('bikash@example.test');
        $this->withTwoFactor($other);

        $this->signIn(['email' => $other->email, 'recovery_code' => $codes[0]])->assertStatus(422);
    }

    public function test_new_backup_codes_need_the_password_and_end_the_old_ones(): void
    {
        [$secret, $old] = $this->withTwoFactor();
        $this->signIn(['totp_code' => $this->code($secret)]);

        $this->browser('POST', '/api/auth/2fa/recovery-codes/regenerate')->assertStatus(422);
        $this->browser('POST', '/api/auth/2fa/recovery-codes/regenerate', ['password' => 'WrongPass!234'])
            ->assertStatus(403);
        $new = $this->browser('POST', '/api/auth/2fa/recovery-codes/regenerate', ['password' => self::PASSWORD])
            ->assertOk()->json('recovery_codes');

        $this->newBrowser();
        $this->signIn(['recovery_code' => $old[0]])->assertStatus(422);
        $this->signIn(['recovery_code' => $new[0]])->assertOk();
    }

    /** With it on, a code from the phone is not enough to be handed ten more ways in. */
    public function test_confirming_again_does_not_give_out_new_backup_codes(): void
    {
        [$secret] = $this->withTwoFactor();
        $this->signIn(['totp_code' => $this->code($secret)]);

        $this->browser('POST', '/api/auth/2fa/confirm', ['code' => $this->code($secret)])->assertStatus(409);
        $this->browser('POST', '/api/auth/2fa/enable')->assertStatus(409);
    }

    // ── Turning it off ──────────────────────────────────────────────────────

    public function test_turning_it_off_needs_the_password_and_leaves_nothing_behind(): void
    {
        [$secret] = $this->withTwoFactor();
        $this->signIn(['totp_code' => $this->code($secret)]);

        $this->browser('POST', '/api/auth/2fa/disable', ['password' => 'WrongPass!234'])->assertStatus(403);
        $this->assertTrue($this->user->fresh()->hasTwoFactorEnabled());

        $this->browser('POST', '/api/auth/2fa/disable', ['password' => self::PASSWORD])->assertOk();

        $user = $this->user->fresh();
        $this->assertFalse($user->hasTwoFactorEnabled());
        $this->assertNull($user->totp_secret);
        $this->assertSame(0, TwoFactorRecoveryCode::where('user_id', $user->id)->count());

        $this->newBrowser();
        $this->signIn()->assertOk();
    }

    // ── Devices already signed in ───────────────────────────────────────────

    public function test_a_browser_signed_in_before_it_was_turned_on_has_to_sign_in_again(): void
    {
        $this->signIn()->assertOk();
        $this->turnOnElsewhere($this->user);

        // `me` too: it is what the app asks on opening, and an answer there
        // would show a dashboard where every figure is refused.
        foreach (['/api/auth/me', '/api/user/pin', '/api/auth/sessions'] as $path) {
            $this->browser('GET', $path)->assertStatus(423)->assertJsonPath('two_factor_required', true);
        }

        // Nor may it take the lock off with the password it already gave.
        $this->browser('POST', '/api/auth/2fa/disable', ['password' => self::PASSWORD])->assertStatus(423);
        $this->browser('POST', '/api/auth/logout')->assertOk();
    }

    public function test_a_sign_in_from_before_it_was_set_up_afresh_no_longer_counts(): void
    {
        [$secret] = $this->withTwoFactor();
        $this->signIn(['totp_code' => $this->code($secret)])->assertOk();
        $this->browser('GET', '/api/user/pin')->assertOk();

        $this->travel(5)->minutes();
        $this->turnOnElsewhere($this->user);

        $this->browser('GET', '/api/user/pin')->assertStatus(423);
    }

    // ── The phone app ───────────────────────────────────────────────────────

    public function test_the_phone_app_is_asked_for_the_code_and_gets_no_token_without_it(): void
    {
        $this->withTwoFactor();

        $this->phoneSignIn()->assertStatus(202)
            ->assertJsonPath('two_factor_required', true)->assertJsonMissingPath('token');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    /** It answered with an error before: the check read a session, and a token has none. */
    public function test_the_phone_app_works_after_the_code(): void
    {
        [$secret] = $this->withTwoFactor();

        $token = $this->phoneSignIn(['totp_code' => $this->code($secret)])->assertOk()->json('token');

        $this->phone($token, 'GET', '/api/auth/me')->assertOk();
        $this->phone($token, 'GET', '/api/user/pin')->assertOk();
        $this->phone($token, 'GET', '/api/auth/2fa')->assertOk()->assertJsonPath('enabled', true);
    }

    public function test_the_phone_app_takes_a_backup_code_once(): void
    {
        [, $codes] = $this->withTwoFactor();

        $token = $this->phoneSignIn(['recovery_code' => $codes[0]])->assertOk()->json('token');
        $this->phone($token, 'GET', '/api/user/pin')->assertOk();

        $this->phoneSignIn(['recovery_code' => $codes[0]])->assertStatus(422);
    }

    public function test_it_can_be_set_up_from_the_phone_app_which_stays_signed_in(): void
    {
        $token = $this->phoneSignIn()->assertOk()->json('token');

        $secret = $this->phone($token, 'POST', '/api/auth/2fa/enable')->assertOk()->json('secret');
        $this->phone($token, 'POST', '/api/auth/2fa/confirm', ['code' => $this->code($secret)])
            ->assertOk()->assertJsonCount(10, 'recovery_codes');

        $this->phone($token, 'GET', '/api/user/pin')->assertOk();
    }

    public function test_a_phone_signed_in_before_it_was_turned_on_has_to_sign_in_again(): void
    {
        $token = $this->phoneSignIn()->assertOk()->json('token');
        $this->turnOnElsewhere($this->user);

        $this->phone($token, 'GET', '/api/user/pin')->assertStatus(423)
            ->assertJsonPath('two_factor_required', true);
        $this->phone($token, 'POST', '/api/auth/logout')->assertOk();
    }

    // ── Riders ──────────────────────────────────────────────────────────────

    /** Riders sign in from their own list. Nothing about that changes. */
    public function test_a_rider_signs_in_as_before(): void
    {
        $admin = $this->person('owner@example.test', 'super_admin');
        $company = Company::create([
            'name' => 'Rider Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $admin->id,
        ]);
        Staff::create([
            'company_id' => $company->id, 'name' => 'Ravi Rider', 'email' => 'ravi@example.test',
            'phone' => '9812345678', 'position' => 'rider', 'is_active' => true, 'can_login' => true,
            'password' => 'RiderPass!234', 'created_by' => $admin->id,
        ]);

        $token = $this->send('POST', '/api/auth/staff/login', [
            'email' => 'ravi@example.test', 'password' => 'RiderPass!234', 'device_name' => 'Packrs Mobile',
        ])->assertOk()->assertJsonMissingPath('two_factor_required')->json('token');

        $this->phone($token, 'GET', '/api/auth/staff/me')->assertOk();
    }

    // ── A lost phone ────────────────────────────────────────────────────────

    public function test_a_super_admin_can_turn_it_off_for_someone_and_every_device_is_signed_out(): void
    {
        [$secret] = $this->withTwoFactor();
        $token = $this->phoneSignIn(['totp_code' => $this->code($secret)])->json('token');
        DB::table('sessions')->insert([
            'id' => 'their-laptop', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time(),
        ]);

        $this->newBrowser();
        $admin = $this->person('owner@example.test', 'super_admin');
        $this->signIn(['email' => $admin->email])->assertOk();
        $this->browser('POST', "/api/users/{$this->user->id}/two-factor/reset")->assertOk();

        $this->assertFalse($this->user->fresh()->hasTwoFactorEnabled());
        $this->assertDatabaseMissing('sessions', ['id' => 'their-laptop']);
        $this->newBrowser();
        $this->phone($token, 'GET', '/api/auth/me')->assertUnauthorized();
        $this->signIn()->assertOk();

        // And it is on the record who did it.
        $this->assertTrue(Activity::where('subject_id', $this->user->id)
            ->where('causer_id', $admin->id)->exists());
    }

    public function test_nobody_else_can_and_a_super_admin_not_their_own(): void
    {
        $other = $this->person('bikash@example.test');
        $this->withTwoFactor($other);

        $this->signIn()->assertOk();
        $this->browser('POST', "/api/users/{$other->id}/two-factor/reset")->assertStatus(403);
        $this->assertTrue($other->fresh()->hasTwoFactorEnabled());

        $this->newBrowser();
        $admin = $this->person('owner@example.test', 'super_admin');
        $this->signIn(['email' => $admin->email])->assertOk();
        $this->browser('POST', "/api/users/{$admin->id}/two-factor/reset")->assertStatus(400);
    }

    public function test_the_last_super_admin_is_let_back_in_from_the_server(): void
    {
        $this->withTwoFactor();

        $this->artisan('two-factor:reset', ['email' => $this->user->email])
            ->expectsConfirmation("Turn off two-factor for {$this->user->name} ({$this->user->email}) and sign them out everywhere?", 'yes')
            ->assertSuccessful();

        $this->assertFalse($this->user->fresh()->hasTwoFactorEnabled());
        $this->artisan('two-factor:reset', ['email' => 'nobody@example.test'])->assertFailed();
    }

    // ── What is kept ────────────────────────────────────────────────────────

    public function test_the_key_and_the_codes_are_kept_unreadable(): void
    {
        [$secret, $codes] = $this->withTwoFactor();

        $this->assertStringNotContainsString($secret, (string) DB::table('users')->where('id', $this->user->id)->value('totp_secret'));
        $this->assertArrayNotHasKey('totp_secret', $this->user->fresh()->toArray());
        $kept = DB::table('two_factor_recovery_codes')->pluck('code_hash')->implode(' ');
        $this->assertStringNotContainsString($codes[0], $kept);
        $this->assertStringNotContainsString(str_replace('-', '', $codes[0]), $kept);
    }

    /** The audit log copied every fillable field, the key in the clear and the password's hash with it. */
    public function test_the_audit_log_holds_neither_the_key_nor_the_password(): void
    {
        [$secret] = $this->withTwoFactor();
        $this->user->fresh()->update(['password_hash' => Hash::make('Another!Pass1'), 'password_changed_at' => now()->addMinute()]);

        $log = Activity::where('subject_id', $this->user->id)->get();

        $this->assertNotEmpty($log);
        $this->assertStringNotContainsString($secret, $log->toJson());
        $this->assertStringNotContainsString('totp_secret', $log->toJson());
        $this->assertStringNotContainsString('password_hash', $log->toJson());
        $this->assertStringContainsString('totp_enabled_at', $log->toJson());
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function person(string $email, string $role = 'viewer'): User
    {
        return User::create([
            'name' => 'Person',
            'email' => $email,
            'password_hash' => Hash::make(self::PASSWORD),
            'role' => $role,
            'password_changed_at' => now(),
        ]);
    }

    /** One request with nothing carried over but what the client itself would send. */
    private function send(string $method, string $path, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $path, $data, $headers);
    }

    private function browser(string $method, string $path, array $data = []): TestResponse
    {
        return $this->send($method, $path, $data, ['Referer' => 'https://books.example.test/']);
    }

    private function phone(string $token, string $method, string $path, array $data = []): TestResponse
    {
        $this->flushSession();

        return $this->send($method, $path, $data, ['Authorization' => "Bearer {$token}"]);
    }

    private function newBrowser(): void
    {
        $this->flushSession();
    }

    private function signIn(array $with = []): TestResponse
    {
        return $this->browser('POST', '/api/auth/login', $with + [
            'email' => $this->user->email, 'password' => self::PASSWORD,
        ]);
    }

    private function phoneSignIn(array $with = []): TestResponse
    {
        $this->flushSession();

        return $this->send('POST', '/api/auth/login', $with + [
            'email' => $this->user->email, 'password' => self::PASSWORD, 'device_name' => 'Packrs Mobile',
        ]);
    }

    /** @return array{0: string, 1: list<string>} the key and the backup codes */
    private function setUpTwoFactor(): array
    {
        $secret = $this->browser('POST', '/api/auth/2fa/enable')->assertOk()->json('secret');
        $codes = $this->browser('POST', '/api/auth/2fa/confirm', ['code' => $this->code($secret)])
            ->assertOk()->json('recovery_codes');

        return [$secret, $codes];
    }

    /** Set up through the screens, then signed out. */
    private function withTwoFactor(?User $user = null): array
    {
        $this->newBrowser();
        $this->signIn(['email' => ($user ?? $this->user)->email])->assertOk();
        $made = $this->setUpTwoFactor();
        $this->newBrowser();
        LoginHistory::query()->delete();

        return $made;
    }

    /** Turned on from another device, leaving the one under test as it was. */
    private function turnOnElsewhere(User $user): void
    {
        $user->fresh()->forceFill([
            'totp_secret' => (new Google2FA)->generateSecretKey(32),
            'totp_enabled_at' => now(),
        ])->save();
    }

    private function code(string $secret): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30));
    }

    /** A code that is none of the three the server would take. */
    private function wrongCode(string $secret): string
    {
        $step = intdiv(now()->getTimestamp(), 30);
        $good = array_map(fn ($s) => (new Google2FA)->oathTotp($secret, $s), [$step - 1, $step, $step + 1]);

        for ($n = 0; ; $n++) {
            $code = str_pad((string) $n, 6, '0', STR_PAD_LEFT);
            if (! in_array($code, $good, true)) {
                return $code;
            }
        }
    }
}
