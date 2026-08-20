<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A vendor's own DMS login, set from Vendors / Clients.
 *
 * Under `vendor_key` auth the DMS itself enforces that a vendor's sync returns
 * only that vendor's parcels — which needs a per-vendor credential. The columns
 * had existed since the package sync landed with nothing able to write them.
 */
class VendorDmsCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private Company $courier;

    private Vendor $vendor;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'creds@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->courier = Company::create([
            'name' => 'Kumari Express', 'profile' => 'logistics',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $this->courier->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );

        $this->vendor = Vendor::create([
            'company_id' => $this->courier->id, 'name' => 'ABC Company',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        DmsSyncConfig::create([
            'company_id' => $this->courier->id,
            'dms_base_url' => 'https://dms.example',
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
        ]);
    }

    private function save(array $payload)
    {
        return $this->actingAs($this->admin)->putJson(
            "/api/companies/{$this->courier->id}/vendors/{$this->vendor->id}/dms-credentials",
            $payload,
        );
    }

    public function test_it_creates_the_vendors_dms_account_on_first_save(): void
    {
        $this->save(['username' => 'abc-shop', 'password' => 's3cret'])
            ->assertOk()
            ->assertJsonPath('dms_username', 'abc-shop')
            ->assertJsonPath('dms_credentials_set', true);

        $account = DmsVendorAccount::sole();

        $this->assertSame($this->vendor->id, $account->vendor_id);
        $this->assertSame('abc-shop', $account->username);
        $this->assertSame('s3cret', $account->password);
        // The DMS has no ref for this vendor until a discovery run; the name is
        // the only handle we have.
        $this->assertSame('ABC Company', $account->dms_vendor_ref);
    }

    /**
     * The form cannot prefill a password it is never allowed to read back, so
     * blank has to mean "leave it alone". Treating it as a deletion would have
     * an operator editing the login id silently wipe the password, and the next
     * sync would fail with nothing on screen to explain it.
     */
    public function test_a_blank_password_keeps_the_stored_one(): void
    {
        $this->save(['username' => 'abc-shop', 'password' => 's3cret'])->assertOk();
        $this->save(['username' => 'abc-shop-v2', 'password' => '', 'api_key' => ''])->assertOk();

        $account = DmsVendorAccount::sole();

        $this->assertSame('abc-shop-v2', $account->username);
        $this->assertSame('s3cret', $account->password);
    }

    public function test_removal_is_explicit_and_drops_all_three(): void
    {
        $this->save(['username' => 'abc-shop', 'password' => 's3cret', 'api_key' => 'k-1'])->assertOk();

        $this->save(['clear' => true])
            ->assertOk()
            ->assertJsonPath('dms_credentials_set', false);

        $account = DmsVendorAccount::sole();

        // All three together: a key outranks a login in HttpDmsClient, so
        // dropping one and keeping the other quietly changes how the vendor
        // authenticates.
        $this->assertNull($account->username);
        $this->assertNull($account->password);
        $this->assertNull($account->api_key);
    }

    public function test_the_secrets_never_come_back_over_the_api(): void
    {
        $this->save(['username' => 'abc-shop', 'password' => 's3cret', 'api_key' => 'k-1'])->assertOk();

        $body = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->courier->id}/vendors")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('abc-shop', $body);
        $this->assertStringNotContainsString('s3cret', $body);
        $this->assertStringNotContainsString('k-1', $body);
    }

    public function test_it_says_when_the_auth_mode_will_ignore_the_credential(): void
    {
        DmsSyncConfig::where('company_id', $this->courier->id)
            ->update(['auth_mode' => DmsSyncConfig::AUTH_MASTER]);

        // Saved either way — refusing would be worse, since an operator may be
        // entering credentials before switching the mode over.
        $note = $this->save(['username' => 'abc-shop', 'password' => 's3cret'])
            ->assertOk()
            ->json('note');

        $this->assertStringContainsString('vendor_key', $note);
    }

    public function test_it_refuses_before_dms_sync_exists(): void
    {
        DmsSyncConfig::where('company_id', $this->courier->id)->delete();

        $this->save(['username' => 'abc-shop'])->assertStatus(422);
    }

    public function test_a_vendor_of_another_company_is_not_reachable(): void
    {
        $other = Company::create([
            'name' => 'Other Co', 'profile' => 'blank',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $theirs = Vendor::create([
            'company_id' => $other->id, 'name' => 'Not Ours',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)->putJson(
            "/api/companies/{$this->courier->id}/vendors/{$theirs->id}/dms-credentials",
            ['username' => 'x'],
        )->assertNotFound();
    }
}
