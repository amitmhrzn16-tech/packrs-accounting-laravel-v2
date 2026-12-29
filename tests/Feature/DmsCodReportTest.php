<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DmsCodReportVendor;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\DmsCodReportService;
use App\Services\Dms\ScrapingDmsClient;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The DMS panel's COD report.
 *
 * The report page is an empty table that the panel fills in the browser from
 * a JSON link beside it, one line per vendor. The fixtures below copy the
 * shape the live panel serves at /dmsadmin/reports/load-cod-report.
 */
class DmsCodReportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private DmsSyncConfig $config;

    private string $base;

    /** @var list<array<string, mixed>> what the data link lists, all pages */
    private array $lines = [];

    private ?string $dataBody = null;

    private int $dataStatus = 200;

    private bool $panelFaked = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'dms-cod-report@example.test',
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
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'dms_sync'],
            ['enabled' => true],
        );

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.packrscourier.com.np',
            'dms_username' => 'packrs',
            'dms_password' => 's3cret',
            'branch_id' => '1',
            'branch_name' => 'Head Office',
            'sync_enabled' => true,
        ]);
    }

    private function loginPage(): string
    {
        return <<<'HTML'
        <html><body><form action="/dmsadmin/account/userLogin" method="post">
        <input name="username" type="text">
        <input type="password" name="password">
        <input type="hidden" name="csrf_test_name" value="abc123token">
        </form></body></html>
        HTML;
    }

    /** The report page: a vendor list with ids, and an empty table. */
    private function reportPage(): string
    {
        return '<html><body><form><select name="vendor"><option value="">All Vendors</option>'
            .'<option value="160">deda colllection (Chabahil)</option>'
            .'<option value="173">girliyapa (Head Office)</option>'
            .'<option value="490">AMORELLE (Chabahil)</option></select></form>'
            .'<table id="cod-report-table"><thead><tr><th>S.N.</th><th>Vendor Name</th></tr></thead>'
            .'<tbody></tbody></table></body></html>';
    }

    /** @return array<string, mixed> */
    private function line(string $vendor, float $toCollect, int $packages = 10): array
    {
        return [
            'sn' => 1,
            'vendor_name' => $vendor,
            'last_package_created_date' => '2026-12-21',
            'total_packages' => $packages,
            'total_cancelled_packages' => 1,
            'total_ongoing_packages' => 2,
            'total_left_for_invoice' => 3,
            'total_invoiced_packages' => 4,
            'total_release_cod_amount' => 10000,
            'total_ongoing_cod_amount' => 2000,
            'total_ready_to_bill_amount' => 500,
            'total_invoiced_amount' => 700,
            'total_delivery_charges_earned' => 1500,
            'total_pending_delivery_charges' => 200,
            'total_actual_payment_to_be_collected' => $toCollect,
        ];
    }

    /**
     * What the panel serves from here on. One fake, registered once: a second
     * Http::fake() does not replace the first.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function fakePanel(array $lines = [], ?string $dataBody = null, int $status = 200): void
    {
        $this->lines = $lines;
        $this->dataBody = $dataBody;
        $this->dataStatus = $status;

        if ($this->panelFaked) {
            return;
        }
        $this->panelFaked = true;

        Http::fake([
            '*/dmsadmin/login' => Http::response($this->loginPage(), 200),
            '*/dmsadmin/account/userLogin' => Http::response('<html>dashboard</html>', 200),
            '*/dmsadmin/reports/load-cod-report*' => function ($request) {
                if ($this->dataBody !== null) {
                    return Http::response($this->dataBody, $this->dataStatus);
                }

                $data = $request->data();
                $vendor = (string) ($data['vendor'] ?? '');
                $lines = $vendor === '' ? $this->lines : array_values(array_filter(
                    $this->lines,
                    fn ($l) => ($l['_id'] ?? null) === $vendor,
                ));
                $lines = array_map(fn ($l) => array_diff_key($l, ['_id' => true]), $lines);

                $limit = max(1, (int) ($data['limit'] ?? 100));
                $page = max(1, (int) ($data['page'] ?? 1));

                return Http::response([
                    'success' => true,
                    'data' => array_slice($lines, ($page - 1) * $limit, $limit),
                    'totals' => [],
                    'totalRows' => count($lines),
                    'currentPage' => $page,
                    'totalPages' => max(1, (int) ceil(count($lines) / $limit)),
                    'limit' => $limit,
                ], $this->dataStatus);
            },
            '*/dmsadmin/reports/cod-report*' => Http::response($this->reportPage(), 200),
            '*' => Http::response('<html>dashboard</html>', 200),
        ]);
    }

    private function vendorAccount(string $ref, string $name = 'Acme Traders'): DmsVendorAccount
    {
        return DmsVendorAccount::create([
            'company_id' => $this->company->id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => $ref,
            'vendor_name' => $name,
            'is_active' => true,
        ]);
    }

    /** The query the last data-link request carried. */
    private function dataQuery(): array
    {
        $sent = [];
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), '/dmsadmin/reports/load-cod-report')) {
                $sent = $request->data();
            }
        }

        return $sent;
    }

    private function service(): DmsCodReportService
    {
        return new DmsCodReportService(app(ScrapingDmsClient::class));
    }

    private function stored(string $vendor): DmsCodReportVendor
    {
        return DmsCodReportVendor::where('company_id', $this->company->id)
            ->where('vendor_name', $vendor)->firstOrFail();
    }

    // ===================== Fetching =====================

    public function test_it_reads_the_panels_data_link_and_keeps_a_line_per_vendor(): void
    {
        $this->fakePanel([
            $this->line('deda colllection', 363133, 1199),
            $this->line('girliyapa', 5000),
        ]);

        $result = $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame(2, $result['stored']);

        $deda = $this->stored('deda colllection');
        $this->assertSame(1199, $deda->total_packages);
        $this->assertEquals(363133, $deda->total_actual_payment_to_be_collected);
        $this->assertEquals(10000, $deda->total_release_cod_amount);
        $this->assertSame('2026-12-21', $deda->last_package_created_date->toDateString());
        $this->assertSame('2026-12-01', $deda->from_date->toDateString());
        $this->assertSame('2026-12-21', $deda->to_date->toDateString());
    }

    public function test_every_page_is_read(): void
    {
        $lines = [];
        for ($i = 1; $i <= 130; $i++) {
            $lines[] = $this->line("Shop {$i}", $i);
        }
        $this->fakePanel($lines);

        $result = $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->assertSame(130, $result['stored']);
        $this->assertSame(130, DmsCodReportVendor::count());
    }

    public function test_the_request_is_the_one_the_page_itself_makes(): void
    {
        $this->fakePanel([$this->line('girliyapa', 5000)]);

        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $q = $this->dataQuery();
        $this->assertSame('2026-12-01', $q['from_date']);
        $this->assertSame('2026-12-21', $q['to_date']);
        $this->assertSame('', (string) $q['vendor']);
        $this->assertArrayHasKey('limit', $q);
        $this->assertArrayHasKey('page', $q);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/dmsadmin/reports/load-cod-report')
            && $r->hasHeader('X-Requested-With', 'XMLHttpRequest'));
    }

    /** It used to ask for the first vendor account it held, so a courier got one shop. */
    public function test_an_empty_vendor_asks_for_all_vendors_on_a_courier_connection(): void
    {
        $this->vendorAccount('173', 'girliyapa');
        $this->fakePanel([$this->line('girliyapa', 5000), $this->line('AMORELLE', 900)]);

        $result = $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->assertSame('', (string) $this->dataQuery()['vendor']);
        $this->assertSame(2, $result['stored']);
    }

    public function test_a_numeric_vendor_id_is_passed_through(): void
    {
        $this->fakePanel([$this->line('girliyapa', 5000) + ['_id' => '173']]);

        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21', '173');

        $this->assertSame('173', (string) $this->dataQuery()['vendor']);
    }

    public function test_a_vendor_name_is_found_in_the_panels_own_list(): void
    {
        $this->fakePanel([$this->line('deda colllection', 363133) + ['_id' => '160']]);

        $result = $this->service()->refresh($this->config, '2026-12-01', '2026-12-21', 'Deda Collection');

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame('160', (string) $this->dataQuery()['vendor']);
        $this->assertSame(1, $result['stored']);
    }

    public function test_a_vendor_name_is_found_among_the_accounts_held(): void
    {
        $this->vendorAccount('173', 'Girliyapa Enterprises');
        $this->fakePanel([$this->line('girliyapa', 5000) + ['_id' => '173']]);

        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21', 'girliyapa enterprises');

        $this->assertSame('173', (string) $this->dataQuery()['vendor']);
    }

    public function test_an_unknown_vendor_name_is_refused_with_the_closest_names(): void
    {
        $this->fakePanel([]);

        $result = $this->service()->refresh($this->config, '2026-12-01', '2026-12-21', 'girliyapaa store');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('No vendor on the panel matches "girliyapaa store"', (string) $result['error']);
        $this->assertStringContainsString('girliyapa (id 173)', (string) $result['error']);
    }

    public function test_pulling_a_range_again_updates_rather_than_duplicates(): void
    {
        $this->fakePanel([$this->line('girliyapa', 5000)]);
        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->fakePanel([$this->line('girliyapa', 6500)]);
        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->assertSame(1, DmsCodReportVendor::count());
        $this->assertEquals(6500, $this->stored('girliyapa')->total_actual_payment_to_be_collected);
    }

    public function test_a_vendor_the_whole_report_no_longer_lists_is_dropped_from_that_range(): void
    {
        $this->fakePanel([$this->line('girliyapa', 5000), $this->line('AMORELLE', 900)]);
        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');
        $this->service()->refresh($this->config, '2026-11-01', '2026-11-30');

        $this->fakePanel([$this->line('girliyapa', 5000)]);
        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->assertSame(['girliyapa'], DmsCodReportVendor::whereDateOn('from_date', '2026-12-01')->pluck('vendor_name')->all());
        $this->assertSame(2, DmsCodReportVendor::whereDateOn('from_date', '2026-11-01')->count(), 'Another range is left alone');
    }

    public function test_a_pull_for_one_vendor_leaves_the_others_alone(): void
    {
        $this->fakePanel([
            $this->line('girliyapa', 5000) + ['_id' => '173'],
            $this->line('AMORELLE', 900) + ['_id' => '490'],
        ]);
        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');
        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21', '173');

        $this->assertSame(2, DmsCodReportVendor::count());
    }

    public function test_being_handed_the_login_form_back_is_reported_as_a_refusal(): void
    {
        $this->fakePanel([], $this->loginPage());

        $result = $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('session was rejected', (string) $result['error']);
    }

    public function test_a_page_instead_of_data_is_reported_and_recorded(): void
    {
        $this->fakePanel([], '<html><body><h1>Dashboard</h1></body></html>');

        $result = $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('did not answer with data', (string) $result['error']);
        $this->assertNotNull($this->config->fresh()->cod_report_last_error);
        $this->assertNotNull($this->config->fresh()->cod_report_last_attempted_at);
    }

    public function test_a_successful_run_clears_an_old_reason(): void
    {
        $this->fakePanel([], '<html><body>nothing</body></html>');
        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');
        $this->assertNotNull($this->config->fresh()->cod_report_last_error);

        $this->fakePanel([$this->line('girliyapa', 5000)]);
        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->assertNull($this->config->fresh()->cod_report_last_error);
    }

    public function test_a_connection_failure_is_reported_rather_than_thrown(): void
    {
        Http::fake([
            '*/dmsadmin/login' => Http::response($this->loginPage(), 200),
            '*/dmsadmin/account/userLogin' => Http::response('<html>dashboard</html>', 200),
            '*/dmsadmin/reports/load-cod-report*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
            '*' => Http::response('<html>dashboard</html>', 200),
        ]);

        $result = $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('ConnectionException', (string) $result['error']);
        $this->assertStringContainsString('timed out', (string) $result['error']);
    }

    public function test_the_endpoint_answers_a_failure_with_the_reason(): void
    {
        $this->fakePanel([], '<html><body>nothing</body></html>');

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/cod-report/refresh", [
                'from' => '2026-12-01', 'to' => '2026-12-21',
            ])
            ->assertStatus(422);

        $this->assertStringContainsString('did not answer with data', (string) $res->json('error'));
    }

    public function test_the_probe_names_the_fields_the_panel_sends(): void
    {
        $this->fakePanel([$this->line('girliyapa', 5000) + ['new_column' => 1]]);

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/cod-report/probe", [
                'from' => '2026-12-01', 'to' => '2026-12-21',
            ])
            ->assertOk();

        $this->assertTrue($res->json('found'));
        $this->assertContains('total_actual_payment_to_be_collected', $res->json('mapped'));
        $this->assertSame(['new_column'], $res->json('unmapped'));
    }

    // ===================== Reading =====================

    public function test_the_list_shows_a_range_with_totals_and_the_ranges_held(): void
    {
        $this->fakePanel([$this->line('girliyapa', 5000), $this->line('AMORELLE', 900)]);
        $this->service()->refresh($this->config, '2026-12-01', '2026-12-21');
        $this->service()->refresh($this->config, '2026-11-01', '2026-11-30');

        $res = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/cod-report?from=2026-12-01&to=2026-12-21")
            ->assertOk();

        $this->assertSame(2, $res->json('totals.vendors'));
        $this->assertEquals(5900, $res->json('totals.total_actual_payment_to_be_collected'));
        $this->assertSame(20, $res->json('totals.total_packages'));
        $this->assertSame('girliyapa', $res->json('data.0.vendor_name'), 'Most to collect first');
        $this->assertSame(4, $res->json('held'));
        $this->assertCount(2, $res->json('ranges'));

        $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/cod-report?from=2026-12-01&to=2026-12-21&vendor=amor")
            ->assertOk()
            ->assertJsonPath('totals.vendors', 1);
    }

    public function test_another_companys_report_stays_invisible(): void
    {
        $other = Company::create([
            'name' => 'Other Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        foreach ([[$other->id, 'Theirs'], [$this->company->id, 'Mine']] as [$company, $name]) {
            DmsCodReportVendor::create([
                'company_id' => $company, 'from_date' => '2026-12-01', 'to_date' => '2026-12-21',
                'vendor_name' => $name, 'vendor_key' => strtolower($name),
                'total_actual_payment_to_be_collected' => 100,
            ]);
        }

        $res = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/cod-report")
            ->assertOk();

        $this->assertSame(1, $res->json('totals.vendors'));
        $this->assertSame('Mine', $res->json('data.0.vendor_name'));
    }

    public function test_the_export_is_a_real_workbook(): void
    {
        DmsCodReportVendor::create([
            'company_id' => $this->company->id, 'from_date' => '2026-12-01', 'to_date' => '2026-12-21',
            'vendor_name' => 'girliyapa', 'vendor_key' => 'girliyapa',
            'total_actual_payment_to_be_collected' => 5000,
        ]);

        $res = $this->actingAs($this->admin)
            ->get("{$this->base}/dms-sync/cod-report/export")
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->assertSame('PK', substr($res->streamedContent(), 0, 2));
    }

    /** Reading the report needs the view grant; pulling it needs edit. */
    public function test_pulling_the_report_needs_more_than_a_view_grant(): void
    {
        $viewer = User::create([
            'name' => 'Viewer', 'email' => 'dms-cod-viewer@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $viewer->id,
            'role' => 'staff',
        ]);
        // Grants live in their own table, one row per action — not as a column
        // on the membership. Writing them as one silently granted nothing, so a
        // test asserting "add is not approve" would have passed on a user who
        // had no rights at all and proved nothing.
        CompanyUserModule::create([
            'company_id' => $this->company->id,
            'user_id' => $viewer->id,
            'module_key' => 'dms_cod_report',
            'action' => 'view',
        ]);

        $this->actingAs($viewer)
            ->getJson("{$this->base}/dms-sync/cod-report")
            ->assertOk();

        $this->actingAs($viewer)
            ->postJson("{$this->base}/dms-sync/cod-report/refresh", [
                'from' => '2026-12-01', 'to' => '2026-12-21',
            ])
            ->assertForbidden();
    }

    public function test_a_backwards_range_is_refused(): void
    {
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/cod-report/refresh", [
                'from' => '2026-12-21', 'to' => '2026-12-01',
            ])
            ->assertStatus(422);
    }

    /** Vendors with no COD that still have delivered parcels or charges to bill. */
    public function test_it_can_show_only_the_zero_cod_vendors_still_to_bill(): void
    {
        $zero = array_fill_keys(['total_release_cod_amount', 'total_ongoing_cod_amount', 'total_ready_to_bill_amount', 'total_invoiced_amount'], 0);
        $none = ['total_left_for_invoice' => 0, 'total_pending_delivery_charges' => 0];
        $this->fakePanel([
            $this->line('Has COD', 900),
            $zero + ['total_left_for_invoice' => 57, 'total_pending_delivery_charges' => null] + $this->line('Parcels only', 0),
            $zero + ['total_left_for_invoice' => 0, 'total_pending_delivery_charges' => 120] + $this->line('Charges only', -120),
            $zero + $none + $this->line('Still on the way', 0),
        ]);
        $range = 'from=2026-12-01&to=2026-12-21';
        $this->actingAs($this->admin)->postJson("{$this->base}/dms-sync/cod-report/refresh", ['from' => '2026-12-01', 'to' => '2026-12-21'])->assertOk();

        $this->getJson("{$this->base}/dms-sync/cod-report?{$range}")->assertOk()->assertJsonPath('total', 4)->assertJsonPath('zero_cod', 2);
        $only = $this->getJson("{$this->base}/dms-sync/cod-report?{$range}&zero_cod=1")->assertOk()
            ->assertJsonPath('zero_cod', 2)->assertJsonPath('totals.vendors', 2)->assertJsonPath('totals.total_left_for_invoice', 57)->json('data');
        $this->assertEqualsCanonicalizing(['Parcels only', 'Charges only'], array_column($only, 'vendor_name'));
        $this->get("{$this->base}/dms-sync/cod-report/export?{$range}&zero_cod=1")->assertOk();
    }
}
