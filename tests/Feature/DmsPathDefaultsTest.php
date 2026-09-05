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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Where a DMS connection points when nobody has said.
 *
 * The DMS is a CodeIgniter admin panel. The path columns were introduced
 * defaulting to `/api/login` and `/api/transactions` — guesses at a JSON API it
 * has never had — and although a migration repointed the rows that existed at
 * the time, the column defaults stayed. Every config created afterwards was
 * born holding them again, so the scraper fetched `{base}/api/login` looking
 * for a login form and got a 404 that reads like a wrong base URL.
 *
 * Paths verified against the live panel: `/dmsadmin/login` serves the form with
 * its csrf_test_name; `/dmsadmin/api/login` is a 404.
 */
class DmsPathDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'dms-paths@example.test',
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
            'dms_username' => 'packrs',
            'dms_password' => 's3cret',
            'sync_enabled' => true,
        ]);
    }

    private function repairVendors(): void
    {
        (require base_path(
            'database/migrations/2026_09_01_000004_stop_pointing_vendor_discovery_at_a_route_the_panel_never_had.php'
        ))->up();
    }

    private function repair(): void
    {
        (require base_path(
            'database/migrations/2026_09_01_000003_stop_defaulting_dms_paths_to_an_api_that_does_not_exist.php'
        ))->up();
    }

    public function test_a_new_connection_points_at_the_admin_panel(): void
    {
        $config = $this->config();

        // Nothing written to the columns, so the model's defaults decide — the
        // routes somebody actually observed on the panel.
        $this->assertNull($config->fresh()->dms_login_path);
        $this->assertSame('/dmsadmin/login', $config->loginPath());
        $this->assertSame('/dmsadmin/package/deliveries', $config->fetchPath());
    }

    public function test_a_row_still_holding_the_guessed_api_paths_is_repaired(): void
    {
        $config = $this->config([
            'dms_login_path' => '/api/login',
            'dms_fetch_path' => '/api/transactions',
        ]);

        $this->repair();

        $config->refresh();
        $this->assertNull($config->dms_login_path);
        $this->assertSame('/dmsadmin/login', $config->loginPath());
        $this->assertSame('/dmsadmin/package/deliveries', $config->fetchPath());
    }

    public function test_a_deliberately_customised_path_is_left_alone(): void
    {
        $config = $this->config(['dms_login_path' => '/portal/signin']);

        $this->repair();

        // Same rule the July repoint used: somebody chose this.
        $this->assertSame('/portal/signin', $config->fresh()->dms_login_path);
    }

    /**
     * The other half of the same 404: a base URL that already carries the panel
     * prefix. With the paths corrected it resolves to /dmsadmin/dmsadmin/login,
     * which fails identically one directory deeper.
     */
    public function test_a_base_url_carrying_the_panel_prefix_is_trimmed(): void
    {
        $config = $this->config([
            'dms_base_url' => 'https://dms.packrscourier.com.np/dmsadmin/',
            'dms_login_path' => '/api/login',
        ]);

        $this->repair();

        $config->refresh();
        $this->assertSame('https://dms.packrscourier.com.np', $config->dms_base_url);
        $this->assertSame(
            'https://dms.packrscourier.com.np/dmsadmin/login',
            rtrim($config->dms_base_url, '/').$config->loginPath()
        );
    }

    public function test_a_connection_rooted_inside_the_panel_keeps_its_base(): void
    {
        $config = $this->config([
            'dms_base_url' => 'https://dms.packrscourier.com.np/dmsadmin',
            // Its own path does not repeat the prefix, so the pair already
            // resolves correctly and trimming would break it.
            'dms_login_path' => '/login',
        ]);

        $this->repair();

        $this->assertSame('https://dms.packrscourier.com.np/dmsadmin', $config->fresh()->dms_base_url);
    }

    /**
     * The two transports have nothing in common, so one default cannot serve
     * both: a connection that has said it speaks JSON must not be sent to a
     * CodeIgniter login form.
     */
    public function test_an_api_driver_connection_defaults_to_api_paths(): void
    {
        $config = $this->config(['driver' => DmsSyncConfig::DRIVER_API]);

        $this->assertSame('/api/login', $config->loginPath());
        $this->assertSame('/api/deliveries', $config->fetchPath());
    }

    // ── The packages report ─────────────────────────────────────────────────

    /**
     * `packagesPath()` fell back to the deliveries path, from when the two were
     * the same report. They are not: All Packages carries the filters the sync
     * sends and the parcels still in flight, Deliveries carries neither.
     *
     * The fallback outlived its reason and became a lie the diagnostics
     * repeated — with the column empty it still answered
     * `/dmsadmin/package/deliveries`, so the connection test named a path
     * nobody had set while the fetch read somewhere else.
     */
    public function test_an_unset_packages_path_names_all_packages(): void
    {
        $this->assertSame('/dmsadmin/package', $this->config()->packagesPath());
    }

    /** A stored deliveries path cannot answer the query, so it is not named. */
    public function test_a_packages_path_aimed_at_deliveries_is_declined(): void
    {
        $config = $this->config(['dms_packages_path' => '/dmsadmin/package/deliveries']);

        $this->assertSame('/dmsadmin/package', $config->packagesPath());
    }

    public function test_a_deliberately_chosen_packages_path_is_kept(): void
    {
        $config = $this->config(['dms_packages_path' => '/dmsadmin/parcels']);

        $this->assertSame('/dmsadmin/parcels', $config->packagesPath());
    }

    /** A JSON connection keeps the old fallback; its provider fills it in. */
    public function test_a_json_connection_still_falls_back_to_its_fetch_path(): void
    {
        $config = $this->config([
            'driver' => DmsSyncConfig::DRIVER_API,
            'dms_base_url' => 'https://tms.example.test/api/v1',
        ]);

        $this->assertSame('/api/deliveries', $config->packagesPath());
    }

    // ── The vendor list ─────────────────────────────────────────────────────

    /**
     * `/dmsadmin/vendor/lists` was the same mistake as `/api/login`, one field
     * over. Probed live: it is a hard 404, as are /dmsadmin/vendor,
     * /dmsadmin/vendors and /dmsadmin/merchant/lists, while /dmsadmin/dashboard
     * and /dmsadmin/package/deliveries answer 302 to the login form. The panel
     * publishes no vendor list, so there is nothing honest to default to.
     */
    public function test_a_connection_has_no_vendor_list_until_somebody_names_one(): void
    {
        $this->assertNull($this->config()->vendorsPath());
    }

    public function test_a_vendors_path_somebody_supplied_is_used_as_given(): void
    {
        $config = $this->config(['dms_vendors_path' => 'accounting/feed/vendors']);

        $this->assertSame('/accounting/feed/vendors', $config->vendorsPath());
    }

    public function test_a_row_still_holding_the_dead_vendor_route_is_emptied(): void
    {
        $config = $this->config(['dms_vendors_path' => '/dmsadmin/vendor/lists']);

        $this->repairVendors();

        $this->assertNull($config->fresh()->dms_vendors_path);
        $this->assertNull($config->fresh()->vendorsPath());
    }

    /**
     * The JSON client cannot read an HTML login form, so a panel connection
     * marked `api` only ever produced 404s — and it is the only way vendor
     * discovery reached an endpoint at all, since the scraper requests none.
     */
    public function test_a_panel_connection_marked_as_json_is_read_by_the_scraper(): void
    {
        $config = $this->config(['driver' => DmsSyncConfig::DRIVER_API]);
        $config->dms_login_path = '/dmsadmin/login';

        $this->assertTrue($config->usesAdminPanel());
        $this->assertInstanceOf(
            ScrapingDmsClient::class,
            app(DmsClientFactory::class)->for($config)
        );
    }

    /** Even when the provider promises a JSON feed the host does not serve. */
    public function test_the_provider_does_not_override_where_the_connection_points(): void
    {
        $config = $this->config([
            'provider' => DmsProviders::PACKRS_TMS,
            'dms_login_path' => '/dmsadmin/login',
        ]);

        $this->assertInstanceOf(
            ScrapingDmsClient::class,
            app(DmsClientFactory::class)->for($config)
        );
    }

    /** A connection rooted inside the panel carries the prefix in its base. */
    public function test_the_panel_is_recognised_from_the_base_url_too(): void
    {
        $config = $this->config([
            'dms_base_url' => 'https://dms.packrscourier.com.np/dmsadmin',
            'dms_login_path' => '/login',
            'driver' => DmsSyncConfig::DRIVER_API,
        ]);

        $this->assertTrue($config->usesAdminPanel());
    }

    /** And a real JSON connection is still read as one. */
    public function test_a_json_connection_is_left_on_the_http_client(): void
    {
        $config = $this->config([
            'dms_base_url' => 'https://tms.example.test/api/v1',
            'driver' => DmsSyncConfig::DRIVER_API,
        ]);

        $this->assertFalse($config->usesAdminPanel());
        $this->assertInstanceOf(
            HttpDmsClient::class,
            app(DmsClientFactory::class)->for($config)
        );
    }

    /**
     * The old error told the operator to check a field with no correct value.
     * The new one names the thing that is actually wrong.
     */
    public function test_the_json_client_says_what_to_do_instead_of_inventing_a_route(): void
    {
        $config = $this->config([
            'dms_base_url' => 'https://tms.example.test/api/v1',
            'driver' => DmsSyncConfig::DRIVER_API,
        ]);

        Http::fake();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no vendors path');

        app(HttpDmsClient::class)->fetchVendors($config);

        Http::assertNothingSent();
    }

    public function test_a_panel_connection_marked_as_json_is_repaired(): void
    {
        $config = $this->config(['driver' => DmsSyncConfig::DRIVER_API]);

        $this->repairVendors();

        $this->assertSame(DmsSyncConfig::DRIVER_SCRAPE, $config->fresh()->driver);
    }

    public function test_a_json_connection_keeps_its_driver(): void
    {
        $config = $this->config([
            'dms_base_url' => 'https://tms.example.test/api/v1',
            'dms_login_path' => '/api/login',
            'driver' => DmsSyncConfig::DRIVER_API,
        ]);

        $this->repairVendors();

        $this->assertSame(DmsSyncConfig::DRIVER_API, $config->fresh()->driver);
    }

    public function test_the_column_default_no_longer_reintroduces_the_api_paths(): void
    {
        $this->repair();

        // Straight through the query builder: the model's attribute defaults
        // are not in play, so whatever comes back is the database's own answer.
        $id = (string) Str::uuid();
        DB::table('dms_sync_configs')->insert([
            'id' => $id,
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.packrscourier.com.np',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = DB::table('dms_sync_configs')->where('id', $id)->first();

        $this->assertNull($row->dms_login_path);
        $this->assertNull($row->dms_fetch_path);
    }
}
