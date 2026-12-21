<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DmsCodReportRow as StoredRow;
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
 * Unlike the deliveries parser, this report's layout has never been observed
 * directly, so the columns are matched on header text only and there is no
 * positional fallback. That is the contract these tests hold: a report whose
 * headers are recognised is read, and one whose headers are not fails loudly
 * saying what it saw — never rows assembled out of whichever cells happened to
 * sit where a guess expected them. The last time a guess was made here, 83 of a
 * shop's parcels came back with their vendor reading `dhapakhel`.
 */
class DmsCodReportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private DmsSyncConfig $config;

    private string $base;

    private string $reportHtml = '';

    private int $reportStatus = 200;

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

    /**
     * A COD report page.
     *
     * Wrapped in a filter table the report is not, so the table-picking is
     * actually exercised: an admin page is full of tables and taking the first
     * yields a parse that finds nothing and reads as an empty report.
     *
     * @param  list<array{0:string,1:string,2:string,3:string,4:string,5:string}>  $rows
     */
    private function reportPage(array $rows, ?array $headers = null): string
    {
        $headers ??= [
            'S.N.', 'Package Number', 'Vendor Name', 'Customer Name',
            'Delivery Date', 'COD Amount', 'Delivery Charge', 'Net Amount', 'Status',
        ];

        $head = '';
        foreach ($headers as $h) {
            $head .= "<th>{$h}</th>";
        }

        $body = '';
        foreach ($rows as $i => $r) {
            [$pkg, $vendor, $date, $cod, $charge, $net] = $r;
            $status = $r[6] ?? 'Delivered';
            $body .= '<tr><td>'.($i + 1)."</td><td>{$pkg}</td><td>{$vendor}</td><td>Cust</td>"
                ."<td>{$date}</td><td>{$cod}</td><td>{$charge}</td><td>{$net}</td><td>{$status}</td></tr>";
        }

        // A filter form table first, deliberately.
        return '<html><body>'
            .'<table><thead><tr><th>From</th><th>To</th></tr></thead>'
            .'<tbody><tr><td>2026-09-02</td><td>2026-10-02</td></tr></tbody></table>'
            ."<table><thead><tr>{$head}</tr></thead><tbody>{$body}</tbody></table>"
            .'</body></html>';
    }

    /**
     * What the panel will serve for the report, from here on.
     *
     * One fake, registered once, reading this. Calling Http::fake() a second
     * time does not replace the first — the earliest matching stub wins — so a
     * test that re-faked mid-way was still being served its opening fixture,
     * and quietly asserting against it.
     */
    private function fakePanel(string $reportHtml, int $status = 200): void
    {
        $this->reportHtml = $reportHtml;
        $this->reportStatus = $status;

        if ($this->panelFaked) {
            return;
        }
        $this->panelFaked = true;

        Http::fake([
            '*/dmsadmin/login' => Http::response($this->loginPage(), 200),
            '*/dmsadmin/account/userLogin' => Http::response('<html>dashboard</html>', 200),
            '*/dmsadmin/reports/cod-report*' => fn () => Http::response($this->reportHtml, $this->reportStatus),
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

    /** The query string the COD report request actually carried. */
    private function codReportQuery(): array
    {
        $sent = [];
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), '/dmsadmin/reports/cod-report')) {
                $sent = $request->data();
            }
        }

        return $sent;
    }

    private function service(): DmsCodReportService
    {
        return new DmsCodReportService(app(ScrapingDmsClient::class));
    }

    // ===================== Fetching =====================

    public function test_it_reads_the_report_and_stores_every_line(): void
    {
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme Traders', '2026-09-10', '2,500.00', '100.00', '2,400.00'],
            ['PKG-1002', 'Acme Traders', '2026-09-11', '1,200.50', '80.00', '1,120.50'],
        ]));

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02', '160');

        $this->assertTrue($result['ok'], $result['error'] ?? '');
        $this->assertSame(2, $result['fetched']);
        $this->assertSame(2, StoredRow::where('company_id', $this->company->id)->count());

        $row = StoredRow::where('package_no', 'PKG-1001')->firstOrFail();
        $this->assertSame('Acme Traders', $row->vendor_name);
        $this->assertSame('2026-09-10', $row->date->toDateString());
        // Thousands separators and currency furniture stripped, not parsed as 2.
        $this->assertSame(2500.0, (float) $row->cod_amount);
        $this->assertSame(100.0, (float) $row->charge);
        $this->assertSame(2400.0, (float) $row->net_amount);
        $this->assertSame('160', $row->vendor_ref);
    }

    /** The whole row is kept, so a column the mapping ignores is not lost. */
    public function test_it_keeps_the_raw_row_as_the_panel_served_it(): void
    {
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400'],
        ]));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $raw = StoredRow::where('package_no', 'PKG-1001')->firstOrFail()->raw;
        $this->assertIsArray($raw);
        $this->assertContains('Cust', $raw);
    }

    /**
     * The report's own net figure wins where it has one.
     *
     * Ours is a derivation of it, and when the two disagree the panel's is the
     * authority — recomputing silently would hide a disagreement worth seeing.
     */
    public function test_the_reports_own_net_is_kept_even_when_it_disagrees(): void
    {
        $this->fakePanel($this->reportPage([
            // 2500 - 100 would be 2400; the panel says 2350.
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2350'],
        ]));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertSame(2350.0, (float) StoredRow::where('package_no', 'PKG-1001')->value('net_amount'));
    }

    /** No net column: derived from COD minus charge rather than left blank. */
    public function test_net_is_derived_when_the_report_does_not_state_it(): void
    {
        $this->fakePanel($this->reportPage(
            [['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '']],
            ['S.N.', 'Package Number', 'Vendor Name', 'Customer Name', 'Delivery Date',
                'COD Amount', 'Delivery Charge', 'Something Else', 'Status'],
        ));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertSame(2400.0, (float) StoredRow::where('package_no', 'PKG-1001')->value('net_amount'));
    }

    /**
     * A blank money cell stays null rather than becoming zero.
     *
     * "The report does not say" and "the report says nil" are different facts,
     * and booking the first as the second understates a position invisibly.
     */
    public function test_a_blank_amount_is_not_read_as_zero(): void
    {
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '', '', ''],
        ]));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $row = StoredRow::where('package_no', 'PKG-1001')->firstOrFail();
        $this->assertNull($row->cod_amount);
        $this->assertNull($row->net_amount);
    }

    /** Re-running a range corrects the figures instead of duplicating them. */
    public function test_refetching_a_range_updates_rather_than_duplicates(): void
    {
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400'],
        ]));
        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '2600', '100', '2500'],
        ]));
        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertSame(1, StoredRow::where('company_id', $this->company->id)->count());
        $this->assertSame(2500.0, (float) StoredRow::where('package_no', 'PKG-1001')->value('net_amount'));
    }

    // ===================== Headings in <td> =====================

    /**
     * A header row rendered as <td> instead of <th>.
     *
     * This is the failure I believe was live: headerTexts() reads <th> only,
     * which is right for the deliveries table and was quietly fatal here. A
     * hand-written CodeIgniter template rendering its header row as <td> is
     * perfectly ordinary, and with no <th> anywhere every table scored nothing,
     * so the report was refused outright — "could not find the COD report
     * table" about a table that was there and entirely readable.
     *
     * The deliveries parser survives this by falling back to fixed column
     * positions. This one deliberately has no such fallback, which made the
     * cost of looking in only one place total rather than partial.
     */
    private function reportPageWithTdHeadings(array $rows): string
    {
        $head = '<tr>'
            .'<td>S.N.</td><td>Package Number</td><td>Vendor Name</td><td>Customer Name</td>'
            .'<td>Delivery Date</td><td>COD Amount</td><td>Delivery Charge</td>'
            .'<td>Net Amount</td><td>Status</td></tr>';

        $body = '';
        foreach ($rows as $i => $r) {
            [$pkg, $vendor, $date, $cod, $charge, $net] = $r;
            $body .= '<tr><td>'.($i + 1)."</td><td>{$pkg}</td><td>{$vendor}</td><td>Cust</td>"
                ."<td>{$date}</td><td>{$cod}</td><td>{$charge}</td><td>{$net}</td><td>Delivered</td></tr>";
        }

        return '<html><body><table><tbody>'.$head.$body.'</tbody></table></body></html>';
    }

    public function test_a_header_row_in_td_is_still_read(): void
    {
        $this->vendorAccount('160');
        $this->fakePanel($this->reportPageWithTdHeadings([
            ['PKG-1001', 'Acme Traders', '2026-09-10', '2,500.00', '100.00', '2,400.00'],
            ['PKG-1002', 'Acme Traders', '2026-09-11', '1,200.50', '80.00', '1,120.50'],
        ]));

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertTrue($result['ok'], (string) ($result['error'] ?? ''));
        $this->assertSame(2, $result['fetched']);

        $row = StoredRow::where('package_no', 'PKG-1001')->firstOrFail();
        $this->assertSame('Acme Traders', $row->vendor_name);
        $this->assertSame(2500.0, (float) $row->cod_amount);
        $this->assertSame(2400.0, (float) $row->net_amount);
    }

    /** And the heading row itself is not stored as a parcel. */
    public function test_the_td_heading_row_is_not_counted_as_a_parcel(): void
    {
        $this->vendorAccount('160');
        $this->fakePanel($this->reportPageWithTdHeadings([
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400'],
        ]));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertSame(1, StoredRow::where('company_id', $this->company->id)->count());
        $this->assertNull(StoredRow::where('package_no', 'Package Number')->first());
    }

    /**
     * A first row of actual data is not mistaken for headings.
     *
     * The guard that makes the above safe: the first row is accepted as
     * headings only when one of its cells names a column this mapping knows. A
     * row of numbers and names is data, and taking it for a header row would
     * eat a parcel and mislabel every other one.
     */
    public function test_a_first_row_of_data_is_not_taken_for_headings(): void
    {
        $this->vendorAccount('160');
        // No headings at all, just two data rows.
        $this->fakePanel(
            '<html><body><table><tbody>'
            .'<tr><td>1</td><td>PKG-1001</td><td>Acme</td><td>2500</td></tr>'
            .'<tr><td>2</td><td>PKG-1002</td><td>Acme</td><td>1200</td></tr>'
            .'</tbody></table></body></html>'
        );

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        // Refused, not guessed at. Nothing here names a column, so there is no
        // evidence for any mapping — and a mapping without evidence is how 83
        // parcels came back with their vendor reading `dhapakhel`.
        $this->assertFalse($result['ok']);
        $this->assertSame(0, StoredRow::where('company_id', $this->company->id)->count());
    }

    /** The probe lists a td-heading table's first row rather than "no headings". */
    public function test_the_probe_lists_first_row_cells_when_there_are_no_th(): void
    {
        $this->fakePanel(
            '<html><body><h1>Dashboard</h1><table><tbody>'
            .'<tr><td>Shipments</td><td>Pending</td></tr>'
            .'<tr><td>12</td><td>3</td></tr>'
            .'</tbody></table></body></html>'
        );

        $probe = $this->service()->probe($this->config, '2026-09-02', '2026-10-02');

        $this->assertFalse($probe['found']);
        $this->assertSame(['shipments', 'pending'], $probe['tables'][0]['headers']);
    }

    // ===================== The request itself =====================

    /**
     * The request carries exactly what the report's own URL carries.
     *
     * I had added action=search, carried over from the packages search where it
     * is needed. The URL that works in a browser does not have it, and a
     * CodeIgniter controller branching on an unexpected parameter is an
     * ordinary way for a page to come back as something other than the report.
     * The known-good URL is the specification; inventing a parameter and then
     * wondering why the page was unreadable is the mistake.
     */
    public function test_the_request_matches_the_reports_own_url(): void
    {
        $this->vendorAccount('160');
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400'],
        ]));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $sent = $this->codReportQuery();
        $this->assertSame('2026-09-02', $sent['from_date']);
        $this->assertSame('2026-10-02', $sent['to_date']);
        $this->assertArrayHasKey('page', $sent);
        $this->assertArrayHasKey('limit', $sent);
        // The invented one.
        $this->assertArrayNotHasKey('action', $sent);
    }

    /**
     * No vendor given falls back to the connection's own, as the packages
     * search already does.
     *
     * Every working example of this URL carries a vendor id, and this is a
     * report of what is owed to a vendor — so a request without one asks a
     * question the page may not answer. Pressing Pull with the box empty should
     * still ask the right question.
     */
    public function test_the_vendor_falls_back_to_the_connections_own_account(): void
    {
        $this->vendorAccount('160');
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400'],
        ]));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertSame('160', $this->codReportQuery()['vendor']);
    }

    /** A numeric id typed into the box is used as given. */
    public function test_a_numeric_vendor_id_is_passed_through(): void
    {
        $this->vendorAccount('160');
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400'],
        ]));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02', '204');

        $this->assertSame('204', $this->codReportQuery()['vendor']);
    }

    /**
     * A name is resolved to its id, because the panel's vendor filter is a
     * select of ids and a name posted into it matches nothing.
     */
    public function test_a_vendor_name_is_resolved_to_its_id(): void
    {
        $this->vendorAccount('160', 'Acme Traders');
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400'],
        ]));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02', 'Acme Traders');

        $this->assertSame('160', $this->codReportQuery()['vendor']);
    }

    /**
     * A name that resolves to nothing is refused rather than dropped.
     *
     * Asking the whole report when somebody asked for one vendor answers a
     * different question, and quietly.
     */
    public function test_an_unresolvable_vendor_name_is_refused(): void
    {
        $this->vendorAccount('160', 'Acme Traders');
        $this->fakePanel($this->reportPage([]));

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02', 'Nobody Ltd');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Nobody Ltd', (string) $result['error']);
    }

    /**
     * The panel files the shop as "DEDA COLLECTION (Head Office)" and the books
     * call it "deda colllection". Compared exactly, in lower case, neither ever
     * matched, and the report refused a vendor that was plainly there.
     */
    public function test_a_misspelt_vendor_name_still_finds_the_shop(): void
    {
        $this->vendorAccount('160', 'Acme Traders');
        $this->vendorAccount('204', 'DEDA COLLECTION (Head Office)');
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Deda', '2026-09-10', '2500', '100', '2400'],
        ]));

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02', 'deda colllection');

        $this->assertTrue($result['ok'], (string) ($result['error'] ?? ''));
        $this->assertSame('204', $this->codReportQuery()['vendor']);
    }

    public function test_the_cashout_name_and_a_small_typo_find_the_shop(): void
    {
        $this->vendorAccount('160', 'Acme Traders');
        $deda = $this->vendorAccount('204', 'DEDA COLLECTION');
        $deda->update(['cashout_vendor_name' => 'Deda Clothing House']);
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Deda', '2026-09-10', '2500', '100', '2400'],
        ]));

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02', 'deda clothing hous');
        $this->assertSame('204', $this->codReportQuery()['vendor']);

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02', 'Acme Trdaers');
        $this->assertSame('160', $this->codReportQuery()['vendor']);
    }

    /** Two shops equally close is no answer: both are named, neither is picked. */
    public function test_two_equally_close_shops_are_listed_not_guessed(): void
    {
        $this->vendorAccount('301', 'Happy Shopping');
        $this->vendorAccount('302', 'Happy Shoes');
        $this->fakePanel($this->reportPage([]));

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02', 'happy');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Happy Shopping (id 301)', (string) $result['error']);
        $this->assertStringContainsString('Happy Shoes (id 302)', (string) $result['error']);
        $this->assertSame([], $this->codReportQuery(), 'Nothing is asked of the panel');
    }

    public function test_a_found_shop_without_a_panel_id_says_how_to_get_one(): void
    {
        $this->vendorAccount('deda', 'Deda Collection');
        $this->fakePanel($this->reportPage([]));

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02', 'deda colllection');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Discover vendors', (string) $result['error']);
    }

    /** With no vendor to be had, the failure says that is what is missing. */
    public function test_a_failure_with_no_vendor_says_the_report_wants_one(): void
    {
        // No vendor account at all, so nothing to fall back to.
        $this->fakePanel('<html><body><h1>Dashboard</h1></body></html>');

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('No vendor id was sent', (string) $result['error']);
    }

    // ===================== Failing honestly =====================

    /**
     * The one that matters most. A report this does not recognise must not be
     * read at all.
     */
    public function test_an_unrecognised_layout_fails_loudly_instead_of_guessing(): void
    {
        $this->fakePanel('<html><body><table><thead><tr><th>Alpha</th><th>Beta</th>'
            .'<th>Gamma</th></tr></thead><tbody><tr><td>x</td><td>y</td><td>z</td></tr>'
            .'</tbody></table></body></html>');

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertFalse($result['ok']);
        $this->assertSame(0, StoredRow::where('company_id', $this->company->id)->count());

        $error = strtolower((string) $result['error']);
        // The path asked for, so the configured path is checkable, and the
        // headings actually served, so the mapping is correctable from the
        // message alone rather than needing another round trip.
        $this->assertStringContainsString('/dmsadmin/reports/cod-report', $error);
        $this->assertStringContainsString('alpha | beta | gamma', $error);
        // And it names the COD report, not the deliveries one — describePage
        // said "deliveries" unconditionally, which sent somebody to check a
        // path that had nothing to do with the failure.
        $this->assertStringContainsString('cod report', $error);
        $this->assertStringNotContainsString('deliveries', $error);
    }

    /** Rows read and not understood are not a quiet day, and say what was seen. */
    public function test_rows_it_cannot_read_are_reported_with_the_columns_found(): void
    {
        // Headers the mapping knows, so the table is found — but no package
        // number in any row, so nothing can be built from them.
        $this->fakePanel('<html><body><table><thead><tr><th>COD Amount</th>'
            .'<th>Delivery Charge</th><th>Status</th></tr></thead><tbody>'
            .'<tr><td>100</td><td>10</td><td>Delivered</td></tr></tbody></table></body></html>');

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('cod amount', strtolower((string) $result['error']));
    }

    /** A refused session is reported as that, not as an empty report. */
    public function test_being_handed_the_login_form_back_is_reported_as_a_refusal(): void
    {
        $this->fakePanel($this->loginPage());

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('credentials', strtolower((string) $result['error']));
    }

    /** Why it failed survives the request, where the screen can read it. */
    public function test_the_reason_is_recorded_on_the_connection(): void
    {
        $this->fakePanel('<html><body>nothing here</body></html>');

        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->config->refresh();
        $this->assertNotNull($this->config->cod_report_last_error);
        $this->assertNotNull($this->config->cod_report_last_attempted_at);
    }

    /** And a later success does not leave a stale message behind. */
    public function test_a_successful_run_clears_an_old_reason(): void
    {
        $this->fakePanel('<html><body>nothing here</body></html>');
        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');
        $this->assertNotNull($this->config->fresh()->cod_report_last_error);

        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400'],
        ]));
        $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertNull($this->config->fresh()->cod_report_last_error);
    }

    /**
     * A connection that cannot be made is reported, not a 500.
     *
     * This is the hole: the service caught RuntimeException, which is what the
     * client throws deliberately, and left every other way this fails to
     * escape — so a panel the server cannot reach arrived as a 500 with no
     * reason stored and nothing on the screen. The exact failure the reason
     * recording exists to prevent, reintroduced by being too specific about the
     * type.
     */
    public function test_a_connection_failure_is_reported_rather_than_thrown(): void
    {
        Http::fake([
            '*/dmsadmin/login' => Http::response($this->loginPage(), 200),
            '*/dmsadmin/account/userLogin' => Http::response('<html>dashboard</html>', 200),
            '*/dmsadmin/reports/cod-report*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
            '*' => Http::response('<html>dashboard</html>', 200),
        ]);

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertFalse($result['ok']);
        // Named, because "could not reach the panel" is a different problem
        // from "the panel answered with something we could not read".
        $this->assertStringContainsString('ConnectionException', (string) $result['error']);
        $this->assertStringContainsString('timed out', (string) $result['error']);
        $this->assertNotNull($this->config->fresh()->cod_report_last_error);
    }

    /** And it reaches the screen as a reason, not as a 500. */
    public function test_the_endpoint_answers_a_connection_failure_with_the_reason(): void
    {
        Http::fake([
            '*/dmsadmin/login' => Http::response($this->loginPage(), 200),
            '*/dmsadmin/account/userLogin' => Http::response('<html>dashboard</html>', 200),
            '*/dmsadmin/reports/cod-report*' => fn () => throw new ConnectionException('cURL error 7: Failed to connect'),
            '*' => Http::response('<html>dashboard</html>', 200),
        ]);

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/cod-report/refresh", [
                'from' => '2026-09-02', 'to' => '2026-10-02',
            ])
            ->assertStatus(422);

        $this->assertStringContainsString('Failed to connect', (string) $res->json('error'));
    }

    /**
     * A refused report says where the request ended up.
     *
     * A panel that will not let this account open a report answers with a
     * redirect to the dashboard. "The layout may have changed, or you may not
     * be allowed to open it" named two causes and distinguished neither, which
     * leaves somebody with nothing to do; the landing URL separates them.
     */
    public function test_a_report_that_cannot_be_found_describes_what_was_served(): void
    {
        $this->fakePanel('<html><body><h1>Dashboard</h1><p>Welcome back</p></body></html>');

        $result = $this->service()->refresh($this->config, '2026-09-02', '2026-10-02');

        $this->assertFalse($result['ok']);
        // The path asked for, so the configured path is checkable.
        $this->assertStringContainsString('/dmsadmin/reports/cod-report', (string) $result['error']);
    }

    /** The probe reports a failure as a reason too, whatever its type. */
    public function test_the_probe_answers_a_failure_with_a_reason(): void
    {
        Http::fake([
            '*/dmsadmin/login' => Http::response($this->loginPage(), 200),
            '*/dmsadmin/account/userLogin' => Http::response('<html>dashboard</html>', 200),
            '*/dmsadmin/reports/cod-report*' => fn () => throw new ConnectionException('cURL error 28: timed out'),
            '*' => Http::response('<html>dashboard</html>', 200),
        ]);

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/cod-report/probe", [
                'from' => '2026-09-02', 'to' => '2026-10-02',
            ])
            ->assertStatus(422);

        $this->assertStringContainsString('timed out', (string) $res->json('message'));
    }

    // ===================== The probe =====================

    /**
     * What the panel's header row actually says.
     *
     * The mapping was written without ever seeing this page; this is how it gets
     * corrected against the real thing rather than guessed at a second time.
     */
    public function test_the_probe_reports_the_headers_and_what_went_unmapped(): void
    {
        $this->fakePanel($this->reportPage(
            [['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400']],
            ['S.N.', 'Package Number', 'Vendor Name', 'Customer Name', 'Delivery Date',
                'COD Amount', 'Delivery Charge', 'Net Amount', 'Remit Reference'],
        ));

        $probe = $this->service()->probe($this->config, '2026-09-02', '2026-10-02');

        $this->assertContains('package number', $probe['headers']);
        $this->assertArrayHasKey('package_no', $probe['mapped']);
        // The column this mapping has no hint for, named so it can be added.
        $this->assertContains('remit reference', $probe['unmapped']);
    }

    /**
     * The probe's whole job, in the case it exists for.
     *
     * It used to throw when the page could not be parsed — so the one tool for
     * finding out what the panel serves failed exactly when the panel served
     * something unexpected, which is the only situation anybody presses it in.
     */
    public function test_the_probe_reports_a_page_it_cannot_parse_instead_of_failing(): void
    {
        $this->fakePanel(
            '<html><body><h1>Dashboard</h1>'
            .'<table><thead><tr><th>Notices</th></tr></thead><tbody><tr><td>None</td></tr></tbody></table>'
            .'<table><thead><tr><th>Shipments today</th><th>Pending</th></tr></thead>'
            .'<tbody><tr><td>12</td><td>3</td></tr><tr><td>9</td><td>1</td></tr></tbody></table>'
            .'</body></html>'
        );

        $probe = $this->service()->probe($this->config, '2026-09-02', '2026-10-02');

        $this->assertFalse($probe['found']);
        $this->assertStringContainsString('/dmsadmin/reports/cod-report', (string) $probe['url']);
        // Every table the page had, so a dashboard is distinguishable from a
        // login form and from a report whose columns are merely named oddly.
        $this->assertCount(2, $probe['tables']);
        $this->assertSame(['notices'], $probe['tables'][0]['headers']);
        $this->assertSame(['shipments today', 'pending'], $probe['tables'][1]['headers']);
        $this->assertSame(2, $probe['tables'][1]['rows']);
    }

    /** And the endpoint serves that rather than a 422. */
    public function test_the_endpoint_serves_the_unreadable_page_report(): void
    {
        $this->fakePanel('<html><body><h1>Dashboard</h1></body></html>');

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/cod-report/probe", [
                'from' => '2026-09-02', 'to' => '2026-10-02',
            ])
            ->assertOk();

        $this->assertFalse($res->json('found'));
        $this->assertNotEmpty($res->json('description'));
    }

    /** A readable report still says so, so the two cases are told apart. */
    public function test_a_readable_report_is_marked_found(): void
    {
        $this->fakePanel($this->reportPage([
            ['PKG-1001', 'Acme', '2026-09-10', '2500', '100', '2400'],
        ]));

        $probe = $this->service()->probe($this->config, '2026-09-02', '2026-10-02');

        $this->assertTrue($probe['found']);
        $this->assertContains('package number', $probe['headers']);
    }

    // ===================== The screen =====================

    public function test_the_list_totals_the_whole_filtered_range_not_the_page(): void
    {
        foreach ([['A', '2026-09-10', 1000], ['B', '2026-09-11', 2000], ['C', '2026-09-12', 3000]] as [$pkg, $date, $net]) {
            StoredRow::create([
                'company_id' => $this->company->id, 'package_no' => $pkg,
                'date' => $date, 'cod_amount' => $net + 100, 'charge' => 100, 'net_amount' => $net,
            ]);
        }

        $res = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/cod-report?per_page=1")
            ->assertOk();

        // One row on the page, all three in the total.
        $this->assertCount(1, $res->json('data'));
        $this->assertSame(3, $res->json('totals.lines'));
        $this->assertSame(6000.0, (float) $res->json('totals.net_amount'));
    }

    public function test_the_range_is_inclusive_at_both_ends(): void
    {
        foreach (['2026-09-01', '2026-09-10', '2026-09-20'] as $i => $date) {
            StoredRow::create([
                'company_id' => $this->company->id, 'package_no' => "P{$i}",
                'date' => $date, 'net_amount' => 100,
            ]);
        }

        $res = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/cod-report?from=2026-09-01&to=2026-09-20")
            ->assertOk();

        $this->assertSame(3, $res->json('totals.lines'));
    }

    /**
     * An empty range says how many are held, so "nothing in these dates" is not
     * reported as "nothing was ever fetched". Two facts, two next steps.
     */
    public function test_an_empty_range_still_says_how_many_are_held(): void
    {
        StoredRow::create([
            'company_id' => $this->company->id, 'package_no' => 'P1',
            'date' => '2026-09-10', 'net_amount' => 100,
        ]);

        $res = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/cod-report?from=2026-01-01&to=2026-01-31")
            ->assertOk();

        $this->assertSame(0, $res->json('totals.lines'));
        $this->assertSame(1, $res->json('held'));
    }

    public function test_another_companys_report_stays_invisible(): void
    {
        $other = Company::create([
            'name' => 'Other Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        StoredRow::create([
            'company_id' => $other->id, 'package_no' => 'THEIRS',
            'date' => '2026-09-10', 'net_amount' => 999,
        ]);
        StoredRow::create([
            'company_id' => $this->company->id, 'package_no' => 'MINE',
            'date' => '2026-09-10', 'net_amount' => 100,
        ]);

        $res = $this->actingAs($this->admin)
            ->getJson("{$this->base}/dms-sync/cod-report")
            ->assertOk();

        $this->assertSame(1, $res->json('totals.lines'));
        $this->assertSame('MINE', $res->json('data.0.package_no'));
    }

    public function test_the_export_is_a_real_workbook(): void
    {
        StoredRow::create([
            'company_id' => $this->company->id, 'package_no' => 'PKG-1001',
            'date' => '2026-09-10', 'cod_amount' => 2500, 'charge' => 100, 'net_amount' => 2400,
        ]);

        $res = $this->actingAs($this->admin)
            ->get("{$this->base}/dms-sync/cod-report/export")
            ->assertOk();

        // PK — a zip, which is what an xlsx is. A CSV renamed is not.
        $this->assertSame('PK', substr($res->streamedContent(), 0, 2));
    }

    /** `export` is not swallowed by the list route. */
    public function test_export_is_not_read_as_the_list(): void
    {
        $this->actingAs($this->admin)
            ->get("{$this->base}/dms-sync/cod-report/export")
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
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
            'module_key' => 'dms_sync',
            'action' => 'view',
        ]);

        $this->actingAs($viewer)
            ->getJson("{$this->base}/dms-sync/cod-report")
            ->assertOk();

        $this->actingAs($viewer)
            ->postJson("{$this->base}/dms-sync/cod-report/refresh", [
                'from' => '2026-09-02', 'to' => '2026-10-02',
            ])
            ->assertForbidden();
    }

    public function test_a_backwards_range_is_refused(): void
    {
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/dms-sync/cod-report/refresh", [
                'from' => '2026-10-02', 'to' => '2026-09-02',
            ])
            ->assertStatus(422);
    }
}
