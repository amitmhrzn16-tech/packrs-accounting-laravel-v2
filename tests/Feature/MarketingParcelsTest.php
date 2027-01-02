<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsInvoice;
use App\Models\DmsSyncConfig;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VendorActivity;
use App\Models\VendorFigures;
use App\Models\VendorMonth;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\Parcels\ParcelPage;
use App\Services\Vendors\Parcels\CodStanding;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * One parcel with its log, a vendor's parcels, COD and months, for the marketing
 * site. Every shop and customer is made up.
 *
 * What matters most: nothing is ever sent to the DMS but questions, unpaid COD is
 * never called paid, and another shop's parcel never shows.
 */
class MarketingParcelsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    /** number => [page, vendor, status, amount, made on] */
    private array $parcels = [
        'ABCD1234' => [101, 'Mint Leaf', 'Invoiced     # 501', '1,500', '2026/12/20'],
        'ABCD0002' => [102, 'Mint Leaf', 'Invoiced # 502', '900', '2026/12/21'],
        'ABCD0003' => [103, 'Mint Leaf', 'Delivered', '700', '2026/12/28'],
        'ABCD0004' => [104, 'Mint Leaf', 'Ready to Deliver', '650', '2027/01/01'],
        'ABCD0005' => [105, 'Mint Leaf', 'Cancelled', '400', '2027/01/01'],
        'ABCD0006' => [106, 'Mint Leaf', 'Delivered', '0', '2027/01/01'],
        'ABCD0007' => [107, 'Mint Leaf', 'Invoiced # 777', '300', '2026/12/22'],
        'ZZZZ0001' => [201, 'Paper Moon', 'Delivered', '100', '2026/12/22'],
    ];

    private array $report = [];

    private bool $down = false;

    /** @var list<string> method and path */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        config(['services.dms.live_sync' => true, 'app.marketing_sync_secret' => 'shared-already', 'app.marketing_api_token' => '']);
        $this->travelTo(CarbonImmutable::parse('2027-01-03 11:00', 'Asia/Kathmandu'));
        $this->user = User::create(['name' => 'Boss', 'email' => 'boss@example.test', 'password_hash' => Hash::make('StrongPass!234'), 'role' => 'super_admin', 'password_changed_at' => now()]);
        $this->company = Company::create(['name' => 'Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->user->id]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['banking', 'cod_cashout'], $this->user);
        DmsSyncConfig::create(['company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test', 'dms_username' => 'u', 'dms_password' => 'p', 'branch_id' => '1']);
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->dms($r));
    }

    private function dms(Request $r): mixed
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $this->asked[] = $r->method().' '.$path;
        if ($path === '/dmsadmin/login') {
            return Http::response($r->method() === 'GET' ? '<form action="/dmsadmin/login"><input name="username"><input name="password"></form>' : '<h1>Dashboard</h1>');
        }
        if ($this->down) {
            return Http::response('down', 500);
        }
        if ($path === '/dmsadmin/reports/load-cod-report') {
            $lines = $this->report[$q['from_date']] ?? [['Somebody', 1, 0]];
            $lines = array_map(fn (array $l) => ['vendor_name' => $l[0], 'total_packages' => $l[1], 'total_cancelled_packages' => $l[2], 'total_delivery_charges_earned' => '1,000', 'total_pending_delivery_charges' => 50], $lines);

            return Http::response(['success' => true, 'data' => $lines, 'totals' => [], 'totalRows' => count($lines), 'currentPage' => 1, 'totalPages' => 1]);
        }
        if ($path === '/dmsadmin/package/add') {
            $fields = array_map(fn ($n) => "<input name=\"{$n}\">", ['package_type', 'delivery_type', 'customer_first_name', 'customer_primary_phone', 'customer_second_phone', 'customer_address1',
                'customer_remarks', 'country', 'is_paid', 'package_amount', 'package_weight', 'package_status', 'instant_package']);

            return Http::response('<form>'.implode('', $fields).'<select name="vendor"><option value="7">Mint Leaf (Head Office)</option><option value="9">Paper Moon</option></select><select name="branch"></select><select name="from_location"></select><select name="to_location"></select></form>');
        }
        if ($path === '/dmsadmin/package') {
            $html = '<table class="packages-list"><tr><th>Package ID</th><th>Vendor Name</th><th>Customer Name</th><th>Customer Mobile</th><th>Customer Address</th><th>Package Amount</th><th>Package Type</th><th>Created Date</th><th>Status</th></tr>';
            // The vendor filter falls open, as the real one does now and then.
            foreach ($this->parcels as $n => $p) {
                if (isset($q['package_id']) ? str_starts_with($n, substr($q['package_id'], 0, 7)) : true) {
                    $html .= "<tr data-href=\"https://dms.example.test/dmsadmin/package/view/{$p[0]}\"><td>{$n}</td><td>{$p[1]}</td><td>Sample Person</td><td>9800000001</td><td>Sample Chowk</td><td>{$p[3]}</td><td>Inside Valley</td><td>{$p[4]}</td><td>{$p[2]}</td></tr>";
                }
            }

            return Http::response($html.'</table>');
        }

        return Http::response(file_get_contents(base_path('tests/Fixtures/dms-parcel-page.html')));
    }

    private function ask(string $path)
    {
        return $this->withToken('shared-already')->getJson("/api/marketing/{$path}");
    }

    private function cashout(string $ref, string $status, string $vendor = 'Mint Leaf', array $more = []): CodCashout
    {
        return CodCashout::create($more + ['company_id' => $this->company->id, 'vendor_name' => $vendor, 'date' => '2026-12-27', 'total_cod_payment' => 1500, 'cashout_amount' => 1320, 'inside_valley_charges' => 180,
            'reference_no' => $ref, 'status' => $status, 'payment_method' => 'bank', 'approved_at' => $status === 'completed' ? '2026-12-28 06:00:00' : null, 'created_by' => $this->user->id]);
    }

    private function invoice(string $n, bool $paid, string $vendor = 'Mint Leaf', array $more = []): DmsInvoice
    {
        return DmsInvoice::create($more + ['company_id' => $this->company->id, 'number' => $n, 'vendor_name' => $vendor, 'issued_on' => '2026-12-27', 'parcels' => 2, 'cod' => 1500, 'pickup_charge' => 0,
            'inside_charge' => 180, 'outside_charge' => 0, 'paid_in_dms' => $paid, 'read_at' => '2026-12-27 10:00:00']);
    }

    public function test_one_parcel_comes_with_its_details_log_courier_steps_comments_and_cod(): void
    {
        $this->cashout('501', 'completed');
        $r = $this->ask('parcels/abcd1234')->assertOk();
        $this->assertSame(['ABCD1234', 'Mint Leaf', 'Invoiced # 501', '2026-12-20', 'Sample Person'], [$r['parcel']['number'], $r['parcel']['vendor'], $r['parcel']['status'], $r['parcel']['made_on'], $r['parcel']['customer']]);
        $this->assertEquals(['state' => 'paid', 'amount' => 1500, 'invoice' => '501', 'paid_on' => '2026-12-28', 'note' => null], $r['parcel']['cod']);
        $this->assertContains(['name' => 'Instant Package', 'value' => 'No'], $r['details']);
        $this->assertContains(['name' => 'Address', 'value' => 'Sample Chowk: near the bridge'], $r['details']);
        $this->assertSame(['Invoiced', 'Delivered', 'Call Not Received', 'Receive'], array_column($r['log'], 'status'));
        $this->assertSame('2026-12-21T19:45:00+05:45', $r['log'][1]['at']);
        $this->assertSame([['status' => 'Delivered', 'at' => '2026-12-21T15:36:00+05:45'], ['status' => 'Arrived at SAMPLETOWN', 'at' => '2026-12-21T12:34:00+05:45']], $r['partner']);
        $this->assertSame([['Packrs Staff', 'Order is Sent for Delivery', '2027-01-03T00:16:00+05:45'], ['Packrs Staff', "Update?\nCall 9800000001", '2027-01-01T10:49:00+05:45'], ['Mint & Leaf', 'कस्टमर घरमै छ', '2027-01-01T10:51:00+05:45']],
            array_map(fn ($c) => [$c['by'], $c['text'], $c['at']], $r['comments']));
        // Nothing but the sign-in is ever posted, and nothing is written here.
        $this->assertSame(['POST /dmsadmin/login'], array_values(array_unique(array_filter($this->asked, fn ($a) => ! str_starts_with($a, 'GET')))));
        $this->assertSame(0, Transaction::count());
    }

    public function test_an_unknown_number_a_page_of_another_parcel_and_a_silent_dms_are_told_apart(): void
    {
        $this->ask('parcels/NONE9999')->assertNotFound();
        // The page that answers is another parcel's.
        $this->ask('parcels/ABCD0002')->assertStatus(503)->assertJsonPath('message', "The DMS page of this parcel has changed, so it can't be read.");
        $this->down = true;
        $this->ask('parcels/ABCD1234')->assertStatus(503)->assertJsonPath('message', 'The DMS answered with HTTP 500.')->assertJsonPath('known', null);
        config(['services.dms.live_sync' => false]);
        $this->ask('parcels/ABCD1234')->assertStatus(503)->assertJsonPath('message', 'Reading the DMS is switched off in accounting.');
        $this->assertNull((new ParcelPage(new \DateTimeZone('Asia/Kathmandu')))->read('<h1>Package Details #ABCD1234</h1>'));
    }

    public function test_only_the_marketing_site_gets_in(): void
    {
        foreach (['parcels?vendors[]=Mint%20Leaf&from=2026-12-01&to=2026-12-31', 'parcels/ABCD1234', 'vendor-cod?vendors[]=x', 'vendor-months?vendors[]=x'] as $path) {
            $this->withToken('wrong')->getJson("/api/marketing/{$path}")->assertStatus(401);
        }
        $this->assertSame([], $this->asked);
    }

    public function test_a_vendors_parcels_each_with_where_its_cod_stands(): void
    {
        $this->cashout('501', 'completed');
        $this->invoice('502', false);
        // A return invoice of another shop has the same number as this one's.
        $this->invoice('777', true, 'Paper Moon');
        $r = $this->ask('parcels?vendors[]=mint%20leaf&from=2026-12-04&to=2027-01-03')->assertOk();
        $this->assertFalse($r['more']);
        $cod = collect($r['parcels'])->mapWithKeys(fn ($p) => [$p['number'] => $p['cod']['state']])->all();
        $this->assertSame(['ABCD1234' => 'paid', 'ABCD0002' => 'unpaid', 'ABCD0003' => 'no_invoice', 'ABCD0004' => 'on_the_way', 'ABCD0005' => 'none', 'ABCD0006' => 'none', 'ABCD0007' => 'unknown'], $cod);
        $free = app(CodStanding::class)->ofParcel($this->company, 'Invoiced # 501', 0, 'Mint Leaf');
        $this->assertSame(['none', '501'], [$free['state'], $free['invoice']], 'One without COD is still found on its invoice.');
        $this->ask('parcels?vendors[]=Nobody&from=2026-12-04&to=2027-01-03')->assertStatus(503)->assertJsonPath('message', 'The DMS has no vendor with this name.');
        $this->ask('parcels?vendors[]=Mint%20Leaf&from=2024-12-04&to=2027-01-03')->assertUnprocessable();
        // The list of vendors is asked for once.
        $this->assertCount(1, array_keys($this->asked, 'GET /dmsadmin/package/add'));
    }

    public function test_the_cashout_decides_what_is_paid_and_a_difference_is_said(): void
    {
        $this->cashout('501/503', 'completed');
        $this->invoice('501', false, more: ['read_at' => '2026-12-27 10:00:00']);
        $this->invoice('503', true);
        $this->cashout('502', 'pending');
        $this->invoice('502', true);
        $this->cashout('504', 'completed');
        $this->invoice('504', false, more: ['read_at' => '2027-01-02 10:00:00']);
        $this->cashout('505', 'cancelled');
        $this->invoice('505', false);
        $this->invoice('506', true);
        $this->invoice('507', false, more: ['cod' => 0]);
        $this->cashout('900', 'completed', 'Paper Moon');
        VendorFigures::create(['company_id' => $this->company->id, 'asked_at' => now(), 'read_at' => now(), 'lines' => [['name' => 'Mint Leaf', 'cod_ready' => 700, 'cod_on_the_way' => 650]]]);

        $r = $this->ask('vendor-cod?vendors[]=Mint%20Leaf')->assertOk();
        $lines = collect($r['lines'])->mapWithKeys(fn ($l) => [implode('/', $l['invoices']) => [$l['state'], $l['note']]])->all();
        ksort($lines);
        $this->assertSame([
            // The mark was read before the cashout was completed, so it is only old.
            '501/503' => ['paid', null],
            '502' => ['unpaid', 'The DMS says paid, and the cashout in accounting still waits.'],
            '504' => ['paid', 'Paid in accounting, and the DMS still says unpaid.'],
            '505' => ['unpaid', 'No cashout in accounting yet.'],
            '506' => ['paid', 'Only the DMS says so: accounting has no cashout for it.'],
        ], $lines);
        $this->assertEquals(['count' => 2, 'cod' => 3000, 'net' => 2640], $r['totals']['unpaid']);
        $this->assertEquals(['count' => 3, 'cod' => 4500, 'net' => 3960], $r['totals']['paid']);
        $this->assertEquals([700, 650], [$r['totals']['no_invoice'], $r['totals']['on_the_way']]);
    }

    public function test_months_are_read_one_a_run_only_while_marketing_asks_and_past_ones_once(): void
    {
        $this->report = ['2026-12-01' => [['Mint Leaf', '1,040', 12], ['mint  leaf (Head Office)', 6, 0], ['Paper Moon', 9, 0]], '2027-01-01' => [['Mint Leaf', 30, 1]]];
        $kept = VendorActivity::create(['company_id' => $this->company->id, 'asked_at' => now(), 'stretches' => array_fill_keys(['ever', 'before', 'month', 'week'], ['read_at' => now()->toIso8601String(), 'to' => '2027-01-03', 'lines' => []])]);
        $this->artisan('vendors:activity')->assertSuccessful();
        $this->assertSame(['2027-01-01'], VendorMonth::pluck('month')->map->toDateString()->all());
        $this->artisan('vendors:activity')->assertSuccessful();
        $r = $this->ask('vendor-months?vendors[]=Mint%20Leaf')->assertOk();
        $this->assertCount(13, $r['months']);
        $this->assertSame(['month' => '2026-01', 'parcels' => null, 'cancelled' => null, 'charges' => null, 'whole' => true], $r['months'][0]);
        $this->assertEquals(['month' => '2026-12', 'parcels' => 1046, 'cancelled' => 12, 'charges' => 2100, 'whole' => true], $r['months'][11]);
        $this->assertEquals([30, false], [$r['months'][12]['parcels'], $r['months'][12]['whole']]);

        for ($i = 0; $i < 11; $i++) {
            $this->artisan('vendors:activity');
        }
        $this->assertSame(13, VendorMonth::whereNotNull('read_at')->count());
        $asked = count($this->asked);
        $this->artisan('vendors:activity');
        $this->assertCount($asked, $this->asked);

        // A day later only the running month and the one that just ended are read again. Nobody asking: none.
        $this->travel(21)->hours();
        $this->report['2027-01-01'] = [['Mint Leaf', 44, 1]];
        $kept->update(['stretches' => array_map(fn ($s) => ['read_at' => now()->toIso8601String()] + $s, $kept->stretches)]);
        $this->artisan('vendors:activity');
        $this->assertEquals(44, $this->ask('vendor-months?vendors[]=Mint%20Leaf')->json('months.12.parcels'));
        $this->travel(3)->days();
        $asked = count($this->asked);
        $this->artisan('vendors:activity');
        $this->assertCount($asked, $this->asked);
    }

    public function test_a_month_that_fails_is_left_for_an_hour_and_shows_as_not_read(): void
    {
        VendorActivity::create(['company_id' => $this->company->id, 'asked_at' => now(), 'stretches' => array_fill_keys(['ever', 'before', 'month', 'week'], ['read_at' => now()->toIso8601String(), 'to' => '2027-01-03', 'lines' => []])]);
        $this->down = true;
        $this->artisan('vendors:activity');
        $this->assertNotNull(VendorMonth::firstOrFail()->problem);
        $this->assertNull($this->ask('vendor-months?vendors[]=Mint%20Leaf')->json('months.12.parcels'));
        $this->down = false;
        $this->artisan('vendors:activity');
        // The next month in line goes on meanwhile.
        $this->assertSame(1, VendorMonth::whereNotNull('read_at')->count());
    }
}
