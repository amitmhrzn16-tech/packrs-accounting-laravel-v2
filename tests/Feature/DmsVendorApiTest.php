<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\DmsVendorLedgerEntry;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Dms\DmsClient;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\DmsPackageRecord;
use App\Services\Dms\DmsVendorClient;
use App\Services\Dms\DmsVendorRecord;
use App\Services\Dms\HttpDmsClient;
use App\Services\Dms\ScrapingDmsClient;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The read API over stored DMS data: packages, per-vendor totals and a vendor
 * COD statement. None of these routes may touch the DMS host — a slow or dead
 * DMS must not be able to hang a page.
 */
class DmsVendorApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private DmsSyncConfig $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'dms-api@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'DMS API Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master',
            'dms_password' => 'secret',
            'branch_id' => '1',
            'sync_enabled' => true,
        ]);

        Sanctum::actingAs($this->admin);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
    }

    private function url(string $path): string
    {
        return "/api/companies/{$this->company->id}/dms-sync/{$path}";
    }

    private function storePackage(array $attributes = []): DmsPackage
    {
        return DmsPackage::create(array_merge([
            'company_id' => $this->company->id,
            'package_number' => 'PKG-1',
            'vendor_name' => 'Girliyapa',
            'customer_name' => 'Sita Rai',
            'customer_phone' => '9800000000',
            'cod_amount' => 1000,
            'rider_name' => 'Ram Bahadur',
            'status' => 'Delivered',
            'delivery_date' => '2026-08-14',
        ], $attributes));
    }

    public function test_packages_are_listed_and_filtered(): void
    {
        $this->storePackage(['package_number' => 'PKG-1', 'vendor_name' => 'Girliyapa']);
        $this->storePackage(['package_number' => 'PKG-2', 'vendor_name' => 'Amit Store']);

        $this->getJson($this->url('packages'))->assertOk()->assertJsonCount(2, 'data');

        $filtered = $this->getJson($this->url('packages').'?vendor=Girliyapa')->assertOk();
        $this->assertSame(1, $filtered->json('total'));
        $this->assertSame('PKG-1', $filtered->json('data.0.package_number'));
    }

    public function test_packages_are_searchable_by_number_and_customer(): void
    {
        $this->storePackage(['package_number' => 'PKG-1043', 'customer_name' => 'Sita Rai']);
        $this->storePackage(['package_number' => 'PKG-2000', 'customer_name' => 'Hari Thapa']);

        $byNumber = $this->getJson($this->url('packages').'?search=1043')->assertOk();
        $this->assertSame(1, $byNumber->json('total'));

        $byCustomer = $this->getJson($this->url('packages').'?search=Hari')->assertOk();
        $this->assertSame('PKG-2000', $byCustomer->json('data.0.package_number'));
    }

    public function test_undelivered_packages_can_be_excluded(): void
    {
        $this->storePackage(['package_number' => 'PKG-1']);
        $this->storePackage(['package_number' => 'PKG-2', 'delivery_date' => null, 'status' => 'In Transit']);

        $all = $this->getJson($this->url('packages'))->assertOk();
        $this->assertSame(2, $all->json('total'));

        $delivered = $this->getJson($this->url('packages').'?delivered_only=1')->assertOk();
        $this->assertSame(1, $delivered->json('total'));
    }

    public function test_a_single_package_is_fetched_by_its_number(): void
    {
        $this->storePackage(['package_number' => 'PKG-1043']);

        $this->getJson($this->url('packages/PKG-1043'))
            ->assertOk()
            ->assertJsonPath('package_number', 'PKG-1043')
            ->assertJsonPath('customer_name', 'Sita Rai');

        $this->getJson($this->url('packages/NOPE'))->assertNotFound();
    }

    public function test_vendor_summary_includes_unmapped_vendors(): void
    {
        DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
        ]);

        $this->storePackage(['package_number' => 'PKG-1', 'vendor_name' => 'Girliyapa', 'cod_amount' => 1000]);
        // No account row for this one — the DMS knows it, we haven't mapped it.
        $this->storePackage(['package_number' => 'PKG-2', 'vendor_name' => 'Amit Store', 'cod_amount' => 700]);

        $res = $this->getJson($this->url('vendors'))->assertOk();

        $rows = collect($res->json('data'))->keyBy('vendor_name');
        $this->assertCount(2, $rows);
        // Cast: a whole-number total serialises as a JSON int, not a float.
        $this->assertSame(1000.0, (float) $rows['Girliyapa']['cod_total']);
        // Present, and visibly unmapped, rather than silently dropped.
        $this->assertSame(700.0, (float) $rows['Amit Store']['cod_total']);
        $this->assertNull($rows['Amit Store']['id']);
    }

    public function test_statement_reports_opening_and_closing_balances(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
        ]);

        foreach ([
            ['2026-08-10', 'cod_collected', 500],
            ['2026-08-14', 'cod_collected', 1000],
            ['2026-08-14', 'commission', -50],
            ['2026-08-15', 'cashout', -800],
        ] as [$date, $type, $amount]) {
            DmsVendorLedgerEntry::create([
                'company_id' => $this->company->id,
                'dms_vendor_account_id' => $account->id,
                'vendor_name' => 'Girliyapa',
                'date' => $date,
                'entry_type' => $type,
                'amount' => $amount,
                'source' => 'test',
                'dedupe_key' => "test:{$date}:{$type}",
            ]);
        }

        $res = $this->getJson($this->url("vendors/{$account->id}/statement").'?from=2026-08-14')
            ->assertOk();

        // The 500 before the window is the opening balance, not a line.
        $this->assertSame(500.0, (float) $res->json('opening_balance'));
        $this->assertCount(3, $res->json('entries'));
        $this->assertSame(650.0, (float) $res->json('closing_balance'));
        // Running balance accumulates in date order.
        $this->assertSame(1500.0, (float) $res->json('entries.0.balance'));
        $this->assertSame(1450.0, (float) $res->json('entries.1.balance'));
    }

    public function test_vendor_mapping_can_be_updated_but_not_its_dms_identity(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
        ]);

        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Girliyapa Pvt Ltd',
            'created_by' => $this->admin->id,
        ]);

        $this->putJson($this->url("vendors/{$account->id}"), [
            'vendor_id' => $vendor->id,
            'commission_rate' => 0.025,
            'cashout_vendor_name' => 'Girliyapa',
        ])->assertOk();

        $account->refresh();
        $this->assertSame($vendor->id, $account->vendor_id);
        $this->assertSame('0.0250', $account->commission_rate);
        // The DMS owns these, so the request can't move them.
        $this->assertSame('V-1', $account->dms_vendor_ref);
        $this->assertSame('Girliyapa', $account->vendor_name);
    }

    public function test_a_vendor_from_another_company_cannot_be_reached(): void
    {
        $other = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        $otherConfig = DmsSyncConfig::create([
            'company_id' => $other->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'x', 'dms_password' => 'y',
            'branch_id' => '1', 'sync_enabled' => true,
        ]);

        $foreign = DmsVendorAccount::create([
            'company_id' => $other->id,
            'config_id' => $otherConfig->id,
            'dms_vendor_ref' => 'V-9',
            'vendor_name' => 'Someone Else',
        ]);

        $this->getJson($this->url("vendors/{$foreign->id}/statement"))->assertNotFound();
        $this->putJson($this->url("vendors/{$foreign->id}"), ['commission_rate' => 0.5])->assertNotFound();
    }

    public function test_an_api_key_can_be_saved_and_replaces_the_login(): void
    {
        // A DMS that issues a static key needs no username/password, so saving
        // a key alone must be accepted.
        $this->putJson($this->url('config'), [
            'dms_base_url' => 'https://dms.example.test',
            'dms_api_key' => 'static-key-abc',
            'branch_id' => '1',
            'sync_enabled' => true,
        ])->assertOk()
            ->assertJsonPath('has_api_key', true)
            ->assertJsonMissingPath('dms_api_key');

        $config = DmsSyncConfig::where('company_id', $this->company->id)->sole();
        $this->assertSame('static-key-abc', $config->dms_api_key);
        // Encrypted at rest, not sitting in the column in the clear.
        $this->assertNotSame('static-key-abc', $config->getRawOriginal('dms_api_key'));
    }

    public function test_a_blank_api_key_keeps_the_saved_one(): void
    {
        $this->config->update(['dms_api_key' => 'static-key-abc']);

        $this->putJson($this->url('config'), [
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master',
            'dms_api_key' => '',
            'branch_id' => '1',
            'sync_enabled' => true,
        ])->assertOk();

        $this->assertSame('static-key-abc', $this->config->fresh()->dms_api_key);
    }

    public function test_test_connection_reports_what_it_can_see(): void
    {
        $this->app->instance(DmsClient::class, new class implements DmsVendorClient
        {
            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return [];
            }

            public function fetchVendors(DmsSyncConfig $config): array
            {
                return [new DmsVendorRecord(ref: 'V-1', name: 'Girliyapa')];
            }

            public function fetchPackages(DmsSyncConfig $config, string $from, string $to, ?DmsVendorAccount $vendor = null): array
            {
                return [new DmsPackageRecord(
                    packageNumber: 'PKG-1',
                    vendorName: 'Girliyapa',
                    codAmount: 1000.0,
                    deliveryDate: '2026-08-14',
                    // An unrecognised key with a real value — exactly what the
                    // report exists to surface.
                    raw: ['package_no' => 'PKG-1', 'weight_kg' => '2.5'],
                )];
            }
        });

        $res = $this->postJson($this->url('test-connection'), ['date' => '2026-08-14'])->assertOk();

        $this->assertTrue($res->json('ok'));
        $this->assertSame(1, $res->json('vendors_found'));
        $this->assertSame(1, $res->json('packages_found'));
        $this->assertSame(1, $res->json('delivered'));
        $this->assertSame(1000.0, (float) $res->json('cod_total'));

        // The diagnostic half: a key we never read is named, and fields we
        // couldn't fill are listed.
        $this->assertArrayHasKey('weight_kg', $res->json('mapping.unmapped_keys'));
        $this->assertContains('customer_name', $res->json('mapping.missing_fields'));
    }

    public function test_test_connection_reports_the_reason_it_failed(): void
    {
        $this->app->instance(DmsClient::class, new class implements DmsVendorClient
        {
            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return [];
            }

            public function fetchVendors(DmsSyncConfig $config): array
            {
                throw new \RuntimeException('DMS login failed: HTTP 401.');
            }

            public function fetchPackages(DmsSyncConfig $config, string $from, string $to, ?DmsVendorAccount $vendor = null): array
            {
                return [];
            }
        });

        $res = $this->postJson($this->url('test-connection'))->assertStatus(422);

        $this->assertFalse($res->json('ok'));
        $this->assertStringContainsString('HTTP 401', $res->json('message'));
        // The paths it actually used, so a wrong one is visible without guessing.
        $this->assertSame('https://dms.example.test', $res->json('checked.base_url'));
        $this->assertSame('username_password', $res->json('checked.credential'));
        // And which client asked. A connection given API paths but read by the
        // scraper fails with a 404 that looks like a wrong path; this is the
        // line that tells the two apart.
        $this->assertNotNull($res->json('checked.driver'));
    }

    /**
     * Which vendor and which window the test asked about has been the open
     * question for several rounds. Naming them settles it rather than leaving
     * "0 packages" to be interpreted.
     */
    public function test_the_test_can_be_pointed_at_one_vendor_and_a_window(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => '490',
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        $seen = [];

        $this->app->instance(DmsClient::class, new class($seen) implements DmsVendorClient
        {
            public function __construct(private array &$seen) {}

            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return [];
            }

            public function fetchVendors(DmsSyncConfig $config): array
            {
                return [];
            }

            public function fetchPackages(DmsSyncConfig $config, string $from, string $to, ?DmsVendorAccount $vendor = null): array
            {
                $this->seen = ['from' => $from, 'to' => $to, 'vendor' => $vendor?->dms_vendor_ref];

                return [];
            }
        });

        $res = $this->postJson($this->url('test-connection'), [
            'date' => '2026-09-04',
            'days' => 7,
            'vendor_account_id' => $account->id,
        ])->assertOk();

        $this->assertSame('2026-08-29', $seen['from']);
        $this->assertSame('2026-09-04', $seen['to']);
        $this->assertSame('490', $seen['vendor']);

        // And the answer says which vendor it was scoped to.
        $this->assertSame('490', $res->json('vendor_scope.dms_vendor_ref'));
        $this->assertSame(7, $res->json('days'));
    }

    /** No window given is a month, not a day. */
    public function test_the_test_looks_back_a_month_by_default(): void
    {
        $this->app->instance(DmsClient::class, new class implements DmsVendorClient
        {
            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return [];
            }

            public function fetchVendors(DmsSyncConfig $config): array
            {
                return [];
            }

            public function fetchPackages(DmsSyncConfig $config, string $from, string $to, ?DmsVendorAccount $vendor = null): array
            {
                return [];
            }
        });

        $this->postJson($this->url('test-connection'), ['date' => '2026-09-04'])
            ->assertOk()
            ->assertJsonPath('days', 30)
            ->assertJsonPath('from_date', '2026-08-06');
    }

    public function test_test_connection_writes_nothing(): void
    {
        $this->app->instance(DmsClient::class, new class implements DmsVendorClient
        {
            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return [];
            }

            public function fetchVendors(DmsSyncConfig $config): array
            {
                return [new DmsVendorRecord(ref: 'V-1', name: 'Girliyapa')];
            }

            public function fetchPackages(DmsSyncConfig $config, string $from, string $to, ?DmsVendorAccount $vendor = null): array
            {
                return [new DmsPackageRecord(
                    packageNumber: 'PKG-1', vendorName: 'Girliyapa',
                    codAmount: 1000.0, deliveryDate: '2026-08-14',
                )];
            }
        });

        $this->postJson($this->url('test-connection'))->assertOk();

        // It is a diagnostic, not a sync — pressing it must never move data.
        $this->assertSame(0, DmsPackage::where('company_id', $this->company->id)->count());
        $this->assertSame(0, DmsVendorLedgerEntry::where('company_id', $this->company->id)->count());
        $this->assertSame(0, DmsVendorAccount::where('company_id', $this->company->id)->count());
    }

    public function test_credentials_are_never_serialised_on_a_vendor_account(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'V-1',
            'vendor_name' => 'Girliyapa',
            'api_key' => 'super-secret-key',
        ]);

        $res = $this->putJson($this->url("vendors/{$account->id}"), ['is_active' => true])->assertOk();

        $this->assertArrayNotHasKey('api_key', $res->json());
        $this->assertStringNotContainsString('super-secret-key', $res->getContent());
    }

    /**
     * How much COD is still out there, in the two states it can be in.
     *
     * A vendor's question is not "show me my parcels", it is "how much of my
     * money has not arrived". Those are two different sums owed at two
     * different points — one the customer has not paid yet, one the courier is
     * holding — and reading them off a paginated parcel list means adding up
     * hundreds of rows by hand.
     */
    public function test_it_reports_cod_still_owed_in_transit_and_collected(): void
    {
        $this->storePackage(['package_number' => 'PKG-A', 'cod_amount' => 1000, 'delivery_date' => '2026-08-14']);
        $this->storePackage(['package_number' => 'PKG-B', 'cod_amount' => 2500, 'delivery_date' => null, 'status' => 'In Transit']);
        $this->storePackage(['package_number' => 'PKG-C', 'cod_amount' => 700, 'delivery_date' => null, 'status' => 'Pending']);
        // Came back: carries no COD however its dates read.
        $this->storePackage(['package_number' => 'PKG-D', 'cod_amount' => 9999, 'delivery_date' => null, 'status' => 'Returned']);

        CodCashout::create([
            'company_id' => $this->company->id, 'vendor_name' => 'Courier',
            'date' => '2026-08-15', 'collection_amount' => 400,
            'total_cod_payment' => 400, 'cashout_amount' => 400,
            'status' => 'completed', 'created_by' => $this->admin->id,
        ]);

        $body = $this->getJson($this->url('cod-position'))->assertOk()->json();

        $this->assertSame(2, $body['in_transit']['parcels'], 'The returned parcel is not in transit.');
        $this->assertEqualsWithDelta(3200, $body['in_transit']['cod'], 0.01);

        $this->assertSame(1, $body['collected']['parcels']);
        $this->assertEqualsWithDelta(1000, $body['collected']['cod'], 0.01);

        // Collected less what the courier has actually handed over.
        $this->assertEqualsWithDelta(400, $body['settled_to_you'], 0.01);
        $this->assertEqualsWithDelta(600, $body['awaiting_settlement'], 0.01);
    }

    /**
     * The connection chooses its own transport.
     *
     * A connection given API paths but no provider we know by name fell through
     * to whatever the environment default was — the scraper — which fetched
     * `/api/login` expecting a login form and got a 404. Two clients with
     * nothing in common, and no way to say which one applies.
     */
    public function test_the_connection_decides_which_client_reads_it(): void
    {
        $config = $this->config;
        $config->update(['dms_login_path' => '/api/login']);

        $factory = app(DmsClientFactory::class);

        $config->update(['driver' => DmsSyncConfig::DRIVER_API]);
        $this->assertInstanceOf(HttpDmsClient::class, $factory->for($config->fresh()));

        $config->update(['driver' => DmsSyncConfig::DRIVER_SCRAPE]);
        $this->assertInstanceOf(ScrapingDmsClient::class, $factory->for($config->fresh()));

        // Unset keeps whatever the install decided before, so no existing
        // connection changes behaviour by being migrated.
        $config->update(['driver' => null]);
        $this->assertInstanceOf(DmsClient::class, $factory->for($config->fresh()));
    }
}
