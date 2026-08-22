<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\User;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\DmsProviders;
use App\Services\Dms\HttpDmsClient;
use App\Services\Dms\ScrapingDmsClient;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Wiring a company to a named delivery system.
 *
 * Configuring a DMS by hand means knowing four paths, an auth mode and which
 * credential the far end wants — none of which an accountant setting up a new
 * company has any way to know. A provider is that knowledge written down once,
 * and these pin what it fills in and what it must not overwrite.
 */
class DmsProviderIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'dms-provider@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Provider Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
    }

    public function test_the_catalogue_offers_the_tms_and_a_custom_option(): void
    {
        $keys = collect(DmsProviders::all())->keys();

        $this->assertContains(DmsProviders::PACKRS_TMS, $keys->all());
        // The escape hatch has to stay: an install pointed at something not
        // listed must still be configurable by hand.
        $this->assertContains(DmsProviders::CUSTOM, $keys->all());
    }

    public function test_choosing_the_tms_fills_in_its_paths(): void
    {
        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$this->company->id}/dms-sync/config", [
                'provider' => DmsProviders::PACKRS_TMS,
                'dms_base_url' => 'https://tms.example.test/api/v1',
                'dms_api_key' => 'a-connection-token',
                'branch_id' => '1',
                'sync_enabled' => true,
            ])
            ->assertOk();

        $config = DmsSyncConfig::where('company_id', $this->company->id)->firstOrFail();

        // The whole point: the operator supplied a host and a token, and the
        // four things they could not have known are already correct.
        $this->assertSame('/accounting/feed/vendors', $config->vendorsPath());
        $this->assertSame('/accounting/feed/deliveries', $config->fetchPath());
        $this->assertSame('/accounting/feed/packages', $config->packagesPath());
        $this->assertSame(DmsSyncConfig::AUTH_MASTER, $config->authMode());
    }

    public function test_a_path_typed_by_hand_is_not_overwritten(): void
    {
        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$this->company->id}/dms-sync/config", [
                'provider' => DmsProviders::PACKRS_TMS,
                'dms_base_url' => 'https://tms.example.test/api/v1',
                'dms_api_key' => 'a-connection-token',
                // An install behind a proxy, or a TMS on a non-standard mount.
                'dms_vendors_path' => '/custom/vendors',
                'branch_id' => '1',
                'sync_enabled' => true,
            ])
            ->assertOk();

        $config = DmsSyncConfig::where('company_id', $this->company->id)->firstOrFail();

        // A deliberate override must survive. A form that argues with the
        // person using it gets worked around instead.
        $this->assertSame('/custom/vendors', $config->vendorsPath());
        $this->assertSame('/accounting/feed/deliveries', $config->fetchPath());
    }

    public function test_a_custom_provider_is_left_entirely_alone(): void
    {
        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$this->company->id}/dms-sync/config", [
                'provider' => DmsProviders::CUSTOM,
                'dms_base_url' => 'https://legacy.example.test',
                'dms_username' => 'packrs',
                'dms_password' => 's3cret',
                'dms_vendors_path' => '/dmsadmin/vendor/lists',
                'branch_id' => '1',
                'sync_enabled' => true,
            ])
            ->assertOk();

        $config = DmsSyncConfig::where('company_id', $this->company->id)->firstOrFail();

        $this->assertSame(DmsProviders::CUSTOM, $config->provider());
        $this->assertSame('/dmsadmin/vendor/lists', $config->vendorsPath());
    }

    public function test_the_tms_is_read_with_the_json_client_whatever_the_env_default_is(): void
    {
        // The install default scrapes a legacy portal's HTML.
        config()->set('services.dms.client', 'scraping');

        $tms = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'provider' => DmsProviders::PACKRS_TMS,
            'dms_base_url' => 'https://tms.example.test/api/v1',
            'dms_api_key' => 'a-connection-token',
            'branch_id' => '1',
            'sync_enabled' => true,
        ]);

        $factory = app(DmsClientFactory::class);

        // One env var cannot serve a company scraping a legacy portal and a
        // company talking to a JSON API. The provider decides.
        $this->assertInstanceOf(HttpDmsClient::class, $factory->for($tms));
    }

    public function test_a_custom_company_still_gets_the_env_default(): void
    {
        config()->set('services.dms.client', 'scraping');

        $legacy = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'provider' => DmsProviders::CUSTOM,
            'dms_base_url' => 'https://legacy.example.test',
            'dms_username' => 'packrs',
            'dms_password' => 's3cret',
            'branch_id' => '1',
            'sync_enabled' => true,
        ]);

        // Every existing install must keep behaving exactly as it does now.
        $this->assertInstanceOf(ScrapingDmsClient::class, app(DmsClientFactory::class)->for($legacy));
    }

    public function test_the_connection_test_checks_the_endpoints_the_accounts_depend_on(): void
    {
        config()->set('services.dms.client', 'http');

        DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'provider' => DmsProviders::PACKRS_TMS,
            'dms_base_url' => 'https://tms.example.test/api/v1',
            'dms_api_key' => 'a-connection-token',
            'dms_vendors_path' => '/accounting/feed/vendors',
            'dms_fetch_path' => '/accounting/feed/deliveries',
            'dms_packages_path' => '/accounting/feed/packages',
            'branch_id' => '1',
            'sync_enabled' => true,
        ]);

        Http::fake([
            '*/accounting/feed/vendors*' => Http::response(['data' => [
                ['vendor_id' => '1', 'vendor_name' => 'Himalayan Handicrafts', 'status' => 'active'],
            ]]),
            '*/accounting/feed/packages*' => Http::response(['data' => []]),
            // The financial position is unreachable — a wrong path, or a token
            // without access.
            '*/accounting/feed/financials*' => Http::response(['message' => 'Not Found'], 404),
            '*/accounting/feed/merchant-balances*' => Http::response(['data' => []]),
        ]);

        $response = $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->company->id}/dms-sync/test-connection")
            ->assertOk();

        $checks = collect($response->json('extra_checks'));

        // A link that lists vendors but cannot read the financial position is
        // not a working link for an accounts department. Reported per
        // endpoint, because "connection failed" would send whoever is
        // configuring it back to the credentials, which are fine.
        $this->assertSame(1, $response->json('vendors_found'));
        $this->assertFalse($checks->firstWhere('path', '/accounting/feed/financials')['ok']);
        $this->assertTrue($checks->firstWhere('path', '/accounting/feed/merchant-balances')['ok']);
    }
}
