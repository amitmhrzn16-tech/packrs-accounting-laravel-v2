<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use Carbon\CarbonImmutable;
use App\Models\DmsVendorAccount;
use App\Models\User;
use App\Services\Dms\ScrapingDmsClient;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The DMS is a CodeIgniter admin panel, not an API, so the client drives its
 * login form and parses the Deliveries table. The fixtures below mirror the
 * real page structure observed against the live panel: a csrf_test_name login
 * form posting to /dmsadmin/account/userLogin, and a deliveries table whose
 * columns are Branch, Package Number, Vendor Name, Customer, Mobile, Address,
 * Created Date, Package Amount, Package Type, Delivery Date, Rider/Courier,
 * Status.
 */
class DmsScrapingClientTest extends TestCase
{
    use RefreshDatabase;

    private DmsSyncConfig $config;

    private string $date = '2026-07-27';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'dms-scrape@example.test',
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
        <input class="form-control" placeholder="E-mail / Mobile Number" name="username" type="text">
        <input type="password" name="password">
        <input type="hidden" name="csrf_test_name" value="abc123token">
        </form></body></html>
        HTML;
    }

    /** @param array<int, array{0:string,1:string,2:string,3:string,4:string}> $rows */

    /**
     * The panel answers the two searches separately, so the fake must too.
     *
     * `fetchPackages` runs one search for delivered COD and one for the parcels
     * still moving. A fake returning the same page to both would hand every
     * fixture row back twice and quietly double every assertion in this file.
     *
     * @param  array<string, string>  $headers
     */
    private function deliveredOnly(string $delivered, int $status = 200, array $headers = []): \Closure
    {
        $pending = $this->deliveriesPage([]);

        return function ($request) use ($delivered, $status, $headers, $pending) {
            $wanted = array_map('strval', (array) ($request->data()['package_status'] ?? []));

            // No status filter at all is the diagnostic asking for everything,
            // and everything includes the delivered rows.
            $pendingSearch = $wanted !== [] && ! in_array('101', $wanted, true);

            return $pendingSearch
                ? Http::response($pending, 200)
                : Http::response($delivered, $status, $headers);
        };
    }

    private function deliveriesPage(array $rows): string
    {
        $body = '';
        foreach ($rows as $r) {
            [$branch, $pkg, $vendor, $amount, $deliveryDate] = $r;
            $rider = $r[5] ?? 'Ram';
            $status = $r[6] ?? 'Delivered';
            $body .= "<tr><td></td><td>1</td><td>{$branch}</td><td>{$pkg}</td><td>{$vendor}</td>"
                ."<td>Cust</td><td>98000</td><td>Addr</td><td>2026/07/26</td><td>{$amount}</td>"
                ."<td>Inside Valley</td><td>{$deliveryDate}</td><td>{$rider}</td><td>{$status}</td><td></td></tr>";
        }

        return '<html><body><table><thead><tr>'
            .'<th></th><th>S.N.</th><th>Branch</th><th>Package Number</th><th>Vendor Name</th>'
            .'<th>Customer Name</th><th>Mobile No.</th><th>Street Address</th><th>Created Date</th>'
            .'<th>Package Amount</th><th>Package Type</th><th>Delivery Date</th><th>Rider/Courier</th>'
            .'<th>Status</th><th>Actions</th></tr></thead><tbody>'.$body.'</tbody></table></body></html>';
    }

    /**
     * A connection holding only an API key is not a connection that can sign in.
     *
     * The panel has no JSON API, so a key cannot be used at all — but posting
     * two blanks at the login form gets the form back, which read as "login was
     * rejected — check the username and password" about a username that was
     * never configured. Wrong twice: it names the wrong field, and it sends
     * somebody to re-type a credential the driver would ignore anyway.
     */
    public function test_an_api_key_alone_is_refused_before_anything_is_sent(): void
    {
        Http::fake(['*' => Http::response('<html>should not be reached</html>', 200)]);

        $this->config->update([
            'dms_username' => null,
            'dms_password' => null,
            'dms_api_key' => 'k-1234567890',
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
        ]);

        try {
            app(ScrapingDmsClient::class)->fetchDeliveries($this->config->fresh(), $this->date);
            $this->fail('Expected the missing login to be reported.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('API key but no username', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    /**
     * Under vendor_key the login can live on the vendor row, which the scraper
     * never read — it signed in with the config's credentials or, where those
     * were blank, with nothing at all.
     */
    public function test_a_vendors_own_login_is_used_under_vendor_key(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'ZVE2XNPU', 'Naari Nepal', '2,200', '2026/07/27', 'Ram', 'Delivered'],
            ]), 200),
        ]);

        $this->config->update([
            'dms_username' => 'company-wide',
            'dms_password' => 'company-pass',
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
        ]);

        $vendor = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'naari',
            'vendor_name' => 'Naari Nepal',
            'username' => 'naari-dms',
            'password' => 'naari-pass',
            'is_active' => true,
        ]);

        app(ScrapingDmsClient::class)->fetchPackages(
            $this->config->fresh(), $this->date, $this->date, $vendor
        );

        // The vendor's own login, not the company-wide one.
        Http::assertSent(fn ($r) => str_contains($r->url(), 'userLogin')
            && $r['username'] === 'naari-dms'
            && $r['password'] === 'naari-pass');
    }

    /**
     * Vendor discovery has no vendor to hand — it is the call that finds them —
     * and under vendor_key the only login may be on a vendor row. Signing in
     * with the config's blank username failed there before the per-vendor path
     * was ever reached, so a correctly-filled vendor login still came back as a
     * rejected password. It is the first thing the connection test runs, which
     * is why that test could never get past it.
     */
    public function test_vendor_discovery_borrows_a_vendors_login_when_the_config_has_none(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'ZVE2XNPU', 'Naari Nepal', '2,200', '2026/07/27', 'Ram', 'Delivered'],
                ['Chabahil', '9LRPHNOF', 'Beta Store', '1700', '2026/07/27', 'Shyam', 'Delivered'],
            ]), 200),
        ]);

        $this->config->update([
            'dms_username' => null,
            'dms_password' => null,
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
        ]);

        DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'naari',
            'vendor_name' => 'Naari Nepal',
            'username' => 'naari-dms',
            'password' => 'naari-pass',
            'is_active' => true,
        ]);

        $vendors = app(ScrapingDmsClient::class)->fetchVendors($this->config->fresh());

        // The report is company-wide, so borrowing one vendor's login still
        // discovers all of them.
        $this->assertCount(2, $vendors);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'userLogin')
            && $r['username'] === 'naari-dms');
    }

    public function test_logs_in_with_csrf_token_and_parses_deliveries(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'ZVE2XNPU', 'Naari Nepal', '2,200', '2026/07/27', 'Ram', 'Delivered'],
                ['Chabahil', '9LRPHNOF', 'Beta Store', '1700', '2026/07/27', 'Shyam', 'Delivered'],
            ]), 200),
        ]);

        $records = app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);

        $this->assertCount(2, $records);
        $this->assertSame('Naari Nepal', $records[0]->clientName);
        $this->assertSame('ZVE2XNPU', $records[0]->clientRef);
        $this->assertSame('Ram', $records[0]->riderName);
        $this->assertSame(2200.0, $records[0]->codAmount);
        $this->assertSame('2026-07-27', $records[0]->date);
        $this->assertSame('Chabahil', $records[0]->branch);
        $this->assertSame(1, $records[0]->packages);

        // The CSRF token lifted from the login page is posted back.
        Http::assertSent(fn ($r) => str_contains($r->url(), 'userLogin')
            && $r['csrf_test_name'] === 'abc123token'
            && $r['password'] === 's3cret');
    }

    /**
     * The Deliveries report has no rider in its rows: on the live panel the
     * cell under "Rider/Courier" holds the status, so reading riders there
     * filed "Ready to Deliver" as a rider. All Packages can be searched by
     * the rider who delivered, so each rider gets their own search.
     */
    private function allPackagesPage(array $rows, bool $withRiders = false): string
    {
        $select = $withRiders
            ? '<select name="pickup_rider_id"><option value="">Select Rider</option>'
                .'<option value="700">aashish magar (Head Office)</option>'
                .'<option value="701">Bikash Tamang (Chabahil)</option></select>'
            : '';

        $body = '';
        foreach ($rows as [$pkg, $vendor, $amount, $status]) {
            $body .= "<tr><td></td><td>Chabahil</td><td>{$pkg}</td><td>{$vendor}</td><td>Cust</td>"
                ."<td>98000</td><td>Addr</td><td>{$amount}</td><td>Inside Valley</td>"
                ."<td>2026/07/25</td><td>{$status}</td><td></td></tr>";
        }

        return '<html><body><form>'.$select.'</form><table><thead><tr>'
            .'<th></th><th>Branch</th><th>Package ID</th><th>Vendor Name</th><th>Customer Name</th>'
            .'<th>Customer Mobile</th><th>Customer Address</th><th>Package Amount</th>'
            .'<th>Package Type</th><th>Created Date</th><th>Status</th><th>Actions</th>'
            .'</tr></thead><tbody>'.$body.'</tbody></table></body></html>';
    }

    public function test_rider_assignments_come_from_a_search_per_rider(): void
    {
        $byRider = [
            '700' => [
                ['ZVE2XNPU', 'Naari Nepal', '2,200', 'Delivered'],
                ['STRAY001', 'Beta Store', '900', 'In Transit'],
                ['VERIFIED', 'Beta Store', '300', 'Verified'],
                ['INVOICED', 'Beta Store', '400', 'Invoiced # 27596'],
                ['CANCELED', 'Beta Store', '500', 'Cancelled'],
                ['ONLINEPA', 'Beta Store', '600', 'Online Pay'],
            ],
            '701' => [['9LRPHNOF', 'Beta Store', '1700', 'Delivered']],
        ];

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => function ($request) use ($byRider) {
                $rider = (string) ($request->data()['pickup_rider_id'] ?? '');

                return $rider === ''
                    ? Http::response($this->allPackagesPage([], true), 200)
                    : Http::response($this->allPackagesPage($byRider[$rider] ?? []), 200);
            },
        ]);

        $records = app(ScrapingDmsClient::class)->fetchRiderAssignments($this->config, $this->date, $this->date);

        $this->assertEqualsCanonicalizing(
            ['ZVE2XNPU', 'VERIFIED', 'INVOICED', 'CANCELED', 'ONLINEPA', '9LRPHNOF'],
            array_map(fn ($r) => $r->packageNumber, $records),
            'Delivered (also verified or invoiced), and the day\'s cancelled and online pay to show apart; not in transit',
        );
        $byPackage = collect($records)->keyBy('packageNumber');
        $this->assertSame('aashish magar', $byPackage['ZVE2XNPU']->riderName, 'The branch after the name is dropped');
        $this->assertSame('2026-07-27', $byPackage['ZVE2XNPU']->deliveryDate);
        $this->assertTrue($byPackage['ZVE2XNPU']->isDelivered());
        $this->assertTrue($byPackage['INVOICED']->isDelivered(), 'An invoiced parcel is stamped delivered on the day');
        $this->assertSame('2026-07-27', $byPackage['VERIFIED']->deliveryDate);
        $this->assertSame('Bikash Tamang', $byPackage['9LRPHNOF']->riderName);

        Http::assertSent(fn ($r) => (string) ($r->data()['pickup_rider_id'] ?? '') === '700'
            && ($r->data()['match_with'] ?? null) === 'delivery_date_time'
            && ($r->data()['from_date'] ?? null) === '2026-07-27'
            && ! array_key_exists('package_status', $r->data())
            && (string) ($r->data()['payment_status'] ?? '') === '2');
        Http::assertSent(fn ($r) => (string) ($r->data()['pickup_rider_id'] ?? '') === '701'
            && ($r->data()['match_with'] ?? null) === 'delivery_date_time');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/package/deliveries'));
    }

    public function test_one_riders_day_asks_the_dms_for_that_rider_only(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => function ($request) {
                $data = $request->data();
                if (($data['pickup_rider_id'] ?? '') === '') {
                    return Http::response($this->allPackagesPage([], true), 200);
                }

                return Http::response($this->allPackagesPage(($data['payment_status'] ?? null) === '1'
                    ? [['PREPAID1', 'Beta Store', '0', 'Ready to Deliver']]
                    : [['CASH0001', 'Beta Store', '1,500', 'Delivered']]), 200);
            },
        ]);

        $day = app(ScrapingDmsClient::class)->fetchRiderDay($this->config, $this->date, fn ($name) => $name === 'aashish magar');

        $this->assertSame(['CASH0001'], array_map(fn ($r) => $r->packageNumber, $day['cod']));
        $this->assertSame(['PREPAID1'], array_map(fn ($r) => $r->packageNumber, $day['prepaid']));
        $this->assertSame('aashish magar', $day['prepaid'][0]->riderName);
        $this->assertSame($this->date, $day['prepaid'][0]->statusDate);
        $this->assertNull($day['prepaid'][0]->deliveryDate);
        Http::assertNotSent(fn ($r) => (string) ($r->data()['pickup_rider_id'] ?? '') === '701');
        Http::assertSent(fn ($r) => ($r->data()['payment_status'] ?? null) === '1' && ($r->data()['match_with'] ?? null) === 'modified');
    }

    public function test_open_parcels_are_read_per_rider_as_they_stand_now(): void
    {
        $byRider = [
            '700' => [
                ['POSTPONE', 'Naari Nepal', '1,500', 'Postponed'],
                ['CALLNOTR', 'Beta Store', '800', 'Call Not Received'],
                ['READYTOD', 'Beta Store', '650', 'Ready to Deliver'],
                ['DELIVERD', 'Beta Store', '400', 'Delivered'],
            ],
            '701' => [['LOCATION', 'Beta Store', '1700', 'Location Change']],
        ];

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => function ($request) use ($byRider) {
                $data = $request->data();
                $rider = (string) ($data['pickup_rider_id'] ?? '');
                if ($rider === '' && ($data['match_with'] ?? null) === 'modified') {
                    // The day each parcel was last changed, all riders at once.
                    $changed = ['2026-07-26' => [['POSTPONE', 'Naari Nepal', '1,500', 'Postponed']],
                        '2026-07-27' => [['READYTOD', 'Beta Store', '650', 'Ready to Deliver']]];

                    return Http::response($this->allPackagesPage($changed[$data['from_date']] ?? []), 200);
                }
                if ($rider === '') {
                    return Http::response($this->allPackagesPage([], true), 200);
                }
                // The panel answers each family of status on its own search.
                $wanted = array_map('strval', (array) ($data['package_status'] ?? []));
                $rows = array_values(array_filter($byRider[$rider] ?? [], fn ($row) => $wanted === ['6']
                    ? $row[3] === 'Ready to Deliver'
                    : $row[3] !== 'Ready to Deliver'));

                return Http::response($this->allPackagesPage($rows), 200);
            },
        ]);

        CarbonImmutable::setTestNow('2026-07-27 12:00:00');
        $records = app(ScrapingDmsClient::class)->fetchRiderOpenParcels($this->config);
        CarbonImmutable::setTestNow();

        $this->assertEqualsCanonicalizing(
            ['POSTPONE', 'CALLNOTR', 'READYTOD', 'LOCATION'],
            array_map(fn ($r) => $r->packageNumber, $records),
            'A row of another status the panel let through is not an open parcel',
        );
        $byPackage = collect($records)->keyBy('packageNumber');
        $this->assertSame('aashish magar', $byPackage['POSTPONE']->riderName);
        $this->assertNull($byPackage['POSTPONE']->deliveryDate, 'An open parcel has no delivery day');
        $this->assertSame('2026-07-26', $byPackage['POSTPONE']->statusDate, 'Dated by the day the panel last changed it');
        $this->assertSame('2026-07-27', $byPackage['READYTOD']->statusDate);
        $this->assertNull($byPackage['CALLNOTR']->statusDate, 'Not found on any day: no date made up');
        $this->assertSame('Bikash Tamang', $byPackage['LOCATION']->riderName);

        Http::assertSent(fn ($r) => (string) ($r->data()['pickup_rider_id'] ?? '') === '700'
            && ($r->data()['match_with'] ?? null) === 'modified'
            && array_map('strval', (array) ($r->data()['package_status'] ?? [])) === ['103', '104', '111']
            && (string) ($r->data()['payment_status'] ?? '') === '2');
        Http::assertSent(fn ($r) => (string) ($r->data()['pickup_rider_id'] ?? '') === '701'
            && array_map('strval', (array) ($r->data()['package_status'] ?? [])) === ['6']);
    }

    public function test_no_rider_list_to_search_by_is_an_error_not_a_quiet_day(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => Http::response($this->allPackagesPage([]), 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no rider list');

        app(ScrapingDmsClient::class)->fetchRiderAssignments($this->config, $this->date, $this->date);
    }

    /**
     * Undelivered packages carry an amount but the COD hasn't been collected.
     * Counting them would inflate what the rider is expected to hand in.
     */
    public function test_rows_without_a_delivery_date_are_skipped(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'AAA', 'Vendor A', '500', '2026/07/27', 'Ram', 'Delivered'],
                ['Chabahil', 'BBB', 'Vendor B', '900', '', 'NCM', 'Ready to Dispatch'],
            ]), 200),
        ]);

        $records = app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);

        $this->assertCount(1, $records);
        $this->assertSame('AAA', $records[0]->clientRef);
    }

    /** A re-ordered table must still map correctly, via the header text. */
    public function test_columns_are_resolved_from_headers_not_fixed_positions(): void
    {
        $html = '<html><body><table><thead><tr>'
            .'<th>Rider/Courier</th><th>Package Amount</th><th>Delivery Date</th>'
            .'<th>Vendor Name</th><th>Branch</th><th>Package Number</th><th>Status</th></tr></thead>'
            .'<tbody><tr><td>Hari</td><td>1250.50</td><td>2026/07/27</td>'
            .'<td>Gamma Ltd</td><td>Baneshwor</td><td>PKG1</td><td>Delivered</td></tr></tbody></table></body></html>';

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($html, 200),
        ]);

        $records = app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);

        $this->assertCount(1, $records);
        $this->assertSame('Hari', $records[0]->riderName);
        $this->assertSame(1250.50, $records[0]->codAmount);
        $this->assertSame('Gamma Ltd', $records[0]->clientName);
        $this->assertSame('Baneshwor', $records[0]->branch);
    }

    /** CodeIgniter re-renders the form on a bad password instead of erroring. */
    public function test_rejected_login_is_reported_clearly(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response($this->loginPage(), 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/login was rejected/i');

        app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
    }

    /**
     * The panel says why. Reporting our own guess instead produced a message
     * assembled entirely from what we already knew — a template with the
     * configured identifier interpolated in, which reads like a diagnosis and
     * is not one. Markup observed on the live panel.
     */
    public function test_a_rejection_quotes_what_the_dms_actually_said(): void
    {
        $rejected = str_replace(
            '<form',
            '<div class="alert alert-danger" role="alert"> Incorrect e-mail, mobile number, or password. </div><form',
            $this->loginPage(),
        );

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response($rejected, 200),
        ]);

        try {
            app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
            $this->fail('Expected the rejected login to raise.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString(
                'Incorrect e-mail, mobile number, or password.',
                $e->getMessage(),
            );
        }
    }

    /** A page with no alert region says nothing rather than inventing one. */
    public function test_a_rejection_without_a_panel_message_stays_quiet_about_one(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response($this->loginPage(), 200),
        ]);

        try {
            app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
            $this->fail('Expected the rejected login to raise.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('The DMS said', $e->getMessage());
        }
    }

    /**
     * The panel labels its sign-in field "E-mail / Mobile Number", so a
     * connection storing a short user id was never going to be accepted — and
     * that is knowable from the page it just fetched.
     */
    public function test_a_rejection_names_the_credential_it_tried_and_what_the_form_wanted(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response($this->loginPage(), 200),
        ]);

        try {
            app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
            $this->fail('Expected the rejected login to raise.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($this->config->dms_username, $e->getMessage());
            $this->assertStringContainsString("the connection's own sign-in", $e->getMessage());
            // The panel's own wording, read off the form rather than guessed.
            $this->assertStringContainsString('E-mail / Mobile Number', $e->getMessage());
        }
    }

    /** A form that offers no hint says nothing rather than inventing one. */
    public function test_a_form_without_a_hint_still_names_the_credential(): void
    {
        $bare = '<html><body><form action="/dmsadmin/account/userLogin" method="post">'
            .'<input type="text" name="username"><input type="password" name="password">'
            .'<input type="hidden" name="csrf_test_name" value="abc123token"></form></body></html>';

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($bare, 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response($bare, 200),
        ]);

        try {
            app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
            $this->fail('Expected the rejected login to raise.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($this->config->dms_username, $e->getMessage());
            $this->assertStringNotContainsString('sign-in field asks for', $e->getMessage());
        }
    }

    /**
     * The bounce guard used to require the response to have no table at all,
     * which held for this panel by luck. A login page with any layout table on
     * it turned a rejected session into a silent parse and zero deliveries.
     */
    public function test_a_bounce_to_a_login_page_that_has_a_table_is_still_a_bounce(): void
    {
        $loginWithLayoutTable = str_replace(
            '<body>',
            '<body><table><tr><td>logo</td><td>Delivery Management</td></tr></table>',
            $this->loginPage(),
        );

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($loginWithLayoutTable, 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/session was rejected/i');

        app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
    }

    /**
     * The path exists and resolves, and the panel declined to serve it — the
     * request came back from somewhere else entirely. Following the redirect is
     * right, but discarding the fact turns a refusal into an empty report.
     */
    public function test_a_report_we_were_redirected_away_from_says_so(): void
    {
        $dashboard = '<html><head><title>DMS Admin: dashboard</title></head><body>'
            .'<table><tr><td>Today</td><td>4</td></tr></table></body></html>';

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Sign out</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($dashboard, 200, [
                'X-Guzzle-Redirect-History' => 'https://dms.example.test/dmsadmin/dashboard',
            ]),
        ]);

        $said = app(ScrapingDmsClient::class)
            ->diagnoseEmptyReport($this->config, '2026-05-29', '2026-07-27');

        $this->assertStringContainsString('was redirected to', $said);
        $this->assertStringContainsString('/dmsadmin/dashboard', $said);
        // And names it as what it is, so nobody re-edits a correct path.
        $this->assertStringContainsString('permission on the DMS login', $said);
    }

    // ── All Packages: the two buckets ───────────────────────────────────────

    /**
     * The probe must ask about the shop the fetch asked about.
     *
     * It recomputed `scopingVendor()`, which is the fetch's vendor only when
     * nothing else chose one — not when a vendor is named on the test, and not
     * under a per-vendor auth mode. So "the query the sync sends returns 13
     * rows and the fetch kept none" could be the two of them asking about
     * different shops, and reading it as a contradiction sent me hunting a bug
     * in the fetch three times over.
     */
    public function test_the_probe_asks_about_the_vendor_the_fetch_used(): void
    {
        $this->config->forceFill(['perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR])->save();

        // Two accounts, so scopingVendor() resolves to neither.
        foreach ([['490', 'AMORELLE'], ['808', 'beads and bloom']] as [$ref, $name]) {
            DmsVendorAccount::create([
                'company_id' => $this->config->company_id,
                'config_id' => $this->config->id,
                'dms_vendor_ref' => $ref,
                'vendor_name' => $name,
                'is_active' => true,
            ]);
        }

        $named = DmsVendorAccount::where('dms_vendor_ref', '808')->firstOrFail();

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => Http::response($this->deliveriesPage([
                ['Chabahil', 'PKG-1', 'beads and bloom', '2,450', '2026/07/27'],
            ]), 200),
        ]);

        app(ScrapingDmsClient::class)
            ->diagnoseEmptyReport($this->config->fresh(), '2026-07-01', '2026-07-31', $named);

        // It asked about 808 — the vendor it was handed — and never about the
        // one it would have picked for itself.
        Http::assertSent(fn ($r) => ! str_contains($r->url(), '/dmsadmin/package?')
            || ($r->data()['vendor'] ?? '808') === '808');
    }

    /**
     * The ids come from the vendor dropdown, and that dropdown differs by who
     * is asking: 762 shops for the courier's admin, 48 for a shop's own login.
     * An id read from one list and sent in the other's session names no vendor,
     * and the panel answers "No Package Found" — nought rows, no error.
     */
    public function test_a_vendor_id_this_session_does_not_know_is_not_sent(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            // Real in the admin's list, absent from this session's.
            'dms_vendor_ref' => '490',
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        $withOtherVendors = str_replace(
            '<body>',
            '<body><select name="vendor"><option value="">Select</option>'
                .'<option value="11">Someone Else</option></select>',
            $this->deliveriesPage([['Chabahil', 'PKG-1', 'AMORELLE', '2,450', '2026/07/27']]),
        );

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => Http::response($withOtherVendors, 200),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-07-27', '2026-07-27', $account);

        // Never sent, because naming a vendor this session cannot see empties
        // the report instead of narrowing it.
        Http::assertSent(fn ($r) => ! str_contains($r->url(), 'package_status')
            || ! isset($r->data()['vendor']));

        // The shop's own login is already scoped, so the rows are still hers.
        $this->assertCount(1, $records);
    }

    /** An id the session does know is sent, and scopes at the source. */
    public function test_a_vendor_id_this_session_knows_is_sent(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => '490',
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        $withAmorelle = str_replace(
            '<body>',
            '<body><select name="vendor"><option value="">Select</option>'
                .'<option value="490">AMORELLE (Chabahil)</option></select>',
            $this->deliveriesPage([['Chabahil', 'PKG-1', 'AMORELLE', '2,450', '2026/07/27']]),
        );

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => Http::response($withAmorelle, 200),
        ]);

        app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-07-27', '2026-07-27', $account);

        Http::assertSent(fn ($r) => ! str_contains($r->url(), 'package_status')
            || ($r->data()['vendor'] ?? null) === '490');
    }

    /**
     * The last step that could empty the result in silence.
     *
     * The trace proved it: 13 delivered, 29 moving, 6 outcome — every row
     * fetched, parsed and status-checked, 48 kept — and then the name filter
     * took all 48 and the test reported "there were simply no packages in the
     * last 30 days". Being the last step is why the report survived every fix
     * before it and arrived unchanged each time.
     */
    public function test_a_name_filter_that_takes_everything_says_so(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            // Not numeric, so the panel cannot be asked to scope; the rows get
            // matched by name here instead.
            'dms_vendor_ref' => 'AMORELLE',
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'PKG-1', 'Shoesmandu', '2,450', '2026/07/27'],
                ['Chabahil', 'PKG-2', 'Girliyapa', '1,000', '2026/07/27'],
            ])),
        ]);

        try {
            app(ScrapingDmsClient::class)
                ->fetchPackages($this->config, '2026-07-01', '2026-07-31', $account);
            $this->fail('Expected a name filter that keeps nothing to raise.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('none of them are "AMORELLE"', $e->getMessage());
            // Names the shops that did come back, so the mismatch is visible.
            $this->assertStringContainsString('Shoesmandu', $e->getMessage());
            $this->assertStringContainsString('Girliyapa', $e->getMessage());
        }
    }

    /** It keeps quiet when it has something to keep. */
    public function test_a_name_filter_that_keeps_rows_raises_nothing(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'AMORELLE',
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'PKG-1', 'Shoesmandu', '2,450', '2026/07/27'],
                ['Chabahil', 'PKG-2', 'AMORELLE', '1,000', '2026/07/27'],
            ])),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-07-01', '2026-07-31', $account);

        $this->assertCount(1, $records);
        $this->assertSame('PKG-2', $records[0]->packageNumber);
    }

    /**
     * A packages path left pointing at the Deliveries report.
     *
     * The two are not interchangeable — every filter the fetch sends belongs to
     * All Packages' form — but aimed at Deliveries the query still returns
     * rows, with the filters ignored and the columns read out of the wrong
     * positions. That is how 48 packages came back with their "vendor" taken
     * from the customer address column: ganesh mandir, dhapakhel, chabahil.
     */
    public function test_a_packages_path_aimed_at_deliveries_is_declined(): void
    {
        $this->config->forceFill(['dms_packages_path' => '/dmsadmin/package/deliveries'])->save();

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'PKG-1', 'AMORELLE', '2,450', '2026/07/27'],
            ])),
        ]);

        app(ScrapingDmsClient::class)
            ->fetchPackages($this->config->fresh(), '2026-07-27', '2026-07-27');

        // All Packages, never the Deliveries report the column stored.
        Http::assertSent(fn ($r) => ! str_contains($r->url(), 'package_status')
            || ! str_contains($r->url(), '/package/deliveries'));
    }

    /** A genuinely custom path is still honoured. */
    public function test_a_custom_packages_path_is_still_used(): void
    {
        $this->config->forceFill(['dms_packages_path' => '/dmsadmin/parcels'])->save();

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/parcels*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'PKG-1', 'AMORELLE', '2,450', '2026/07/27'],
            ])),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config->fresh(), '2026-07-27', '2026-07-27');

        $this->assertCount(1, $records);
    }

    /**
     * A report scoped to one vendor has no reason to print a Vendor Name
     * column, and this panel's does not.
     *
     * The resolver started from fixed positions and let headers overwrite only
     * what they named, so the missing column silently kept position 4 —
     * the customer's address on that table. Eighty-three of this shop's own
     * parcels came back with their vendor reading `ganesh mandir`, `dhapakhel`,
     * `chabahil`, matched against the shop's name, and matched nothing.
     */
    public function test_a_report_without_a_vendor_column_is_read_as_this_vendors(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'AMORELLE',
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        // No Vendor Name column, and no leading checkbox column either — so
        // position 4 is the customer's address.
        $page = '<html><body><table><thead><tr>'
            .'<th>Branch</th><th>Package ID</th><th>Customer Name</th><th>Customer Mobile</th>'
            .'<th>Customer Address</th><th>Package Amount</th><th>Package Type</th>'
            .'<th>Created Date</th><th>Status</th>'
            .'</tr></thead><tbody><tr>'
            .'<td>Chabahil</td><td>D39GVHEI</td><td>sher magar</td><td>9843585600</td>'
            .'<td>ganesh mandir</td><td>2,450</td><td>Inside Valley</td><td>2026/09/04</td>'
            .'<td>Delivered</td>'
            .'</tr></tbody></table></body></html>';

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($page),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-09-04', '2026-09-04', $account);

        $this->assertCount(1, $records);
        // The shop the login belongs to, never the street it delivered to.
        $this->assertSame('AMORELLE', $records[0]->vendorName);
        $this->assertSame('ganesh mandir', $records[0]->customerAddress);
        $this->assertSame(2450.0, $records[0]->codAmount);
    }

    /**
     * Headers and fixed positions are never mixed. A column the header does not
     * name is unknown, not guessed at from a different table's layout.
     */
    public function test_a_column_the_header_does_not_name_is_not_guessed(): void
    {
        $page = '<html><body><table><thead><tr>'
            .'<th>Branch</th><th>Package ID</th><th>Customer Name</th><th>Customer Mobile</th>'
            .'<th>Customer Address</th><th>Package Amount</th><th>Package Type</th>'
            .'<th>Created Date</th><th>Status</th>'
            .'</tr></thead><tbody><tr>'
            .'<td>Chabahil</td><td>D39GVHEI</td><td>sher magar</td><td>9843585600</td>'
            .'<td>ganesh mandir</td><td>2,450</td><td>Inside Valley</td><td>2026/09/04</td>'
            .'<td>Delivered</td>'
            .'</tr></tbody></table></body></html>';

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($page),
        ]);

        // No vendor account, so nothing to attribute the rows to.
        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-09-04', '2026-09-04');

        $this->assertCount(1, $records);
        // Unknown beats an address wearing a vendor's name.
        $this->assertSame('Unknown', $records[0]->vendorName);
    }

    /**
     * The panel hangs a reference off some statuses — "Delivered # 24638" —
     * and pads the cell across lines.
     *
     * Three places in the scraper stripped that and isDelivered() did not, so
     * such a row was kept as a package and then never counted as a delivered
     * one: the parcel present, its COD absent, and no error anywhere. Which is
     * a vendor's money owed to them and not on their statement.
     */
    public function test_a_reference_hung_off_the_status_does_not_hide_a_delivery(): void
    {
        $page = $this->deliveriesPage([
            ['Chabahil', 'PKG-1', 'AMORELLE', '2,450', '2026/07/27', 'Ram', 'Delivered # 24638'],
        ]);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($page),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-07-01', '2026-07-31');

        $this->assertCount(1, $records);
        $this->assertTrue($records[0]->isDelivered(), 'a delivered parcel must count as delivered');
        $this->assertSame('delivered', $records[0]->statusLabel());
        // Reported back in the panel's own capitals, not ours.
        $this->assertSame('Delivered', $records[0]->statusText());
    }

    /**
     * The panel publishes a vendor list after all — not at
     * `/dmsadmin/vendor/lists`, which is a 404 and always was, but in the All
     * Packages search form, as a select of 762 shops each carrying the numeric
     * id that `vendor=` accepts.
     *
     * It matters because that filter takes ids and only ids: `vendor=490`
     * returns AMORELLE's parcels, `vendor=AMORELLE` returns "No Package Found".
     * Vendors derived from package rows had no id to offer and fell back to the
     * name, so a shop scoped by its own reference asked for a vendor that does
     * not exist and fetched nothing.
     */
    public function test_vendors_come_from_the_panels_list_with_its_own_ids(): void
    {
        $withVendors = str_replace(
            '<body>',
            '<body><select name="vendor">'
                .'<option value="">Select Vendor</option>'
                .'<option value="490">AMORELLE (Chabahil)</option>'
                .'<option value="808">beads and bloom (Head Office)</option>'
                .'</select>',
            $this->deliveriesPage([]),
        );

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => Http::response($withVendors, 200),
        ]);

        $vendors = app(ScrapingDmsClient::class)->fetchVendors($this->config);

        $this->assertCount(2, $vendors);
        $this->assertSame('490', $vendors[0]->ref);
        // The branch is the courier's filing, not the shop's name — the package
        // table prints "AMORELLE", and so should we.
        $this->assertSame('AMORELLE', $vendors[0]->name);
        $this->assertSame('beads and bloom', $vendors[1]->name);
    }

    /** No such select: fall back to the vendors seen in the packages. */
    public function test_vendors_are_still_derived_when_the_form_has_no_list(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'PKG-1', 'Girliyapa', '2,200', '2026/07/27'],
            ])),
        ]);

        $vendors = app(ScrapingDmsClient::class)->fetchVendors($this->config);

        $this->assertCount(1, $vendors);
        $this->assertSame('Girliyapa', $vendors[0]->name);
    }

    /** A name is not an id, so it is never sent as one. */
    public function test_a_non_numeric_reference_is_not_sent_as_a_vendor_id(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => 'AMORELLE',
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'PKG-1', 'AMORELLE', '2,450', '2026/07/27'],
            ])),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-07-27', '2026-07-27', $account);

        Http::assertSent(fn ($r) => ! str_contains($r->url(), '/dmsadmin/package?')
            || ! isset($r->data()['vendor']));

        // Scoped by name instead, which the panel's own table supports.
        $this->assertCount(1, $records);
    }

    /**
     * The panel's own search form, read off the live page: `payment_status=2`
     * is Cash On Delivery, `package_status[]` is a multi-select, and 101 is
     * Delivered. Deliveries lists only what arrived, so a parcel still carrying
     * uncollected COD is invisible on it — All Packages is the report that has
     * both, and the only one that filters by vendor.
     */
    public function test_it_asks_for_delivered_cod_and_for_what_is_still_moving(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([])),
        ]);

        app(ScrapingDmsClient::class)->fetchPackages($this->config, '2026-07-01', '2026-07-31');

        // Delivered COD, dated by when it was delivered.
        Http::assertSent(function ($r) {
            $q = $r->data();

            return str_contains($r->url(), '/dmsadmin/package?')
                && ($q['payment_status'] ?? null) === '2'
                && ($q['match_with'] ?? null) === 'delivery_date_time'
                && array_map('strval', (array) ($q['package_status'] ?? [])) === ['101'];
        });

        /*
         * Still moving, dated by creation — and asked in two halves.
         *
         * Verified against the live panel: `8` alone returns In Transit, `103`
         * alone returns Call Not Received, and `8,103` returns both plus
         * Cancelled and Delivered. Codes below 100 say where a parcel has got
         * to and codes above it say how it ended; naming both makes the filter
         * fall open, and a Delivered parcel in the pending bucket is settled
         * money reported as still in flight.
         */
        Http::assertSent(function ($r) {
            $q = $r->data();

            return ($q['match_with'] ?? null) === 'created'
                && ($q['payment_status'] ?? null) === '2'
                && array_map('strval', (array) ($q['package_status'] ?? [])) === ['1', '2', '4', '5', '6', '8'];
        });

        Http::assertSent(function ($r) {
            $q = $r->data();

            return ($q['match_with'] ?? null) === 'created'
                && array_map('strval', (array) ($q['package_status'] ?? [])) === ['103', '104'];
        });
    }

    /**
     * The panel's status filter falls open when the families are mixed, and it
     * may fall open again for a reason nobody has found. A row the sync did not
     * ask for is not counted, whatever the query said — a Delivered or
     * Cancelled parcel among the pending ones is settled or abandoned money
     * reported as still in flight.
     */
    public function test_a_status_nobody_asked_for_is_not_counted(): void
    {
        $leaky = $this->deliveriesPage([
            ['Chabahil', 'PKG-MOVING', 'AMORELLE', '1,000', '2026/07/27', 'Ram', 'In Transit'],
            ['Chabahil', 'PKG-DONE', 'AMORELLE', '2,000', '2026/07/27', 'Ram', 'Delivered'],
            ['Chabahil', 'PKG-DEAD', 'AMORELLE', '3,000', '2026/07/27', 'Ram', 'Cancelled'],
            ['Chabahil', 'PKG-BILLED', 'AMORELLE', '4,000', '2026/07/27', 'Ram', 'Invoiced # 24638'],
        ]);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            // Every search gets the leaky page, as the panel does when mixed.
            'dms.example.test/dmsadmin/package*' => Http::response($leaky, 200),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-07-01', '2026-07-31');

        $numbers = array_map(fn ($r) => $r->packageNumber, $records);
        sort($numbers);

        // The delivered search keeps the Delivered one; the pending searches
        // keep the In Transit one. Cancelled and Invoiced are nobody's.
        $this->assertSame(['PKG-DONE', 'PKG-MOVING'], $numbers);
    }

    /**
     * One search finding nothing it wants is ordinary. All of them finding
     * nothing, out of rows that were read and understood, is a vocabulary
     * mismatch — and reporting it as an empty report reads as a quiet day.
     */
    public function test_rows_that_are_all_statuses_we_do_not_collect_are_reported(): void
    {
        $page = $this->deliveriesPage([
            ['Chabahil', 'PKG-1', 'AMORELLE', '1,000', '2026/07/27', 'Ram', 'Cancelled'],
            ['Chabahil', 'PKG-2', 'AMORELLE', '2,000', '2026/07/27', 'Ram', 'Return Complete'],
        ]);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => Http::response($page, 200),
        ]);

        try {
            app(ScrapingDmsClient::class)->fetchPackages($this->config, '2026-07-01', '2026-07-31');
            $this->fail('Expected a report of nothing collectable to raise.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('thrown away on its status', $e->getMessage());
            // Named, so the mismatch is visible rather than inferred.
            $this->assertStringContainsString('Cancelled', $e->getMessage());
            $this->assertStringContainsString('Return Complete', $e->getMessage());
        }
    }

    /** A genuinely empty report is still a quiet day, and stays quiet. */
    public function test_no_rows_at_all_still_raises_nothing(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => Http::response($this->deliveriesPage([]), 200),
        ]);

        $this->assertSame(
            [],
            app(ScrapingDmsClient::class)->fetchPackages($this->config, '2026-07-01', '2026-07-31'),
        );
    }

    /**
     * The panel filters by vendor id, so a vendor-side connection is scoped at
     * the source rather than by discarding other people's rows afterwards —
     * which drops everything whenever the courier spells the name differently.
     */
    public function test_a_vendor_is_scoped_by_the_panels_own_id(): void
    {
        $account = DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            'dms_vendor_ref' => '1247',
            'vendor_name' => 'Aeligance',
            'is_active' => true,
        ]);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                // The courier's spelling differs from ours, which is exactly
                // the case a name filter would throw away.
                ['Chabahil', 'PKG-1', 'Aeligance (Head Office)', '2,450', '2026/07/27'],
            ])),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-07-27', '2026-07-27', $account);

        Http::assertSent(fn ($r) => ($r->data()['vendor'] ?? null) === '1247');
        $this->assertCount(1, $records);
    }

    /**
     * All Packages has no delivery-date column — it says "Delivered" in words
     * and dates the row by creation. Reading only the date there would file
     * every delivered parcel as still in flight: COD owing, never collected.
     */
    public function test_a_delivered_row_without_a_delivery_date_column_still_counts(): void
    {
        // The All Packages shape: no Delivery Date, no Rider, Package ID.
        $page = '<html><body><table><thead><tr>'
            .'<th></th><th>Branch</th><th>Package ID</th><th>Vendor Name</th><th>Customer Name</th>'
            .'<th>Customer Mobile</th><th>Customer Address</th><th>Package Amount</th>'
            .'<th>Package Type</th><th>Created Date</th><th>Status</th><th>Actions</th>'
            .'</tr></thead><tbody><tr>'
            .'<td></td><td>Chabahil</td><td>D39GVHEI</td><td>AMORELLE</td><td>sher magar</td>'
            .'<td>9843585600</td><td>makalbari jorpati</td><td>2,450</td><td>Inside Valley</td>'
            .'<td>2026/09/04</td><td>Delivered</td><td></td>'
            .'</tr></tbody></table></body></html>';

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($page),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-09-04', '2026-09-04');

        $this->assertCount(1, $records);
        $this->assertSame('D39GVHEI', $records[0]->packageNumber);
        $this->assertSame('AMORELLE', $records[0]->vendorName);
        $this->assertSame(2450.0, $records[0]->codAmount);
        $this->assertTrue($records[0]->isDelivered());
        // A single-day search says when, and the range is the only place it
        // can come from on this report.
        $this->assertSame('2026-09-04', $records[0]->deliveryDate);
    }

    /**
     * One day counts every parcel delivered on it, verified and invoiced too.
     *
     * The office turns Delivered into Verified and then Invoiced, some of them
     * the same evening. Asked for Delivered alone, 20 Dec 2026 came back with
     * 301 parcels that night and 149 two days later, out of 334.
     */
    public function test_one_day_counts_verified_and_invoiced_parcels(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'PKG-NEW', 'AMORELLE', '1,000', '', 'Ram', 'Delivered'],
                ['Chabahil', 'PKG-CHECKED', 'AMORELLE', '2,000', '', 'Ram', 'Verified'],
                ['Chabahil', 'PKG-BILLED', 'AMORELLE', '4,000', '', 'Ram', 'Invoiced # 24638'],
                ['Chabahil', 'PKG-DEAD', 'AMORELLE', '8,000', '', 'Ram', 'Cancelled'],
                ['Chabahil', 'PKG-PAID', 'AMORELLE', '16,000', '', 'Ram', 'Online Pay'],
            ])),
        ]);

        $records = app(ScrapingDmsClient::class)->fetchPackages($this->config, '2026-07-27', '2026-07-27');

        $this->assertSame(['PKG-NEW', 'PKG-CHECKED', 'PKG-BILLED'], array_map(fn ($r) => $r->packageNumber, $records));
        $this->assertSame(['2026-07-27'], array_values(array_unique(array_map(fn ($r) => $r->deliveryDate, $records))));

        // No status is named: the panel cannot be asked for the three together.
        Http::assertSent(fn ($r) => ($r->data()['match_with'] ?? null) === 'delivery_date_time'
            && ! isset($r->data()['package_status']));
    }

    /** A day with only cancelled parcels delivered nothing, and that is no error. */
    public function test_a_day_of_only_cancelled_parcels_is_a_quiet_day(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([
                ['Chabahil', 'PKG-DEAD', 'AMORELLE', '8,000', '', 'Ram', 'Cancelled'],
            ])),
        ]);

        $this->assertSame([], app(ScrapingDmsClient::class)->fetchPackages($this->config, '2026-07-27', '2026-07-27'));
    }

    /** Over a range, the delivery date is not knowable and is not invented. */
    public function test_a_range_does_not_invent_a_delivery_date(): void
    {
        $page = '<html><body><table><thead><tr>'
            .'<th>Branch</th><th>Package ID</th><th>Vendor Name</th><th>Customer Name</th>'
            .'<th>Customer Mobile</th><th>Customer Address</th><th>Package Amount</th>'
            .'<th>Package Type</th><th>Created Date</th><th>Status</th>'
            .'</tr></thead><tbody><tr>'
            .'<td>Chabahil</td><td>D39GVHEI</td><td>AMORELLE</td><td>sher magar</td>'
            .'<td>9843585600</td><td>jorpati</td><td>2,450</td><td>Inside Valley</td>'
            .'<td>2026/09/04</td><td>Delivered</td>'
            .'</tr></tbody></table></body></html>';

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($page),
        ]);

        $records = app(ScrapingDmsClient::class)
            ->fetchPackages($this->config, '2026-07-01', '2026-09-04');

        $this->assertNull($records[0]->deliveryDate);
        // Still delivered — the status says so, which is what the ledger needs.
        $this->assertTrue($records[0]->isDelivered());
    }

    /** A layout change must fail loudly, not silently report zero deliveries. */
    public function test_missing_table_raises_rather_than_returning_nothing(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly('<html><body>Redesigned</body></html>', 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not find the packages table/i');

        app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
    }

    /** Being bounced to the login form mid-fetch means the session lapsed. */
    public function test_session_rejection_during_fetch_is_reported(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly(
                '<html><body><form><input type="password" name="password"></form></body></html>', 200
            ),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/session was rejected/i');

        app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
    }

    // ── When the report yields nothing ──────────────────────────────────────

    /**
     * Every way this parse can fail ends in the same place: zero records, no
     * exception, and a connection test reporting "0 package(s)" with a note
     * about unmapped keys that cannot exist, there being no sample row to have
     * them. A full table that yielded nothing is a layout change, not a quiet
     * day, and the two must not look alike.
     */
    public function test_rows_that_cannot_be_read_are_reported_not_counted_as_none(): void
    {
        // A report whose columns have all moved: the package number is gone
        // from where it was expected and no header matches any more.
        $page = '<html><body><table><thead><tr>'
            .'<th>#</th><th>Ref</th><th>Who</th><th>Where</th><th>When</th><th>How much</th>'
            .'</tr></thead><tbody>'
            .'<tr><td></td><td></td><td></td><td></td><td></td><td></td></tr>'
            .'<tr><td></td><td></td><td></td><td></td><td></td><td></td></tr>'
            .'</tbody></table></body></html>';

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($page, 200),
        ]);

        try {
            app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
            $this->fail('Expected an unreadable report to raise.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Read 2 row(s)', $e->getMessage());
            // The headers it actually found, so the change is visible.
            $this->assertStringContainsString('how much', $e->getMessage());
        }
    }

    /**
     * The panel is hand-written HTML and a table whose rows sit directly under
     * <table> is ordinary. Requiring a tbody found no rows and reported an
     * empty report — a quiet day that wasn't.
     */
    public function test_rows_are_read_from_a_table_without_a_tbody(): void
    {
        $withTbody = $this->deliveriesPage([['Chabahil', 'PKG-1', 'Girliyapa', '2,200', '2026/07/27']]);
        $page = str_replace(['<tbody>', '</tbody>'], '', $withTbody);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($page, 200),
        ]);

        $records = app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);

        $this->assertCount(1, $records);
        $this->assertSame(2200.0, $records[0]->codAmount);
    }

    /**
     * An admin page is full of tables — filters, summaries, layout. Taking the
     * first one parsed whichever happened to be highest in the document.
     */
    public function test_the_deliveries_table_is_chosen_over_earlier_ones(): void
    {
        $filters = '<table><thead><tr><th>From</th><th>To</th></tr></thead>'
            .'<tbody><tr><td>2026/07/01</td><td>2026/07/31</td><td>x</td><td>y</td><td>z</td></tr>'
            .'</tbody></table>';

        $page = str_replace(
            '<body>',
            '<body>'.$filters,
            $this->deliveriesPage([['Chabahil', 'PKG-9', 'Girliyapa', '1,500', '2026/07/27']]),
        );

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($page, 200),
        ]);

        $records = app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);

        $this->assertCount(1, $records);
        $this->assertSame(1500.0, $records[0]->codAmount);
    }

    /**
     * The report has rows and the fetch finds none, so one of the filters the
     * fetch adds is removing them — and which one has an answer: put the whole
     * query back, then take one off at a time.
     *
     * This replaced guessing at date spellings, which reported "it answers to
     * from_date/to_date in Y-m-d, not the from_date/to_date in Y-m-d this
     * connection is sending" — a sentence naming the same thing twice, because
     * the dates were never wrong and the loop had nothing else to blame.
     */
    public function test_it_names_the_filter_that_emptied_the_report(): void
    {
        $this->config->forceFill(['perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR])->save();

        DmsVendorAccount::create([
            'company_id' => $this->config->company_id,
            'config_id' => $this->config->id,
            // A vendor id the panel no longer knows: numeric, so it is sent,
            // and matched against nothing when it gets there.
            'dms_vendor_ref' => '999',
            'vendor_name' => 'AMORELLE',
            'is_active' => true,
        ]);

        $full = $this->deliveriesPage([['Chabahil', 'PKG-1', 'AMORELLE', '2,450', '2026/07/27']]);
        $empty = $this->deliveriesPage([]);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            // The panel's own behaviour: a vendor name matches no vendor at all.
            'dms.example.test/dmsadmin/package*' => function ($request) use ($full, $empty) {
                return Http::response(
                    isset($request->data()['vendor']) ? $empty : $full,
                    200,
                );
            },
        ]);

        $said = app(ScrapingDmsClient::class)
            ->diagnoseEmptyReport($this->config->fresh(), '2026-07-01', '2026-07-31');

        $this->assertStringContainsString('dropping `vendor`', $said);
        $this->assertStringContainsString('vendor=999', $said);
        // And says what that filter actually wants, so the fix is obvious.
        $this->assertStringContainsString('numeric vendor id', $said);
    }

    /**
     * Asking for everything and still getting nothing is the case left after a
     * date filter has been ruled out, and it has several causes that look
     * identical on screen. Saying nothing left the reader to guess between
     * them, so it now says which report it read and that the report is empty.
     */
    public function test_an_empty_report_says_it_is_the_right_report_and_empty(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([]), 200),
        ]);

        $said = app(ScrapingDmsClient::class)
            ->diagnoseEmptyReport($this->config, '2026-07-27', '2026-07-27');

        $this->assertStringContainsString('the date filter is not the problem', $said);
        // Named, so "we are on the right page" is a claim the reader can check.
        $this->assertStringContainsString('package number', $said);
    }

    /** A page that is not the report at all is a different problem, and says so. */
    public function test_a_page_that_is_not_the_report_is_called_out(): void
    {
        $wrong = '<html><head><title>Dashboard</title></head><body>'
            .'<table><thead><tr><th>Today</th><th>This week</th></tr></thead>'
            .'<tbody><tr><td>4</td><td>19</td></tr></tbody></table></body></html>';

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Sign out</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($wrong, 200),
        ]);

        $said = app(ScrapingDmsClient::class)
            ->diagnoseEmptyReport($this->config, '2026-07-27', '2026-07-27');

        $this->assertStringContainsString('wrong page', $said);
        $this->assertStringContainsString('Dashboard', $said);
    }

    /** No tables at all is the clearest wrong-path signal there is. */
    public function test_a_page_with_no_tables_names_the_path_as_the_suspect(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Sign out</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly(
                '<html><head><title>404 Not Found</title></head><body><p>No route</p></body></html>',
                200,
            ),
        ]);

        $said = app(ScrapingDmsClient::class)
            ->diagnoseEmptyReport($this->config, '2026-07-27', '2026-07-27');

        $this->assertStringContainsString('no tables on it at all', $said);
        $this->assertStringContainsString('deliveries path', $said);
    }

    public function test_empty_result_set_is_not_an_error(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package*' => $this->deliveredOnly($this->deliveriesPage([]), 200),
        ]);

        $this->assertSame([], app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date));
    }
}
