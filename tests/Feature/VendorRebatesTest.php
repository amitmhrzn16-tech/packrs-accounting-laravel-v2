<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VendorActivity;
use App\Models\VendorChargeMonth;
use App\Models\VendorRebate;
use App\Models\VendorRebateParcel;
use App\Models\VendorRebateRate;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Vendors\Rebates\RebateRule;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * A vendor's monthly rebate, and who stopped sending. Every shop is made up.
 *
 * What matters most: marketing and accounting never show two amounts, an
 * approved month stays as it was, nothing reaches the books, and a vendor never
 * looks as if it had stopped because a reading is missing.
 */
class VendorRebatesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    /** number => [parcels, date, vendor, pickup, rider, courier] */
    private array $invoices = [
        '40001' => [6, '2026-12-03', 'Mint Leaf', 500, 400, 390],
        '40002' => [5, '2026-12-31', 'mint  leaf (Head Office)', 0, 200, 600],
        '40003' => [3, '2026-12-12', 'Paper Moon', 0, 300, 0],
        '40004' => [1, '2026-12-15', 'Cheap Chips', 0, 5, 0],
        '40005' => [9, '2026-11-30', 'Mint Leaf', 0, 900, 0],
        '40006' => [7, '2027-01-01', 'Mint Leaf', 0, 700, 0],
    ];

    private const VENDORS = ['7' => 'Mint Leaf', '8' => 'mint  leaf (Head Office)', '9' => 'Paper Moon', '10' => 'Cheap Chips', '11' => '12345'];

    /** page => [number, the DMS's vendor, invoice, how it went, the log's charge, the newest status of the log] */
    private array $parcels = [
        101 => ['AAAA0001', '7', '40001', 'inside'], 102 => ['AAAA0002', '7', '40001', 'inside'], 103 => ['AAAA0003', '7', '40001', 'inside'], 104 => ['AAAA0004', '7', '40001', 'inside'],
        105 => ['AAAA0005', '7', '40001', 'express_rate', 170], 106 => ['AAAA0006', '7', '40001', 'express_home_delivery_rate', 220],
        201 => ['BBBB0001', '8', '40002', 'inside'], 202 => ['BBBB0002', '8', '40002', 'inside'],
        203 => ['BBBB0003', '8', '40002', 'courier_rate', 170], 204 => ['BBBB0004', '8', '40002', 'express_home_delivery_rate', 220], 205 => ['BBBB0005', '8', '40002', 'express_home_delivery_rate'],
        301 => ['CCCC0001', '9', '40003', 'inside'], 302 => ['CCCC0002', '9', '40003', 'inside'], 303 => ['CCCC0003', '9', '40003', 'inside', null, 'Return Receive'],
        401 => ['DDDD0001', '10', '40004', 'inside'],
        // A cancelled one has an invoice of another kind, and one is not invoiced yet.
        501 => ['EEEE0001', '7', '99999', 'inside'], 502 => ['EEEE0002', '7', null, 'inside'],
    ];

    /** @var list<int> pages that answer with an error */
    private array $broken = [];

    /** from => lines of the COD report */
    private array $report = [];

    private bool $down = false;

    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        config(['services.dms.live_sync' => true, 'app.marketing_sync_secret' => 'shared-already', 'app.marketing_api_token' => '']);
        $this->travelTo(CarbonImmutable::parse('2027-01-02 11:00', 'Asia/Kathmandu'));
        $this->user = $this->person('Boss', 'super_admin');
        $this->company = Company::create(['name' => 'Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->user->id]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['banking', 'cod_cashout'], $this->user);
        DmsSyncConfig::create(['company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test', 'dms_username' => 'u', 'dms_password' => 'p', 'branch_id' => '1']);

        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->answer($r));
        $this->actingAs($this->user);
    }

    private function person(string $name, string $role = 'user'): User
    {
        return User::create(['name' => $name, 'email' => strtolower($name).'@example.test', 'password_hash' => Hash::make('StrongPass!234'), 'role' => $role, 'password_changed_at' => now()]);
    }

    private function answer(Request $r): mixed
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        if ($path === '/dmsadmin/login') {
            return Http::response($r->method() === 'GET' ? '<form action="/dmsadmin/login"><input name="username"><input name="password"></form>' : '<h1>Dashboard</h1>');
        }
        if ($this->down) {
            return Http::response('down', 500);
        }
        if ($path === '/dmsadmin/reports/load-cod-report') {
            $this->asked[] = "{$q['from_date']} to {$q['to_date']}";
            $lines = array_map(fn (array $l) => ['vendor_name' => $l[0], 'last_package_created_date' => $l[1], 'total_packages' => $l[2], 'total_delivery_charges_earned' => '1,000', 'total_pending_delivery_charges' => 50], $this->report[$q['from_date']] ?? [['Mint Leaf', '2027-01-02', 1]]);

            return Http::response(['success' => true, 'data' => $lines, 'totals' => [], 'totalRows' => count($lines), 'currentPage' => 1, 'totalPages' => 1]);
        }
        if (str_starts_with($path, '/dmsadmin/package')) {
            return $this->package($path, $q);
        }
        $this->asked[] = "invoices {$q['from_invoice_date']} to {$q['to_invoice_date']}";
        $rows = array_filter($this->invoices, fn ($i) => $i[1] >= $q['from_invoice_date'] && $i[1] <= $q['to_invoice_date']);
        $html = '<table><tr><th>Proforma Invoice ID</th><th>Total Package</th><th>Date of Issue</th><th>Vendor Name</th><th>Package Charge</th><th>Pick Up Charge</th><th>Rider Charge</th><th>Courier Charge</th><th>Proforma Invoice Status</th></tr>';
        foreach ($rows as $n => $i) {
            $html .= "<tr><td>{$n}</td><td>{$i[0]}</td><td>{$i[1]}</td><td>{$i[2]}</td><td>5000</td><td>{$i[3]}</td><td>{$i[4]}</td><td>{$i[5]}</td><td>Paid</td></tr>";
        }

        return Http::response($html.($rows ? '<tr><th>No. of Invoices: '.count($rows).'</th></tr>' : '').'</table>');
    }

    private function package(string $path, array $q): mixed
    {
        $this->asked[] = 'parcels '.$path.(isset($q['vendor']) ? " of {$q['vendor']}" : '');
        if ($path === '/dmsadmin/package/add') {
            $fields = array_map(fn ($n) => "<input name=\"{$n}\">", ['package_type', 'delivery_type', 'customer_first_name', 'customer_primary_phone', 'customer_second_phone', 'customer_address1',
                'customer_remarks', 'country', 'is_paid', 'package_amount', 'package_weight', 'package_status', 'instant_package']);
            $options = implode('', array_map(fn ($id, $name) => "<option value=\"{$id}\">{$name}</option>", array_keys(self::VENDORS), self::VENDORS));

            return Http::response('<form>'.implode('', $fields)."<select name=\"vendor\">{$options}</select><select name=\"branch\"></select><select name=\"from_location\"></select><select name=\"to_location\"></select></form>");
        }
        if ($path === '/dmsadmin/package') {
            $html = '<table class="packages-list"><tr><th>Package ID</th><th>Vendor Name</th><th>Customer Name</th><th>Customer Mobile</th><th>Customer Address</th><th>Package Amount</th><th>Package Type</th><th>Created Date</th><th>Status</th></tr>';
            foreach ($this->parcels as $page => $p) {
                $made = $page === 401 ? '2026-10-20' : '2026-12-01';
                if ($p[1] === $q['vendor'] && $made >= $q['from_date'] && $made <= $q['to_date']) {
                    $html .= "<tr data-href=\"https://dms.example.test/dmsadmin/package/view/{$page}\"><td>{$p[0]}</td><td>".self::VENDORS[$p[1]].'</td><td>=SUM(1)</td><td>9800000001</td><td>Made up 1</td><td>1,500</td><td>'.($p[3] === 'inside' ? 'Inside' : 'Outside').' Valley</td><td>'.str_replace('-', '/', $made).'</td><td>'.($p[2] ? "Invoiced # {$p[2]}" : 'Delivered').'</td></tr>';
                }
            }

            return Http::response($html.'</table>');
        }
        $page = (int) basename($path);
        $p = $this->parcels[$page];
        if (in_array($page, $this->broken, true)) {
            return Http::response('broken', 500);
        }
        if (str_contains($path, '/edit/')) {
            $town = ($p[6] ?? true) ? ' selected' : '';

            return Http::response("<form><select name=\"to_location\"><option value=\"5\"{$town}> DHARAN </option></select><select name=\"delivery_type\" data-default=\"{$p[3]}\"></select></form>");
        }
        $charge = isset($p[4]) ? "1 {$p[4]}" : '';
        $log = implode('', array_map(fn ($status, $at) => "<tr><td>Made Up</td><td>{$status}</td><td>{$charge}</td><td>December {$at}, 2026 11:30 AM</td></tr>", array_merge(['Invoiced', 'Verified'], isset($p[5]) ? [$p[5]] : [], ['Delivered']), isset($p[5]) ? [31, 30, 12, 11] : [31, 30, 11]));

        return Http::response("<h1>Package Details #{$p[0]}</h1><p>Package Weight:</p><p>2 Kg</p><table><tr><th>User Name</th><th>Package Status</th><th>Remarks</th><th>Date &amp; Time</th></tr>{$log}<tr><td>Made Up</td><td>In Transit</td><td></td><td>December 9, 2026 10:00 AM</td></tr></table>");
    }

    private function url(string $path = ''): string
    {
        return "/api/companies/{$this->company->id}/vendor-rebates{$path}";
    }

    private function on(): void
    {
        $this->putJson($this->url('/settings'), ['enabled' => true])->assertOk()->assertJsonPath('on', true)->assertJsonPath('reading.waiting', true);
        foreach (['Mint Leaf', 'Paper Moon', 'Cheap Chips'] as $name) {
            VendorRebateRate::create(['company_id' => $this->company->id, 'vendor_key' => strtolower($name), 'vendor_name' => $name]);
        }
        $this->artisan('vendors:rebates')->assertSuccessful();
    }

    /** @param  list<array{int, float, float, float}>  $steps  from, inside, branch, home */
    private function amounts(int $version, array $steps = [[1, 3, 6, 12], [10, 5, 10, 20]], string $unit = 'parcel'): array
    {
        return ['version' => $version, 'unit' => $unit, 'steps' => array_map(fn ($s) => array_combine(['from', 'inside', 'branch', 'home'], $s), $steps)];
    }

    private function own(string $unit, float $inside, float $branch, float $home, int $from = 1): array
    {
        return ['own' => ['unit' => $unit, 'steps' => [['from' => $from, 'inside' => $inside, 'branch' => $branch, 'home' => $home]]]];
    }

    private function marketing(string $method, string $path, array $data = [])
    {
        return $this->withToken('shared-already')->json($method, "/api/marketing/{$path}", $data);
    }

    private function row(array $book, string $vendor): array
    {
        return collect($book['rows'])->firstWhere('key', strtolower($vendor)) ?? $this->fail("{$vendor} is not listed.");
    }

    public function test_the_rule(): void
    {
        $rule = new RebateRule('parcel', [['from' => 10, 'inside' => 5.0, 'branch' => 10.0, 'home' => 20.0], ['from' => 20, 'inside' => 7.0, 'branch' => 12.0, 'home' => 25.0]]);
        $of = fn (int $inside, int $branch = 0, int $home = 0) => [['kind' => 'inside', 'charge' => 100.0, 'parcels' => $inside], ['kind' => 'branch', 'charge' => 170.0, 'parcels' => $branch], ['kind' => 'home', 'charge' => 220.0, 'parcels' => $home]];
        // One short of the minimum gets nothing, and it is said what is missing.
        $few = $rule->of($of(5, 3, 1));
        $this->assertSame([0.0, false, 10, 1], [$few['amount'], $few['active'], $few['minimum'], $few['next']['more']]);
        // At the minimum every parcel counts, each by how it went.
        $this->assertSame([25.0 + 30.0 + 40.0, true], [$rule->of($of(5, 3, 2))['amount'], $rule->of($of(5, 3, 2))['active']]);
        $this->assertSame(['parcels' => 2, 'charges' => 440.0, 'rate' => 20.0, 'rebate' => 40.0], $rule->of($of(5, 3, 2))['split']['home']);
        $this->assertSame(18 * 7.0 + 12.0 + 25.0, $rule->of($of(18, 1, 1))['amount']);
        $this->assertNull($rule->of($of(18, 1, 1))['next']);
        // No parcel gives back more than it cost.
        $cheap = $rule->of([['kind' => 'inside', 'charge' => 3.0, 'parcels' => 10]]);
        $this->assertSame([30.0, true], [$cheap['amount'], $cheap['capped']]);
        $this->assertSame(10 * 10.0 + 5 * 34.0, (new RebateRule('percent', [['from' => 1, 'inside' => 10.0, 'branch' => 20.0, 'home' => 0.0]]))->of($of(10, 5, 4))['amount']);
        $this->assertSame([0.0, null], [(new RebateRule('parcel', []))->of($of(50))['amount'], (new RebateRule('parcel', []))->of($of(50))['minimum']]);
        // A fixed delivery rate gives back what was charged above it. Below it nothing, and 0 is no fixed rate.
        $fixed = new RebateRule('fixed', [['from' => 10, 'inside' => 100.0, 'branch' => 150.0, 'home' => 0.0], ['from' => 20, 'inside' => 90.0, 'branch' => 150.0, 'home' => 0.0]]);
        $sent = [['kind' => 'inside', 'charge' => 120.0, 'parcels' => 7], ['kind' => 'inside', 'charge' => 80.0, 'parcels' => 2], ['kind' => 'branch', 'charge' => 170.0, 'parcels' => 3], ['kind' => 'home', 'charge' => 220.0, 'parcels' => 1]];
        $this->assertSame([7 * 20.0 + 3 * 20.0, 2, false], [$fixed->of($sent)['amount'], $fixed->of($sent)['below'], $fixed->of($sent)['capped']]);
        $this->assertSame([['parcels' => 9, 'charges' => 1000.0, 'rate' => 100.0, 'rebate' => 140.0], 0.0], [$fixed->of($sent)['split']['inside'], $fixed->of($sent)['split']['home']['rebate']]);
        $this->assertSame([0.0, 0, 17 * 30.0], [$fixed->of($of(9))['amount'], $fixed->of($of(5, 5))['below'], $fixed->of([['kind' => 'inside', 'charge' => 120.0, 'parcels' => 17], ['kind' => 'home', 'charge' => 220.0, 'parcels' => 3]])['amount']]);
        $this->assertSame('from 10 parcels a month: fixed delivery rate inside valley Rs 100, NCM branch Rs 150, NCM home none', RebateRule::words('fixed', [['from' => 10, 'inside' => 100, 'branch' => 150, 'home' => 0]]));
        // A vendor's own amounts, minimum and bigger months count instead.
        $own = ['unit' => 'parcel', 'steps' => [['from' => 3, 'inside' => 1.0, 'branch' => 2.0, 'home' => 3.0], ['from' => 20, 'inside' => 9.0, 'branch' => 9.0, 'home' => 9.0]]];
        $this->assertSame([0.0, 3, 6.0, 180.0], [$rule->of($of(1, 1), $own)['amount'], $rule->of($of(1, 1), $own)['minimum'], $rule->of($of(1, 1, 1), $own)['amount'], $rule->of($of(20), $own)['amount']]);
    }

    public function test_it_is_off_and_without_an_amount_until_somebody_sets_one(): void
    {
        $this->artisan('vendors:rebates')->assertSuccessful();
        $this->assertSame([], $this->asked);
        $this->postJson($this->url('/read'))->assertStatus(422);

        $this->on();
        $this->assertSame(['invoices 2027-01-01 to 2027-01-02', 'invoices 2026-12-01 to 2026-12-31'], array_slice($this->asked, 0, 2));
        $book = $this->getJson($this->url())->assertOk()->json();
        // In the first days of a month the one that just ended is shown.
        $this->assertSame(['2026-12', true, true, 0], [$book['month'], $book['over'], $book['whole'], $book['totals']['rebate']]);
        $this->asked = [];
        $this->artisan('vendors:rebates');
        $this->assertSame([], $this->asked, 'Twice a day is enough, and no parcel is opened twice.');
    }

    public function test_a_month_is_its_delivered_parcels_each_by_how_it_went(): void
    {
        $this->on();
        $book = $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk()->json();

        $mint = $this->row($book, 'mint leaf');
        // Two invoices and two accounts, one shop. Nothing of November, and no pickup charge.
        $this->assertEquals([11, 1590, 144.55, 110, 1480, 1], [$mint['parcels'], $mint['charges'], $mint['average'], $mint['rebate'], $mint['kept'], $mint['minimum']]);
        $this->assertEquals(['inside' => ['parcels' => 6, 'charges' => 600, 'rate' => 5, 'rebate' => 30], 'branch' => ['parcels' => 2, 'charges' => 340, 'rate' => 10, 'rebate' => 20],
            'home' => ['parcels' => 3, 'charges' => 650, 'rate' => 20, 'rebate' => 60]], $mint['split']);
        $this->assertCount(2, $mint['invoices']);
        // What came back is on the invoice and doesn't count.
        $moon = $this->row($book, 'Paper Moon');
        $this->assertEquals([2, 200, 6, 1, 8], [$moon['parcels'], $moon['charges'], $moon['rebate'], $moon['reading']['back'], $moon['next']['more']]);
        $this->assertEquals(['vendors' => 3, 'with_rebate' => 3, 'parcels' => 14, 'reading' => 0, 'charges' => 1795, 'rebate' => 119, 'kept' => 1676, 'open' => 119, 'approved' => 0, 'given' => 0], $book['totals']);

        // Below the month's minimum nobody gets one.
        $book = $this->putJson($this->url('/amounts'), $this->amounts(2, [[3, 6, 10, 20]]))->json();
        $this->assertEquals([3, 116, 0, false, 1], [$book['setting']['minimum'], $this->row($book, 'mint leaf')['rebate'], $this->row($book, 'Paper Moon')['rebate'], $this->row($book, 'Paper Moon')['active'], $this->row($book, 'Paper Moon')['next']['more']]);
        $book = $this->putJson($this->url('/amounts'), $this->amounts(3, [[1, 6, 0, 0]]))->json();
        $this->assertEquals([5, true], [$this->row($book, 'Cheap Chips')['rebate'], $this->row($book, 'Cheap Chips')['capped']]);
    }

    public function test_the_parcels_are_read_a_part_at_a_time_and_half_a_month_is_never_a_small_one(): void
    {
        $this->broken = [103];
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        $mint = $this->row($this->getJson($this->url())->json(), 'mint leaf');
        $this->assertEquals([false, 0, 10, 11, 0], [$mint['ready'], $mint['rebate'], $mint['reading']['read'], $mint['reading']['of'], $mint['reading']['failed']]);
        $approve = fn () => $this->postJson($this->url('/approve'), ['month' => '2026-12', 'version' => 2, 'vendors' => ['mint leaf']]);
        $approve()->assertStatus(422)->assertJsonPath('message', 'Not all parcels of this month have been read from the DMS yet, so wait for that first.');

        // It gets three chances while the DMS answers.
        $this->asked = [];
        $this->artisan('vendors:rebates');
        $this->assertSame(2, VendorRebateParcel::where('number', 'AAAA0003')->value('tries'));
        $this->assertNotContains('parcels /dmsadmin/package/view/101', $this->asked);

        $this->broken = [];
        $this->artisan('vendors:rebates');
        $mint = $this->row($this->getJson($this->url())->json(), 'mint leaf');
        $this->assertEquals([true, 110], [$mint['ready'], $mint['rebate']]);
        $approve()->assertOk()->assertJsonPath('totals.approved', 110);

        // One the DMS's list doesn't have is said, and the rest counts.
        unset($this->parcels[302]);
        VendorRebateParcel::where('number', 'CCCC0002')->delete();
        $this->postJson($this->url('/read'), ['month' => '2026-12']);
        $this->artisan('vendors:rebates');
        $moon = $this->row($this->getJson($this->url())->json(), 'Paper Moon');
        $this->assertEquals([1, 1, true], [$moon['reading']['missing'], $moon['parcels'], $moon['ready']]);
    }

    public function test_both_sites_set_the_same_amounts_and_neither_overwrites_the_other_unseen(): void
    {
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk()->assertJsonPath('setting.version', 2);
        $there = $this->marketing('GET', 'rebates?month=2026-12')->assertOk()->json();
        $this->assertSame($this->getJson($this->url('?month=2026-12'))->json('setting'), $there['setting']);
        $this->assertEquals(119, $there['totals']['rebate']);
        $this->assertArrayNotHasKey('invoices', $there['rows'][0]);

        // Marketing changes it, and accounting shows that at once, with who and where.
        $this->marketing('PUT', 'rebates/amounts', $this->amounts(2, [[1, 10, 20, 0]], 'percent') + ['by' => 'Sita'])->assertOk()->assertJsonPath('setting.version', 3);
        $here = $this->getJson($this->url('?month=2026-12'))->json();
        $this->assertEquals(['unit' => 'percent', 'minimum' => 1, 'steps' => [['from' => 1, 'inside' => 10, 'branch' => 20, 'home' => 0]], 'version' => 3], $here['setting']);
        $this->assertEquals(60 + 68, $this->row($here, 'mint leaf')['rebate']);
        $this->assertSame(['Sita', 'marketing', 'from 1 parcel a month: inside valley 10%, NCM branch 20%, NCM home 0%'], [$here['changes'][0]['changed_by'], $here['changes'][0]['changed_in'], $here['changes'][0]['now']]);

        // A page opened before that can't undo it. It gets the new amounts to look at.
        $this->putJson($this->url('/amounts'), $this->amounts(2, [[1, 50, 50, 50]]))->assertStatus(409)->assertJsonPath('setting.version', 3)->assertJsonPath('setting.unit', 'percent');
        $this->marketing('PUT', 'rebates/vendor', ['version' => 2, 'vendor' => 'Paper Moon', 'by' => 'Sita'] + $this->own('parcel', 3, 4, 5))->assertStatus(409);

        $this->marketing('PUT', 'rebates/vendor?month=2026-12', ['version' => 3, 'vendor' => 'PAPER moon', 'by' => 'Sita'] + $this->own('parcel', 15, 20, 30, 2))->assertOk();
        $moon = $this->row($this->getJson($this->url())->json(), 'Paper Moon');
        $this->assertEquals([30, 2, ['unit' => 'parcel', 'steps' => [['from' => 2, 'inside' => 15, 'branch' => 20, 'home' => 30]]]], [$moon['rebate'], $moon['minimum'], $moon['own']]);
        $this->putJson($this->url('/vendor'), ['version' => 4, 'vendor' => 'Paper Moon', 'own' => null])->assertOk();
        $this->assertEquals(20, $this->row($this->getJson($this->url())->json(), 'Paper Moon')['rebate']);
        $this->putJson($this->url('/vendor'), ['version' => 5, 'vendor' => 'Nobody'] + $this->own('parcel', 3, 3, 3))->assertStatus(422);
        $this->putJson($this->url('/vendor'), ['version' => 5, 'vendor' => 'Paper Moon'])->assertStatus(422);
        $this->putJson($this->url('/vendor'), ['version' => 5, 'vendor' => 'Paper Moon', 'own' => ['unit' => 'parcel', 'steps' => []]])->assertStatus(422);
        $this->putJson($this->url('/vendor'), ['version' => 5, 'vendor' => 'Paper Moon'] + $this->own('percent', 3, 101, 3))->assertStatus(422);
    }

    public function test_only_vendors_chosen_by_name_get_a_rebate_and_both_sites_choose(): void
    {
        $this->invoices['40010'] = [1, '2026-12-20', '12345', 0, 100, 0];
        $this->parcels[601] = ['FFFF0001', '11', '40010', 'inside'];
        $this->on();
        $this->assertNotContains('parcels /dmsadmin/package of 11', $this->asked, 'Only the chosen vendors\' parcels are read.');
        VendorRebateRate::query()->delete();
        $book = $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk()->json();
        $this->assertSame([[], [], 0], [$book['rows'], $book['chosen'], $book['totals']['rebate']]);
        $this->assertEquals([['vendor' => 'Mint Leaf', 'parcels' => 11], ['vendor' => 'Paper Moon', 'parcels' => 3]], array_slice($book['others'], 0, 2));

        $book = $this->putJson($this->url('/vendors'), ['version' => 2, 'vendors' => ['MINT leaf', '12345'], 'on' => true])->assertOk()->json();
        $this->assertSame(['12345', 'mint leaf'], array_column($book['chosen'], 'key'));
        $this->assertSame([false, true], [$this->row($book, '12345')['ready'], $this->row($book, 'mint leaf')['ready']]);
        $this->artisan('vendors:rebates');
        $this->assertEquals(113, $this->getJson($this->url())->json('totals.rebate'));
        $this->assertNotContains('Mint Leaf', array_column($book['others'], 'vendor'));

        // Marketing sees the same vendors, and what it takes off is gone here too, with who did it.
        $there = $this->marketing('GET', 'rebates?month=2026-12')->json();
        $this->assertSame([$book['chosen'], $book['others']], [$there['chosen'], $there['others']]);
        $this->marketing('PUT', 'rebates/vendors', ['version' => 2, 'vendors' => ['12345'], 'on' => false, 'by' => 'Sita'])->assertStatus(409);
        $this->marketing('PUT', 'rebates/vendors', ['version' => 3, 'vendors' => ['12345'], 'on' => false, 'by' => 'Sita'])->assertOk();
        $here = $this->getJson($this->url())->json();
        $this->assertSame([['mint leaf'], '12345', 'no rebate', 'Sita'], [array_column($here['rows'], 'key'), $here['changes'][0]['vendor_name'], $here['changes'][0]['now'], $here['changes'][0]['changed_by']]);

        // Only a vendor the DMS knows, and own amounts only for one that is chosen.
        $this->putJson($this->url('/vendors'), ['version' => 4, 'vendors' => ['Nobody'], 'on' => true])->assertStatus(422);
        $this->putJson($this->url('/vendor'), ['version' => 4, 'vendor' => 'Paper Moon'] + $this->own('parcel', 3, 3, 3))->assertStatus(422);

        // What was approved stays when the vendor is taken off later.
        $this->postJson($this->url('/approve'), ['month' => '2026-12', 'version' => 4, 'vendors' => ['mint leaf', 'paper moon']])->assertOk();
        $this->assertSame(['mint leaf'], VendorRebate::pluck('vendor_key')->all());
        $this->putJson($this->url('/vendors'), ['version' => 4, 'vendors' => ['Mint Leaf'], 'on' => false])->assertOk()->assertJsonPath('totals.approved', 110)->assertJsonPath('chosen', []);
    }

    public function test_the_download_has_every_parcel_and_adds_up_to_the_rebate(): void
    {
        $this->invoices['40003'][4] = 400;
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        $open = $this->file(...);
        $file = $open('month=2026-12');
        $parcels = collect($file('Parcels'))->keyBy('Parcel');
        $this->assertCount(15, $parcels);
        $this->assertEqualsWithDelta(119, $parcels->sum('Rebate'), 0.001);
        $this->assertSame([110.0, 6.0], [(float) collect($file('Vendors'))->firstWhere('Vendor', 'Mint Leaf')['Rebate'], (float) collect($file('Vendors'))->firstWhere('Vendor', 'Paper Moon')['Rebate']]);
        $this->assertEquals(['Vendor' => 'Mint Leaf', 'Parcel' => 'AAAA0006', 'Delivery' => 'NCM home', 'Town' => 'DHARAN', 'Counts for the rebate' => 'Yes', 'Charge rate invoiced' => 220, 'Charge from' => 'The parcel itself', 'Rebate rate' => 20,
            'Rebate rate is' => 'Rs a parcel', 'Rebate' => 20, 'About the rebate' => 'Counted', 'Customer' => '=SUM(1)', 'Phone' => '9800000001', 'Address' => 'Made up 1', 'COD' => 1500, 'Weight kg' => 1, 'Made on' => '2026-12-01', 'Delivered on' => '2026-12-11 11:30',
            'Invoice' => '40001', 'Invoice date' => '2026-12-03', 'Paid in the DMS' => 'Yes'], $parcels['AAAA0006']);
        // One without a charge of its own has what its invoice has left, and one that came back gets nothing.
        $this->assertEquals([210, 'Equal part of invoice', 'NCM home'], [$parcels['BBBB0005']['Charge rate invoiced'], $parcels['BBBB0005']['Charge from'], $parcels['BBBB0005']['Delivery']]);
        $this->assertEquals(['No', 3, 0, 'Came back, so no rebate'], [$parcels['CCCC0003']['Counts for the rebate'], $parcels['CCCC0003']['Rebate rate'], $parcels['CCCC0003']['Rebate'], $parcels['CCCC0003']['About the rebate']]);
        $this->assertSame(['Yes'], collect($file('Invoices'))->pluck('Adds up')->unique()->all());

        $this->assertSame(['Cheap Chips'], array_column($open('month=2026-12&vendor=cheap%20chips')('Parcels'), 'Vendor'));
        $this->getJson($this->url('/download'))->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->assertContains($this->marketing('GET', 'rebates/download?month=2026-12')->status(), [404, 405], 'Customers stay in accounting.');
    }

    /** @return \Closure(string): list<array<string, mixed>> a sheet's rows by their headings */
    private function file(string $query, string $name = 'vendor-rebates-'): \Closure
    {
        $path = tempnam(sys_get_temp_dir(), 'test').'.xlsx';
        $res = $this->get($this->url("/download?{$query}"))->assertOk();
        $this->assertStringContainsString($name, $res->headers->get('Content-Disposition'));
        file_put_contents($path, $res->streamedContent());
        $book = IOFactory::load($path);
        unlink($path);

        return fn (string $sheet) => array_map(fn (array $row) => array_combine($book->getSheetByName($sheet)->toArray(null, false, false)[0], $row), array_slice($book->getSheetByName($sheet)->toArray(null, false, false), 1));
    }

    public function test_a_download_made_while_parcels_are_read_leaves_no_rate_empty(): void
    {
        $this->broken = [102, 105];
        $this->on();
        $this->assertSame([2, 0], [VendorRebateParcel::whereNull('read_at')->count(), VendorRebateParcel::where('kind', 'inside')->whereNull('charge')->count()]);
        $about = fn (array $p) => [$p['Charge rate invoiced'], $p['Rebate rate'], $p['Rebate'], $p['About the rebate'], $p['Counts for the rebate']];
        $this->assertEquals([100, 'None set', 'Not yet', 'No rebate rate is set', 'Yes'], $about(collect($this->file('month=2026-12')('Parcels'))->keyBy('Parcel')['AAAA0001']));

        // Its invoices have 11 parcels, so the rates from 10 are shown.
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        $file = $this->file('month=2026-12', 'vendor-rebates-2026-12-so-far.xlsx');
        $parcels = collect($file('Parcels'))->keyBy('Parcel');
        $this->assertEquals([100, 5, 'Not yet', 'Waits until all parcels are read', 'Yes'], $about($parcels['AAAA0001']));
        $this->assertEquals([100, 5, 'Not yet', 'Not read from the DMS yet', 'Not read yet'], $about($parcels['AAAA0002']));
        $this->assertEquals(['Not read yet', 'Not read yet', 'Not yet', 'Not read from the DMS yet', 'Not read yet'], $about($parcels['AAAA0005']));
        $this->assertEquals([220, 20, 'Not yet', 'Waits until all parcels are read', 'Yes'], $about($parcels['AAAA0006']));
        foreach (['Charge rate invoiced', 'Rebate rate', 'Rebate rate is', 'Rebate', 'About the rebate'] as $column) {
            $this->assertCount(15, $parcels->pluck($column)->filter(fn ($v) => $v !== null && $v !== ''), "{$column} is never empty.");
        }
        $mint = collect($file('Vendors'))->firstWhere('Vendor', 'Mint Leaf');
        $this->assertEquals(['Not read yet', 5, 10, 20, 'Not read yet', 'Read 9 of 11 parcels so far'], [$mint['Delivered parcels'], $mint['Inside valley rate'], $mint['NCM branch rate'], $mint['NCM home rate'], $mint['Rebate'], $mint['State']]);
        $this->assertSame(['40001' => 'Not read yet', '40002' => 'Yes', '40003' => 'Yes', '40004' => 'Yes'], collect($file('Invoices'))->sortBy('Invoice')->pluck('Adds up', 'Invoice')->all());

        // With one rate for both ways outside, it is known before the parcel is read.
        $this->putJson($this->url('/amounts'), $this->amounts(2, [[1000, 10, 10, 10]]))->assertOk();
        $this->assertEquals(10, collect($this->file('month=2026-12')('Parcels'))->firstWhere('Parcel', 'AAAA0005')['Rebate rate']);

        // All read and too few: the rate it would have had, and why there is none.
        $this->broken = [];
        $this->artisan('vendors:rebates');
        $file = $this->file('month=2026-12', 'vendor-rebates-2026-12.xlsx');
        $this->assertEquals([170, 10, 0, 'Too few parcels this month', 'Yes'], $about(collect($file('Parcels'))->firstWhere('Parcel', 'AAAA0005')));
        $this->assertSame(['Yes'], collect($file('Invoices'))->pluck('Adds up')->unique()->all());
    }

    public function test_a_vendor_with_a_fixed_delivery_rate_gets_back_what_it_was_charged_above_it(): void
    {
        $this->on();
        $book = $this->marketing('PUT', 'rebates/vendor', ['version' => 1, 'vendor' => 'Mint Leaf', 'by' => 'Mina'] + $this->own('fixed', 120, 150, 200))->assertOk()->json();
        $mint = $this->row($book, 'mint leaf');
        // Inside Rs 100 each is below 120. Two to the branch at 170, and two home at 220 and one at 210.
        $this->assertEquals([90, 6, 'fixed', 1500], [$mint['rebate'], $mint['below'], $mint['unit'], $mint['kept']]);
        $this->assertEquals([0, 40, 50], array_column($mint['split'], 'rebate'));
        $this->assertSame('from 1 parcel a month: fixed delivery rate inside valley Rs 120, NCM branch Rs 150, NCM home Rs 200', $book['changes'][0]['now']);

        $parcels = collect($this->file('month=2026-12&vendor=mint%20leaf')('Parcels'))->keyBy('Parcel');
        $this->assertEqualsWithDelta(90, $parcels->sum('Rebate'), 0.001);
        $this->assertEquals([170, 150, 'Fixed delivery rate', 20, 'Counted'], [$parcels['AAAA0005']['Charge rate invoiced'], $parcels['AAAA0005']['Rebate rate'], $parcels['AAAA0005']['Rebate rate is'], $parcels['AAAA0005']['Rebate'], $parcels['AAAA0005']['About the rebate']]);
        $this->assertEquals([0, 'Not charged above the fixed rate'], [$parcels['AAAA0001']['Rebate'], $parcels['AAAA0001']['About the rebate']]);

        $this->putJson($this->url('/vendor'), ['version' => 2, 'vendor' => 'Mint Leaf'] + $this->own('fixed', 1001, 0, 0))->assertStatus(422);
        $this->postJson($this->url('/approve'), ['month' => '2026-12', 'version' => 2, 'vendors' => ['mint leaf']])->assertOk()->assertJsonPath('totals.approved', 90);
        // An approved one keeps its rates when they change.
        $this->assertEquals([90, 'fixed', 150], [($kept = $this->row($this->putJson($this->url('/vendor'), ['version' => 2, 'vendor' => 'Mint Leaf', 'own' => null])->json(), 'mint leaf'))['rebate'], $kept['unit'], $kept['split']['branch']['rate']]);
    }

    public function test_a_parcel_without_a_town_in_the_dms_counts(): void
    {
        $this->parcels[204] = ['BBBB0004', '8', '40002', 'express_home_delivery_rate', 220, 'Delivered', false];
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        $mint = $this->row($this->getJson($this->url())->json(), 'mint leaf');
        $this->assertEquals([true, 0, 11, 110], [$mint['ready'], $mint['reading']['failed'], $mint['parcels'], $mint['rebate']]);
        $this->assertSame(['home', null], array_values(VendorRebateParcel::where('number', 'BBBB0004')->first()->only(['kind', 'town'])));
    }

    public function test_one_parcel_that_cannot_be_read_does_not_take_its_invoice_along(): void
    {
        // None of the three outside has a charge of its own, and the page of one always fails.
        foreach ([203, 204, 205] as $page) {
            unset($this->parcels[$page][4]);
        }
        $this->broken = [204];
        // A parcel of a return invoice with the same number, above the five of the real one.
        $this->parcels[206] = ['BBBB0006', '8', '40002', 'express_rate', null, 'Return Receive'];
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        for ($n = 0; $n < 2; $n++) {
            $this->assertFalse($this->row($this->getJson($this->url())->json(), 'mint leaf')['ready']);
            // The DMS being down is not the parcel's fault.
            $this->down = true;
            $this->artisan('vendors:rebates');
            $this->down = false;
            $this->artisan('vendors:rebates');
        }
        $this->artisan('vendors:rebates');

        $mint = $this->row($this->getJson($this->url())->json(), 'mint leaf');
        // 11 on the invoices, one unread: the other ten count, each with a third of the 600.
        $this->assertEquals([true, 1, 1, 10], [$mint['ready'], $mint['reading']['failed'], $mint['reading']['back'], $mint['parcels']]);
        $this->assertEquals([200, 200, 200], VendorRebateParcel::whereIn('number', ['BBBB0003', 'BBBB0004', 'BBBB0005'])->orderBy('number')->pluck('charge')->all());
        $this->postJson($this->url('/approve'), ['month' => '2026-12', 'version' => 2, 'vendors' => ['mint leaf']])->assertStatus(422);
    }

    public function test_marketing_needs_the_secret_and_can_only_look_and_set_amounts(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/marketing/rebates')->assertUnauthorized();
        $this->withToken('wrong')->putJson('/api/marketing/rebates/amounts', $this->amounts(1))->assertUnauthorized();
        $this->withToken('wrong')->getJson('/api/marketing/vendor-activity')->assertUnauthorized();
        foreach (['approve', 'settings', 'read'] as $path) {
            $this->assertContains($this->marketing('POST', "rebates/{$path}")->status(), [404, 405]);
        }
        $this->marketing('PUT', 'rebates/amounts', $this->amounts(1))->assertStatus(422)->assertJsonValidationErrors('by');
        foreach ([[[[1, 101, 0, 0]], 'percent'], [[[1, 0, 0, -5]], 'parcel'], [[[1, 0, 1001, 0]], 'parcel'], [[[1, 5, 5, 5], [1, 6, 6, 6]], 'parcel']] as [$steps, $unit]) {
            $this->marketing('PUT', 'rebates/amounts', $this->amounts(1, $steps, $unit) + ['by' => 'x'])->assertStatus(422);
        }
    }

    public function test_an_approved_month_stays_as_it_was_and_nothing_reaches_the_books(): void
    {
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        $ok = fn (array $keys, int $version = 2, string $month = '2026-12') => $this->postJson($this->url('/approve'), ['month' => $month, 'version' => $version, 'vendors' => $keys]);
        $ok(['mint leaf'], 1)->assertStatus(409);
        $ok(['mint leaf'], 2, '2027-01')->assertStatus(422);
        $ok(['mint leaf'])->assertOk()->assertJsonPath('totals.approved', 110);
        $ok(['mint leaf'])->assertOk();
        $this->assertSame(1, VendorRebate::count());

        // New amounts and a late invoice change what is open, not what was approved.
        $this->putJson($this->url('/amounts'), $this->amounts(2, [[1, 1, 1, 1]]))->assertOk();
        $this->invoices['40009'] = [2, '2026-12-30', 'Mint Leaf', 0, 200, 0];
        $this->postJson($this->url('/read'), ['month' => '2026-12'])->assertOk()->assertJsonPath('reading.waiting', true);
        $this->artisan('vendors:rebates');
        $mint = $this->row($book = $this->getJson($this->url())->json(), 'mint leaf');
        $this->assertEquals([11, 110, 20, 'approved', ['parcels' => 13, 'was' => 11], 'Boss'], [$mint['parcels'], $mint['rebate'], $mint['split']['home']['rate'], $mint['state'], $mint['since'], $mint['approved_by']]);
        $this->assertSame(11, VendorRebateParcel::whereDateOn('month', '2026-12-01')->where('vendor_key', 'mint leaf')->count());
        $this->assertEquals(2, $this->row($book, 'Paper Moon')['rebate']);

        $this->putJson($this->url("/{$mint['id']}/given"), ['given_on' => '2027-01-02', 'note' => 'With the COD of 2 January'])->assertOk()->assertJsonPath('totals.given', 110);
        $this->deleteJson($this->url("/{$mint['id']}"))->assertStatus(422);
        $this->putJson($this->url("/{$mint['id']}/given"), ['given_on' => null])->assertOk();
        $this->deleteJson($this->url("/{$mint['id']}"))->assertOk()->assertJsonPath('totals.approved', 0);

        $this->assertSame([0, 0], [Transaction::count(), CodCashout::count()]);
    }

    public function test_a_month_read_before_it_ended_is_not_approved(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 23:00', 'Asia/Kathmandu'));
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:20', 'Asia/Kathmandu'));
        $try = fn () => $this->postJson($this->url('/approve'), ['month' => '2026-12', 'version' => 2, 'vendors' => ['mint leaf']]);
        $try()->assertStatus(422)->assertJsonPath('message', 'The DMS has not been read since this month ended. Press Read now first.');
        $this->postJson($this->url('/read'), ['month' => '2026-12']);
        $this->artisan('vendors:rebates');
        $try()->assertOk();
    }

    public function test_when_the_dms_fails_the_figures_from_before_stay(): void
    {
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        $this->down = true;
        $this->postJson($this->url('/read'), ['month' => '2026-12']);
        $this->artisan('vendors:rebates');
        $this->assertNotNull($this->getJson($this->url())->json('reading.problem'));
        $this->assertSame(3, VendorChargeMonth::whereDateOn('month', '2026-12-01')->count());

        $this->down = false;
        $this->invoices = [];
        $this->postJson($this->url('/read'), ['month' => '2026-12']);
        $this->artisan('vendors:rebates');
        $this->assertStringContainsString('no invoices', $this->getJson($this->url())->json('reading.problem'));
        $this->assertEquals([3, 119], [VendorChargeMonth::whereDateOn('month', '2026-12-01')->count(), $this->getJson($this->url())->json('totals.rebate')]);
    }

    public function test_looking_setting_an_amount_and_approving_are_grants_of_their_own(): void
    {
        $this->on();
        $clerk = $this->person('Clerk');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'company_admin']);
        $grant = fn (string $action) => CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'module_key' => 'vendor_rebates', 'action' => $action]);
        $grant('view');
        $this->actingAs($clerk);
        $this->getJson($this->url())->assertOk();
        $this->getJson($this->url('/download?month=2026-12'))->assertForbidden();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertForbidden();
        $grant('edit');
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        $this->get($this->url('/download?month=2026-12'))->assertOk();
        $this->postJson($this->url('/approve'), ['month' => '2026-12', 'version' => 2, 'vendors' => ['mint leaf']])->assertForbidden();
        $this->putJson($this->url('/settings'), ['enabled' => false])->assertForbidden();
    }

    public function test_who_stopped_and_who_sends_less(): void
    {
        $this->report = [
            '2020-01-01' => [['Mint Leaf', '2027-01-02', 900], ['Long Gone', '2024-05-01', 400], ['twice here', '2023-04-04', 453], ['Twice Here (Main)', '2026-12-31', 2402]],
            '2026-12-04' => [['Mint Leaf', '2027-01-02', 20], ['Twice Here', '2026-12-31', 5]],
            '2026-11-04' => [['Mint Leaf', '2026-12-03', 60]],
            '2026-12-27' => [['Mint Leaf', '2027-01-02', 2]],
        ];
        DmsVendorAccount::create(['company_id' => $this->company->id, 'config_id' => DmsSyncConfig::value('id'), 'dms_vendor_ref' => '7', 'vendor_name' => 'Never Sent', 'is_active' => true])->forceFill(['phone' => '9800000007'])->save();

        $this->artisan('vendors:activity');
        $this->assertSame([], $this->asked, 'Nothing is read until marketing asks.');
        $this->marketing('GET', 'vendor-activity')->assertOk()->assertJson(['read_at' => null, 'vendors' => []]);
        $this->artisan('vendors:activity')->assertSuccessful();
        $this->assertSame(['2026-12-04 to 2027-01-02', '2020-01-01 to 2027-01-02', '2026-11-04 to 2026-12-03', '2026-12-27 to 2027-01-02'], $this->asked);

        $got = collect($this->marketing('GET', 'vendor-activity')->json('vendors'))->keyBy('name');
        $this->assertEquals(['name' => 'Mint Leaf', 'phone' => null, 'last_parcel_on' => '2027-01-02', 'week' => 2, 'month' => 20, 'before' => 60, 'ever' => 900, 'charges_ever' => 1050], $got['Mint Leaf']);
        $this->assertEquals(['2024-05-01', 0, 0, 400], [$got['Long Gone']['last_parcel_on'], $got['Long Gone']['month'], $got['Long Gone']['before'], $got['Long Gone']['ever']]);
        // Two accounts of one name are one shop, and it is still sending.
        $this->assertEquals(['2026-12-31', 2855], [$got['Twice Here']['last_parcel_on'], $got['Twice Here']['ever']]);
        $this->assertEquals([null, 0, '9800000007'], [$got['Never Sent']['last_parcel_on'], $got['Never Sent']['ever'], $got['Never Sent']['phone']]);
        $this->assertCount(4, $got);

        // The last week hourly, the last month every three hours, the rest once a day.
        $this->asked = [];
        $this->travel(61)->minutes();
        $this->artisan('vendors:activity');
        $this->assertSame(['2026-12-27 to 2027-01-02'], $this->asked);
        $this->travelTo(CarbonImmutable::parse('2027-01-02 23:30', 'Asia/Kathmandu'));
        $this->artisan('vendors:activity');
        $this->assertCount(1, $this->asked, 'Nothing at night.');
    }

    public function test_with_a_stretch_missing_no_vendor_is_named_and_a_failure_keeps_what_was_there(): void
    {
        $this->marketing('GET', 'vendor-activity');
        $this->artisan('vendors:activity');
        $kept = VendorActivity::sole();
        $this->down = true;
        $this->travel(4)->hours();
        $this->artisan('vendors:activity')->assertSuccessful();
        $answer = $this->marketing('GET', 'vendor-activity')->json();
        $this->assertNotNull($answer['problem']);
        $this->assertCount(1, $answer['vendors']);

        $kept->refresh()->update(['stretches' => array_diff_key($kept->stretches, ['before' => 1])]);
        $this->assertSame([null, []], [$this->marketing('GET', 'vendor-activity')->json('read_at'), $this->marketing('GET', 'vendor-activity')->json('vendors')]);

        $this->down = false;
        $this->asked = [];
        $this->travel(3)->days();
        $this->artisan('vendors:activity');
        $this->assertSame([], $this->asked, 'Marketing stopped asking.');
    }
}
