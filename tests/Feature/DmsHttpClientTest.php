<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\User;
use App\Services\Dms\HttpDmsClient;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * HttpDmsClient talks to a system with no published spec, so its job is to be
 * forgiving: configurable paths, token OR session cookie, wrapped or bare
 * response bodies, and varied field names. These pin that tolerance.
 */
class DmsHttpClientTest extends TestCase
{
    use RefreshDatabase;

    private DmsSyncConfig $config;

    private string $date = '2026-07-27';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'dms-http@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $company = Company::create([
            'name' => 'DMS Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $admin->id,
        ]);

        $this->config = DmsSyncConfig::create([
            'company_id' => $company->id,
            'dms_base_url' => 'https://dms.example.test',
            // Stated explicitly: the shared defaults now point at the live DMS's
            // CodeIgniter admin panel, which ScrapingDmsClient drives. This
            // client is the JSON-API driver, so it carries API-shaped paths.
            'dms_login_path' => '/api/login',
            'dms_fetch_path' => '/api/deliveries',
            'dms_username' => 'packrs',
            'dms_password' => 's3cret',
            'branch_id' => '1',
            'branch_name' => 'Head Office',
            'sync_enabled' => true,
        ]);
    }

    /**
     * A vendor shop's own portal has exactly one vendor — itself — so its
     * operator types their DMS user id and password on the DMS Sync settings
     * page. Under vendor_key the per-vendor row wins, but when it carries no
     * credential the config's own login must still be used.
     */
    public function test_vendor_key_mode_falls_back_to_the_configs_own_login(): void
    {
        $this->config->update([
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'dms_username' => 'abc-shop',
            'dms_password' => 'shop-pass',
            'dms_packages_path' => '/api/packages',
        ]);

        // The vendor row exists for scoping, but holds no credential of its own.
        $account = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'ABC Company',
        ]);

        Http::fake([
            'dms.example.test/api/login' => Http::response(['token' => 'tok'], 200),
            'dms.example.test/api/packages*' => Http::response(['data' => []], 200),
        ]);

        app(HttpDmsClient::class)->fetchPackages($this->config->fresh(), $this->date, $this->date, $account);

        Http::assertSent(fn ($r) => $r->url() === 'https://dms.example.test/api/login'
            && $r['username'] === 'abc-shop'
            && $r['password'] === 'shop-pass');
    }

    /** A credential on the vendor row still wins over the config's. */
    public function test_a_vendor_rows_own_credential_takes_precedence(): void
    {
        $this->config->update([
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
            'dms_username' => 'master',
            'dms_password' => 'master-pass',
            'dms_packages_path' => '/api/packages',
        ]);

        $account = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'ABC Company',
            'username' => 'vendor-own',
            'password' => 'vendor-pass',
        ]);

        Http::fake([
            'dms.example.test/api/login' => Http::response(['token' => 'tok'], 200),
            'dms.example.test/api/packages*' => Http::response(['data' => []], 200),
        ]);

        app(HttpDmsClient::class)->fetchPackages($this->config->fresh(), $this->date, $this->date, $account);

        Http::assertSent(fn ($r) => $r->url() === 'https://dms.example.test/api/login'
            && $r['username'] === 'vendor-own');
    }

    public function test_password_is_encrypted_at_rest(): void
    {
        $this->assertNotSame('s3cret', $this->config->getRawOriginal('dms_password'));
        $this->assertSame('s3cret', $this->config->fresh()->dms_password);
    }

    public function test_logs_in_and_maps_deliveries(): void
    {
        Http::fake([
            'dms.example.test/api/login' => Http::response(['token' => 'tok-1'], 200),
            'dms.example.test/api/deliveries*' => Http::response([
                'data' => [
                    [
                        'client_name' => 'Acme', 'client_id' => 'C1',
                        'rider_name' => 'Ram', 'rider_id' => 'R1',
                        'packages' => 3, 'cod_amount' => '1,250.50',
                        'date' => $this->date, 'branch' => 'HO', 'status' => 'delivered',
                    ],
                ],
            ], 200),
        ]);

        $records = app(HttpDmsClient::class)->fetchDeliveries($this->config, $this->date);

        $this->assertCount(1, $records);
        $this->assertSame('Acme', $records[0]->clientName);
        $this->assertSame('Ram', $records[0]->riderName);
        $this->assertSame(3, $records[0]->packages);
        $this->assertSame(1250.50, $records[0]->codAmount);

        // The credential goes to the DMS, and only to the DMS.
        Http::assertSent(fn ($r) => $r->url() === 'https://dms.example.test/api/login'
            && $r['password'] === 's3cret');
    }

    /** Alternate field names and a bare (unwrapped) array body. */
    public function test_alternate_field_names_and_bare_array_are_handled(): void
    {
        Http::fake([
            'dms.example.test/api/login' => Http::response(['access_token' => 'tok'], 200),
            'dms.example.test/api/deliveries*' => Http::response([
                ['customer' => 'Beta Ltd', 'courier' => 'Shyam', 'parcel_count' => 2, 'cod' => 800],
            ], 200),
        ]);

        $records = app(HttpDmsClient::class)->fetchDeliveries($this->config, $this->date);

        $this->assertSame('Beta Ltd', $records[0]->clientName);
        $this->assertSame('Shyam', $records[0]->riderName);
        $this->assertSame(2, $records[0]->packages);
        $this->assertSame(800.0, $records[0]->codAmount);
        // Date falls back to the requested one when the row omits it.
        $this->assertSame($this->date, $records[0]->date);
    }

    /** A DMS that authenticates by session cookie returns no token — not an error. */
    public function test_cookie_session_login_without_a_token_still_fetches(): void
    {
        Http::fake([
            'dms.example.test/api/login' => Http::response(['ok' => true], 200),
            'dms.example.test/api/deliveries*' => Http::response(['deliveries' => [
                ['client' => 'Gamma', 'rider' => 'Hari', 'packages' => 1, 'amount' => 100],
            ]], 200),
        ]);

        $records = app(HttpDmsClient::class)->fetchDeliveries($this->config, $this->date);

        $this->assertCount(1, $records);
        $this->assertSame('Gamma', $records[0]->clientName);
    }

    public function test_custom_paths_are_used(): void
    {
        $this->config->update([
            'dms_login_path' => '/auth/signin',
            'dms_fetch_path' => '/reports/daily',
        ]);

        Http::fake([
            'dms.example.test/auth/signin' => Http::response(['token' => 't'], 200),
            'dms.example.test/reports/daily*' => Http::response([], 200),
        ]);

        app(HttpDmsClient::class)->fetchDeliveries($this->config->fresh(), $this->date);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/auth/signin'));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/reports/daily'));
    }

    public function test_failed_login_raises_a_useful_error(): void
    {
        Http::fake(['dms.example.test/api/login' => Http::response(['e' => 'nope'], 401)]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/login failed: HTTP 401/i');

        app(HttpDmsClient::class)->fetchDeliveries($this->config, $this->date);
    }

    /**
     * The credential used to be stored in plain text AND returned by
     * GET /dms-sync/config to anyone with dms_sync,view.
     */
    public function test_config_endpoint_never_returns_the_password(): void
    {
        $user = User::where('email', 'dms-http@example.test')->firstOrFail();
        Sanctum::actingAs($user);

        app()->instance('currentCompany', $this->config->company);
        setPermissionsTeamId($this->config->company_id);

        $res = $this->getJson("/api/companies/{$this->config->company_id}/dms-sync/config");
        $res->assertOk();

        $this->assertArrayNotHasKey('dms_password', $res->json());
        $this->assertTrue($res->json('has_password'));
        $this->assertStringNotContainsString('s3cret', $res->getContent());
    }

    /** A legacy plaintext row must stay readable rather than throwing. */
    public function test_legacy_plaintext_password_is_still_readable(): void
    {
        DB::table('dms_sync_configs')
            ->where('id', $this->config->id)
            ->update(['dms_password' => 'legacy-plaintext']);

        $this->assertSame('legacy-plaintext', $this->config->fresh()->dms_password);

        // Saving re-encrypts it.
        $this->config->fresh()->update(['dms_password' => 'rotated']);
        $reloaded = $this->config->fresh();
        $this->assertNotSame('rotated', $reloaded->getRawOriginal('dms_password'));
        $this->assertSame('rotated', $reloaded->dms_password);
    }

    public function test_failed_fetch_raises_a_useful_error(): void
    {
        Http::fake([
            'dms.example.test/api/login' => Http::response(['token' => 't'], 200),
            'dms.example.test/api/deliveries*' => Http::response('nope', 404),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/deliveries request failed: HTTP 404/i');

        app(HttpDmsClient::class)->fetchDeliveries($this->config, $this->date);
    }

    /**
     * A 404 has to say which URL returned it.
     *
     * "DMS login failed: HTTP 404. Check the base URL, login path and
     * credentials." names three things to check and none of them is the answer.
     * The one fact that identifies the fault — the address actually requested —
     * was the one thing left out, so a wrong path, a wrong base and the wrong
     * kind of client all produced the same sentence.
     */
    public function test_a_failing_request_names_the_url_it_asked_for(): void
    {
        Http::fake([
            '*' => Http::response('nope', 404),
        ]);

        $this->config->update(['dms_login_path' => '/api/login']);

        try {
            app(HttpDmsClient::class)->fetchDeliveries($this->config->fresh(), '2026-08-14');
            $this->fail('Expected the 404 to be reported.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('404', $e->getMessage());
            $this->assertStringContainsString('/api/login', $e->getMessage());
        }
    }
}
