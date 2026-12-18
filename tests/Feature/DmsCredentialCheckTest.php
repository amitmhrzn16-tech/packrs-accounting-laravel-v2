<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\DmsCredentialCheck;
use App\Services\Dms\DmsCredentials;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * What can be said about a DMS sign-in with nothing sent.
 *
 * The rejection message already names the credential and what is wrong with
 * its shape — but only after a sync has failed, which needs the panel to be
 * reachable and to answer. When it is not, the one thing nobody can find out
 * is the one thing that never needed the network: whose login this is, and
 * whether it could ever have worked.
 *
 * So this is computed from stored configuration and arrives with the page.
 * It reports only what is certain from here. Whether a password is right is
 * the panel's to say, and its answer is quoted where it belongs.
 */
class DmsCredentialCheckTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private DmsSyncConfig $config;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'dms-preflight@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'dms_sync'],
            ['enabled' => true],
        );

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'ops@packrscourier.com.np',
            'dms_password' => 's3cret',
            'branch_id' => '1',
            'sync_enabled' => true,
        ]);
    }

    private function check(): array
    {
        return DmsCredentialCheck::for($this->config->fresh());
    }

    private function vendorAccount(array $attributes = []): DmsVendorAccount
    {
        return DmsVendorAccount::create(array_merge([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'naari',
            'vendor_name' => 'Naari Nepal',
            'username' => 'naari@example.test',
            'password' => 'naari-pass',
            'is_active' => true,
        ], $attributes));
    }

    // ── Whose login ─────────────────────────────────────────────────────────

    public function test_a_healthy_connection_reports_nothing_wrong(): void
    {
        $check = $this->check();

        $this->assertSame([], $check['problems']);
        $this->assertSame([], $check['notes']);
        $this->assertTrue($check['has_password']);
        $this->assertStringContainsString("connection's own", $check['source']);
    }

    /**
     * Under vendor_key a connection with no sign-in of its own borrows
     * whichever active vendor account has one — a row nobody chose for this
     * and has no reason to suspect. Named before it is used, not after it
     * fails.
     */
    public function test_a_borrowed_vendor_login_is_named(): void
    {
        $this->config->update([
            'dms_username' => null,
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
        ]);
        $this->vendorAccount(['vendor_name' => 'Zebra Shop', 'dms_vendor_ref' => 'zebra']);
        $this->vendorAccount([
            'vendor_name' => 'Amorelle', 'dms_vendor_ref' => 'amorelle',
            'username' => 'amorelle@example.test',
        ]);

        $check = $this->check();

        // Ordered by name, so Amorelle is the one it will sign in with.
        $this->assertStringContainsString('Amorelle', $check['source']);
        $this->assertSame('amorelle@example.test', $check['identifier']);
        $this->assertSame([], $check['problems']);
    }

    /** One rule for whose login it is, shared with the client that signs in. */
    public function test_the_page_and_the_sync_agree_on_whose_login(): void
    {
        $this->config->update([
            'dms_username' => null,
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
        ]);
        $vendor = $this->vendorAccount();

        $this->assertSame(
            $vendor->id,
            DmsCredentials::fallbackVendor($this->config->fresh())?->id,
        );
        $this->assertSame($vendor->id, $this->check()['vendor_account_id']);
    }

    // ── What is certainly wrong ─────────────────────────────────────────────

    public function test_nothing_to_sign_in_with_is_a_problem(): void
    {
        $this->config->update([
            'dms_username' => null,
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
        ]);

        $check = $this->check();

        $this->assertNull($check['identifier']);
        $this->assertStringContainsString('No sign-in is configured', $check['problems'][0]);
    }

    /** A key cannot sign into a form, and the panel has no JSON API. */
    public function test_an_api_key_without_a_username_says_what_is_wrong(): void
    {
        $this->config->update(['dms_username' => null, 'dms_api_key' => 'abc123']);

        $this->assertStringContainsString('API key but no username', $this->check()['problems'][0]);
    }

    public function test_a_missing_password_is_a_problem(): void
    {
        $this->config->update(['dms_password' => null]);

        $check = $this->check();

        $this->assertFalse($check['has_password']);
        $this->assertStringContainsString('No password is saved', $check['problems'][0]);
    }

    /**
     * Whitespace the panel answers exactly as it answers a wrong password.
     * Certain, because it is a fact about the stored value rather than a guess
     * about the panel's.
     */
    public function test_whitespace_around_the_password_is_a_problem(): void
    {
        $this->config->update(['dms_password' => "s3cret\n"]);

        $this->assertStringContainsString(
            'begins or ends with a space or a line break',
            $this->check()['problems'][0],
        );
    }

    // ── What is only worth looking at ───────────────────────────────────────

    /**
     * A note, not a problem. What the sign-in field accepts is the panel's to
     * say — and it says it on its own login form, which is where the rejection
     * message quotes it from. All that can honestly be said without asking is
     * the shape of what is stored.
     */
    public function test_an_identifier_that_is_neither_shape_is_a_note(): void
    {
        $this->config->update(['dms_username' => 'packrs']);

        $check = $this->check();

        $this->assertSame([], $check['problems']);
        $this->assertStringContainsString('neither an e-mail address nor', $check['notes'][0]);
    }

    public function test_an_email_draws_no_note(): void
    {
        $this->assertSame([], $this->check()['notes']);
    }

    public function test_a_mobile_number_draws_no_note(): void
    {
        $this->config->update(['dms_username' => '+977 9801234567']);

        $this->assertSame([], $this->check()['notes']);
    }

    /** Trimmed before sending, so it is a tidiness note and not a cause. */
    public function test_whitespace_around_the_identifier_is_only_a_note(): void
    {
        $this->config->update(['dms_username' => ' ops@packrscourier.com.np ']);

        $check = $this->check();

        $this->assertSame([], $check['problems']);
        $this->assertStringContainsString('trimmed before it is sent', $check['notes'][0]);
    }

    // ── On the page ─────────────────────────────────────────────────────────

    /** It arrives with the page, so no sync has to be attempted to see it. */
    public function test_the_config_endpoint_serves_the_check(): void
    {
        $this->config->update(['dms_password' => "s3cret\n"]);

        $body = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/config")
            ->assertOk()
            ->json();

        $this->assertStringContainsString(
            'begins or ends with a space',
            $body['credential']['problems'][0],
        );
        $this->assertSame('ops@packrscourier.com.np', $body['credential']['identifier']);
    }

    /** And never the password itself, by any route. */
    public function test_the_check_never_carries_the_password(): void
    {
        $body = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/config")
            ->assertOk()
            ->json();

        $this->assertArrayNotHasKey('password', $body['credential']);
        $this->assertStringNotContainsString('s3cret', json_encode($body['credential']));
    }
}
