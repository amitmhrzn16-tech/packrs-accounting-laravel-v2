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
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Vendors\Rebates\RebateRule;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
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
        '40001' => [600, '2026-12-03', 'Mint Leaf', 500, 40000, 20000],
        '40002' => [500, '2026-12-31', 'mint  leaf (Head Office)', 0, 30000, 25000],
        '40003' => [10, '2026-12-12', 'Paper Moon', 0, 1000, 0],
        '40004' => [4, '2026-12-15', 'Cheap Chips', 0, 20, 0],
        '40005' => [90, '2026-11-30', 'Mint Leaf', 0, 9000, 0],
        '40006' => [7, '2027-01-01', 'Mint Leaf', 0, 700, 0],
    ];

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
        $this->asked[] = "invoices {$q['from_invoice_date']} to {$q['to_invoice_date']}";
        $rows = array_filter($this->invoices, fn ($i) => $i[1] >= $q['from_invoice_date'] && $i[1] <= $q['to_invoice_date']);
        $html = '<table><tr><th>Proforma Invoice ID</th><th>Total Package</th><th>Date of Issue</th><th>Vendor Name</th><th>Package Charge</th><th>Pick Up Charge</th><th>Rider Charge</th><th>Courier Charge</th><th>Proforma Invoice Status</th></tr>';
        foreach ($rows as $n => $i) {
            $html .= "<tr><td>{$n}</td><td>{$i[0]}</td><td>{$i[1]}</td><td>{$i[2]}</td><td>5000</td><td>{$i[3]}</td><td>{$i[4]}</td><td>{$i[5]}</td><td>Paid</td></tr>";
        }

        return Http::response($html.($rows ? '<tr><th>No. of Invoices: '.count($rows).'</th></tr>' : '').'</table>');
    }

    private function url(string $path = ''): string
    {
        return "/api/companies/{$this->company->id}/vendor-rebates{$path}";
    }

    private function on(): void
    {
        $this->putJson($this->url('/settings'), ['enabled' => true])->assertOk()->assertJsonPath('on', true)->assertJsonPath('reading.waiting', true);
        $this->artisan('vendors:rebates')->assertSuccessful();
    }

    private function amounts(int $version, array $steps = [[1, 5], [1000, 10]], string $unit = 'parcel'): array
    {
        return ['version' => $version, 'unit' => $unit, 'steps' => array_map(fn ($s) => ['from' => $s[0], 'rate' => $s[1]], $steps)];
    }

    private function marketing(string $method, string $path, array $data = [])
    {
        return $this->withToken('shared-already')->json($method, "/api/marketing/{$path}", $data);
    }

    private function row(array $book, string $vendor): array
    {
        return collect($book['rows'])->firstWhere('vendor', $vendor) ?? $this->fail("{$vendor} is not listed.");
    }

    public function test_the_rule(): void
    {
        $rule = new RebateRule('parcel', [['from' => 500, 'rate' => 5.0], ['from' => 1000, 'rate' => 10.0]]);
        $this->assertSame([0.0, 500, 1], [$rule->of(499, 50000)['amount'], $rule->of(499, 50000)['next']['from'], $rule->of(499, 50000)['next']['more']]);
        $this->assertSame(2500.0, $rule->of(500, 50000)['amount']);
        // The step counts for all of the month's parcels, not only for those above it.
        $this->assertSame(10000.0, $rule->of(1000, 100000)['amount']);
        $this->assertNull($rule->of(1000, 100000)['next']);
        // Never more than what was charged.
        $this->assertSame([300.0, true], [$rule->of(1000, 300)['amount'], $rule->of(1000, 300)['capped']]);
        $this->assertSame(1234.57, (new RebateRule('percent', [['from' => 1, 'rate' => 10.0]]))->of(3, 12345.67)['amount']);
        $this->assertSame(0.0, (new RebateRule('parcel', []))->of(5000, 100000)['amount']);
        $this->assertSame(0.0, $rule->of(5000, 100000, ['unit' => 'parcel', 'rate' => 0.0])['amount']);
        $this->assertSame(20000.0, $rule->of(10, 100000, ['unit' => 'percent', 'rate' => 20.0])['amount']);
    }

    public function test_it_is_off_and_without_an_amount_until_somebody_sets_one(): void
    {
        $this->artisan('vendors:rebates')->assertSuccessful();
        $this->assertSame([], $this->asked);
        $this->postJson($this->url('/read'))->assertStatus(422);

        $this->on();
        $this->assertSame(['invoices 2027-01-01 to 2027-01-02', 'invoices 2026-12-01 to 2026-12-31'], $this->asked);
        $book = $this->getJson($this->url())->assertOk()->json();
        // In the first days of a month the one that just ended is shown.
        $this->assertSame(['2026-12', true, true, 0], [$book['month'], $book['over'], $book['whole'], $book['totals']['rebate']]);
        $this->artisan('vendors:rebates');
        $this->assertCount(2, $this->asked, 'Twice a day is enough.');
    }

    public function test_a_month_is_its_invoices_added_up_and_the_step_counts_for_all_parcels(): void
    {
        $this->on();
        $book = $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk()->json();

        $mint = $this->row($book, 'mint leaf');
        // Two invoices, one shop. No pickup charge, and nothing of November or January.
        $this->assertEquals([1100, 115000, 104.55, 10, 1000, 11000, 104000], [$mint['parcels'], $mint['charges'], $mint['average'], $mint['rate'], $mint['from'], $mint['rebate'], $mint['kept']]);
        $this->assertCount(2, $mint['invoices']);
        $moon = $this->row($book, 'Paper Moon');
        $this->assertEquals([50, 990], [$moon['rebate'], $moon['next']['more']]);
        $chips = $this->row($book, 'Cheap Chips');
        $this->assertEquals([20, false], [$chips['rebate'], $chips['capped']]);
        $this->assertEquals(['vendors' => 3, 'with_rebate' => 3, 'parcels' => 1114, 'charges' => 116020, 'rebate' => 11070, 'kept' => 104950, 'open' => 11070, 'approved' => 0, 'given' => 0], $book['totals']);

        $book = $this->putJson($this->url('/amounts'), $this->amounts(2, [[1, 6]]))->json();
        $this->assertTrue($this->row($book, 'Cheap Chips')['capped']);
        $this->assertEquals(20, $this->row($book, 'Cheap Chips')['rebate']);
    }

    public function test_both_sites_set_the_same_amounts_and_neither_overwrites_the_other_unseen(): void
    {
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk()->assertJsonPath('setting.version', 2);
        $there = $this->marketing('GET', 'rebates?month=2026-12')->assertOk()->json();
        $this->assertSame($this->getJson($this->url('?month=2026-12'))->json('setting'), $there['setting']);
        $this->assertEquals(11070, $there['totals']['rebate']);
        $this->assertArrayNotHasKey('invoices', $there['rows'][0]);

        // Marketing changes it, and accounting shows that at once, with who and where.
        $this->marketing('PUT', 'rebates/amounts', $this->amounts(2, [[1, 10]], 'percent') + ['by' => 'Sita'])->assertOk()->assertJsonPath('setting.version', 3);
        $here = $this->getJson($this->url('?month=2026-12'))->json();
        $this->assertEquals(['unit' => 'percent', 'steps' => [['from' => 1, 'rate' => 10]], 'version' => 3], $here['setting']);
        $this->assertEquals(11500, $this->row($here, 'mint leaf')['rebate']);
        $this->assertSame(['Sita', 'marketing'], [$here['changes'][0]['changed_by'], $here['changes'][0]['changed_in']]);

        // A page opened before that can't undo it. It gets the new amounts to look at.
        $this->putJson($this->url('/amounts'), $this->amounts(2, [[1, 50]]))->assertStatus(409)->assertJsonPath('setting.version', 3)->assertJsonPath('setting.unit', 'percent');
        $this->marketing('PUT', 'rebates/vendor', ['version' => 2, 'vendor' => 'Paper Moon', 'unit' => 'parcel', 'rate' => 3, 'by' => 'Sita'])->assertStatus(409);

        $this->marketing('PUT', 'rebates/vendor?month=2026-12', ['version' => 3, 'vendor' => 'PAPER moon', 'unit' => 'parcel', 'rate' => 3, 'by' => 'Sita'])->assertOk();
        $this->assertEquals([30, true], [$this->row($this->getJson($this->url())->json(), 'Paper Moon')['rebate'], $this->row($this->getJson($this->url())->json(), 'Paper Moon')['own'] !== null]);
        $this->putJson($this->url('/vendor'), ['version' => 4, 'vendor' => 'Paper Moon', 'rate' => null])->assertOk();
        $this->assertEquals(100, $this->row($this->getJson($this->url())->json(), 'Paper Moon')['rebate']);
        $this->putJson($this->url('/vendor'), ['version' => 5, 'vendor' => 'Nobody', 'unit' => 'parcel', 'rate' => 3])->assertStatus(422);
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
        $this->marketing('PUT', 'rebates/amounts', $this->amounts(1, [[1, 101]], 'percent') + ['by' => 'x'])->assertStatus(422);
        $this->marketing('PUT', 'rebates/amounts', $this->amounts(1, [[1, -5]]) + ['by' => 'x'])->assertStatus(422);
        $this->marketing('PUT', 'rebates/amounts', $this->amounts(1, [[1, 5], [1, 6]]) + ['by' => 'x'])->assertStatus(422);
    }

    public function test_an_approved_month_stays_as_it_was_and_nothing_reaches_the_books(): void
    {
        $this->on();
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
        $ok = fn (array $keys, int $version = 2, string $month = '2026-12') => $this->postJson($this->url('/approve'), ['month' => $month, 'version' => $version, 'vendors' => $keys]);
        $ok(['mint leaf'], 1)->assertStatus(409);
        $ok(['mint leaf'], 2, '2027-01')->assertStatus(422);
        $ok(['mint leaf'])->assertOk()->assertJsonPath('totals.approved', 11000);
        $ok(['mint leaf'])->assertOk();
        $this->assertSame(1, VendorRebate::count());

        // New amounts and a late invoice change what is open, not what was approved.
        $this->putJson($this->url('/amounts'), $this->amounts(2, [[1, 1]]))->assertOk();
        $this->invoices['40009'] = [100, '2026-12-30', 'Mint Leaf', 0, 9999, 0];
        $this->postJson($this->url('/read'), ['month' => '2026-12'])->assertOk()->assertJsonPath('reading.waiting', true);
        $this->artisan('vendors:rebates');
        $mint = $this->row($book = $this->getJson($this->url())->json(), 'mint leaf');
        $this->assertEquals([1100, 11000, 'approved', 1200, 'Boss'], [$mint['parcels'], $mint['rebate'], $mint['state'], $mint['since']['parcels'], $mint['approved_by']]);
        $this->assertEquals(10, $this->row($book, 'Paper Moon')['rebate']);

        $this->putJson($this->url("/{$mint['id']}/given"), ['given_on' => '2027-01-02', 'note' => 'With the COD of 2 January'])->assertOk()->assertJsonPath('totals.given', 11000);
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
        $this->assertSame(3, VendorChargeMonth::whereDateOn('month', '2026-12-01')->count());
    }

    public function test_setting_an_amount_and_approving_are_two_grants(): void
    {
        $this->on();
        $clerk = $this->person('Clerk');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'company_admin']);
        foreach (['view', 'edit'] as $action) {
            CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'module_key' => 'vendor_rebates', 'action' => $action]);
        }
        $this->actingAs($clerk);
        $this->putJson($this->url('/amounts'), $this->amounts(1))->assertOk();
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
