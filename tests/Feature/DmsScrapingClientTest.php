<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($this->deliveriesPage([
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($this->deliveriesPage([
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($this->deliveriesPage([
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
     * Undelivered packages carry an amount but the COD hasn't been collected.
     * Counting them would inflate what the rider is expected to hand in.
     */
    public function test_rows_without_a_delivery_date_are_skipped(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($this->deliveriesPage([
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($html, 200),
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($loginWithLayoutTable, 200),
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($dashboard, 200, [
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

    /** A layout change must fail loudly, not silently report zero deliveries. */
    public function test_missing_table_raises_rather_than_returning_nothing(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response('<html><body>Redesigned</body></html>', 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not find the deliveries table/i');

        app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);
    }

    /** Being bounced to the login form mid-fetch means the session lapsed. */
    public function test_session_rejection_during_fetch_is_reported(): void
    {
        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response(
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($page, 200),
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($page, 200),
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($page, 200),
        ]);

        $records = app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date);

        $this->assertCount(1, $records);
        $this->assertSame(1500.0, $records[0]->codAmount);
    }

    /**
     * A day with no deliveries and a filter that matches nothing are the same
     * screen — "0 package(s)" — and only one is worth acting on. Asking the
     * report what it holds unfiltered separates them.
     */
    public function test_an_empty_result_says_so_when_the_filter_is_what_emptied_it(): void
    {
        $full = $this->deliveriesPage([['Chabahil', 'PKG-1', 'Girliyapa', '2,200', '2026/07/27']]);
        $empty = $this->deliveriesPage([]);

        Http::fake([
            'dms.example.test/dmsadmin/login' => Http::response($this->loginPage(), 200),
            'dms.example.test/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>', 200),
            // The panel answers a Y/m/d range, and nothing else.
            'dms.example.test/dmsadmin/package/deliveries*' => function ($request) use ($full, $empty) {
                $q = $request->data();
                $unfiltered = ! isset($q['from_date']) && ! isset($q['fromdate'])
                    && ! isset($q['date_from']) && ! isset($q['start_date']);

                if ($unfiltered) {
                    return Http::response($full, 200);
                }

                return Http::response(
                    ($q['from_date'] ?? null) === '2026/07/27' ? $full : $empty,
                    200,
                );
            },
        ]);

        $said = app(ScrapingDmsClient::class)
            ->diagnoseEmptyReport($this->config, '2026-07-27', '2026-07-27');

        $this->assertStringContainsString('the date filter is what removed them', $said);
        $this->assertStringContainsString('Y/m/d', $said);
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($this->deliveriesPage([]), 200),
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($wrong, 200),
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response(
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
            'dms.example.test/dmsadmin/package/deliveries*' => Http::response($this->deliveriesPage([]), 200),
        ]);

        $this->assertSame([], app(ScrapingDmsClient::class)->fetchDeliveries($this->config, $this->date));
    }
}
