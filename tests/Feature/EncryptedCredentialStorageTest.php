<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * What happens to a credential between being typed and being used.
 *
 * Two faults met here, and together they turn a storage problem into a wrong
 * password — the one thing an operator cannot tell apart from their own
 * mistake, and so the one they will chase hardest and longest.
 */
class EncryptedCredentialStorageTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'creds@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Kumari Express',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $admin->id,
        ]);
    }

    private function config(array $attributes = []): DmsSyncConfig
    {
        return DmsSyncConfig::create($attributes + [
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.packrscourier.com.np',
            'dms_username' => 'ops@packrscourier.com.np',
            'sync_enabled' => true,
        ]);
    }

    // ── The column ──────────────────────────────────────────────────────────

    /**
     * Encrypting a short string does not produce a short one: Laravel's
     * base64-of-JSON wrapper costs ~200 characters before the ciphertext, so a
     * 32-character password needs 256 — one over varchar(255). Every other
     * secret in the app is already text; this was the last one that wasn't.
     */
    public function test_the_password_column_holds_a_full_ciphertext(): void
    {
        $this->assertSame('text', Schema::getColumnType('dms_sync_configs', 'dms_password'));
    }

    public function test_a_long_password_survives_the_round_trip(): void
    {
        // 40 characters: 256 stored, which the old column could not take.
        $long = str_repeat('Xy9#', 10);

        $config = $this->config(['dms_password' => $long]);

        $this->assertSame($long, $config->fresh()->dms_password);
        $this->assertGreaterThan(
            255,
            strlen(DB::table('dms_sync_configs')->where('id', $config->id)->value('dms_password')),
        );
    }

    // ── The cast ────────────────────────────────────────────────────────────

    public function test_an_ordinary_password_round_trips(): void
    {
        $config = $this->config(['dms_password' => 's3cret-pass']);

        $this->assertSame('s3cret-pass', $config->fresh()->dms_password);
        // And never in the clear at rest.
        $this->assertNotSame(
            's3cret-pass',
            DB::table('dms_sync_configs')->where('id', $config->id)->value('dms_password'),
        );
    }

    /** The reason the tolerant cast exists: rows written before encryption. */
    public function test_legacy_plaintext_is_still_read_as_written(): void
    {
        $config = $this->config();

        DB::table('dms_sync_configs')->where('id', $config->id)
            ->update(['dms_password' => 'written-before-encryption']);

        $this->assertSame('written-before-encryption', $config->fresh()->dms_password);
    }

    /**
     * The fault the tolerance was hiding.
     *
     * A payload that was encrypted and can no longer be opened — APP_KEY
     * rotated, or a ciphertext truncated by its column — was handed back as
     * though the ciphertext were the secret. The DMS scraper then posts it at
     * a login form and reports the panel's "Incorrect e-mail, mobile number,
     * or password", which is indistinguishable from getting it wrong.
     */
    public function test_a_ciphertext_that_cannot_be_opened_is_named_not_handed_on(): void
    {
        $config = $this->config();

        // A real payload from a different key: right shape, wrong MAC.
        $foreign = base64_encode(json_encode([
            'iv' => base64_encode(random_bytes(16)),
            'value' => base64_encode(random_bytes(32)),
            'mac' => hash('sha256', 'not-our-key'),
            'tag' => '',
        ]));

        DB::table('dms_sync_configs')->where('id', $config->id)
            ->update(['dms_password' => $foreign]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot be decrypted');

        $config->fresh()->dms_password;
    }

    /**
     * A payload damaged rather than replaced is the same fault, and must not
     * read as plaintext either.
     *
     * Not something a narrow column can cause today — `strict` mode makes MySQL
     * refuse an over-long write rather than cut it — but the shape check has to
     * recognise a partial wrapper, or it would only ever catch the intact
     * payloads that were never the confusing case.
     */
    public function test_a_partial_ciphertext_is_not_mistaken_for_plaintext(): void
    {
        $config = $this->config(['dms_password' => str_repeat('Xy9#', 10)]);

        $stored = DB::table('dms_sync_configs')->where('id', $config->id)->value('dms_password');

        DB::table('dms_sync_configs')->where('id', $config->id)
            ->update(['dms_password' => substr($stored, 0, 200)]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot be decrypted');

        $config->fresh()->dms_password;
    }

    /** Re-entering the credential replaces it, so a broken row heals. */
    public function test_re_entering_the_credential_repairs_the_row(): void
    {
        $config = $this->config();

        DB::table('dms_sync_configs')->where('id', $config->id)
            ->update(['dms_password' => base64_encode(json_encode([
                'iv' => base64_encode(random_bytes(16)),
                'value' => base64_encode(random_bytes(32)),
                'mac' => hash('sha256', 'not-our-key'),
                'tag' => '',
            ]))]);

        $config->fresh()->forceFill(['dms_password' => 'a-new-password'])->save();

        $this->assertSame('a-new-password', $config->fresh()->dms_password);
    }
}
