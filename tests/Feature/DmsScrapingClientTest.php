<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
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
        <input type="text" name="username"><input type="password" name="password">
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
