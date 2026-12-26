<?php

namespace Tests\Feature;

use App\Models\CashoutCancelledInvoice;
use App\Models\CashoutInvoiceSetting;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsInvoice;
use App\Models\DmsInvoiceRequest;
use App\Models\DmsReadyVendor;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorLedgerEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorHold;
use App\Models\VendorInvoiceDay;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\Invoices\InvoiceNumbers;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Making a vendor's DMS invoice from here, and keeping back part of its COD.
 *
 * What must not happen: an invoice nobody pressed for, two for one press, a
 * press reported as done that was not, or held money that is lost, paid twice
 * or booked as a charge.
 */
class MakeDmsInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    /** number => [vendor, cod, pickup, delivery, status] */
    private array $parcels = [];

    /** number => [vendor, parcels, cod, pickup, rider] */
    private array $invoices = [];

    /** number => [vendor, issued on, package amount, rider charge, courier charge, status] on the page for cancelled invoices */
    private array $gone = [];

    /** What the DMS does when it is asked: makes it, says no, or makes it and never answers. */
    private string $mood = 'makes';

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        config(['services.dms.live_sync' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 11:00', 'Asia/Kathmandu'));
        Sleep::fake();

        $this->user = User::create([
            'name' => 'Admin', 'email' => 'making@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->user->id,
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['banking', 'cod_cashout'], $this->user);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'role' => 'company_admin']);
        DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1',
        ]);
        CashoutInvoiceSetting::create(['company_id' => $this->company->id, 'enabled' => true, 'making_enabled' => true, 'start_from' => '2026-12-20']);

        $this->parcels = [
            'AA11BB22' => ['Sample Shop', 3000, 0, 100, 'Verified'],
            'CC33DD44' => ['Sample Shop', 2000, 50, 150, 'Verified'],
            'EE55FF66' => ['Second Shop', 0, 0, 120, 'Verified'],
        ];
        $this->invoices = ['30001' => ['Sample Shop', 2, 900, 0, 100]];

        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->answer($r));
        $this->actingAs($this->user);
    }

    private function answer(Request $r): mixed
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        if ($path === '/dmsadmin/login') {
            return Http::response($r->method() === 'GET' ? '<form action="/dmsadmin/login"><input name="username"><input name="password"></form>' : '<h1>Dashboard</h1>');
        }
        if ($path === '/dmsadmin/invoice/generate-invoice') {
            return Http::response($this->generatePage($q));
        }
        if ($path === '/dmsadmin/package') {
            $rows = '';
            foreach ($this->parcels as $number => $p) {
                $rows .= "<tr data-href=\"/dmsadmin/package/view/1\"><td></td><td>{$number}</td><td>{$p[0]}</td><td>2026/12/2".strlen($p[0]) % 10 .'</td><td>Verified</td></tr>';
            }

            return Http::response('<table class="table packages-list"><tr><th></th><th>Package ID</th><th>Vendor Name</th><th>Created Date</th><th>Status</th></tr>'.$rows.'</table>');
        }
        if ($path === '/dmsadmin/invoice/insertInvoicePackages' && $r->method() === 'POST') {
            $this->sent[] = $r->data();
            if ($this->mood !== 'refuses') {
                $picked = array_intersect_key($this->parcels, array_flip($r->data()['invoice_package_numbers']));
                $this->parcels = array_diff_key($this->parcels, $picked);
                $this->invoices['30002'] = [reset($picked)[0], count($picked), array_sum(array_column($picked, 1)), array_sum(array_column($picked, 2)), array_sum(array_column($picked, 3))];
            }

            return $this->mood === 'silent' ? Http::response('', 504) : Http::response(['success' => $this->mood !== 'refuses']);
        }
        if ($path === '/dmsadmin/invoice') {
            if ($this->mood === 'gone' && $this->sent !== []) {
                return Http::response('down', 500);
            }

            return Http::response($this->invoicePage());
        }
        if ($path === '/dmsadmin/invoice/cancelled-invoice') {
            return $this->mood === 'no cancelled' ? Http::response('down', 500) : Http::response($this->cancelledPage());
        }
        if ($path === '/dmsadmin/reports/load-cod-report') {
            return Http::response(['success' => true, 'totals' => [], 'totalRows' => 3, 'currentPage' => 1, 'totalPages' => 1, 'data' => [
                ['vendor_name' => 'Sample Shop', 'total_left_for_invoice' => '2', 'total_ready_to_bill_amount' => '5,000'],
                ['vendor_name' => 'Second Shop', 'total_left_for_invoice' => '1', 'total_ready_to_bill_amount' => '0'],
                ['vendor_name' => 'Settled Shop', 'total_left_for_invoice' => '0', 'total_ready_to_bill_amount' => '0'],
            ]]);
        }

        return Http::response('not here', 404);
    }

    private function generatePage(array $q): string
    {
        $shops = ['7' => 'Sample Shop (Main)', '8' => 'Second Shop', '9' => 'Twin', '10' => 'Twin (Branch)', '11' => 'Twin (Other)'];
        $html = '<form><input type="hidden" name="csrf_test_name" value="tok3n"><select name="vendor"><option value="">Select Vendor</option>';
        foreach ($shops as $id => $name) {
            $html .= "<option value=\"{$id}\">{$name}</option>";
        }
        $html .= '</select></form><div class="generate-invoice-body-wrap"><input type="hidden" name="cancelled" value="">';
        if (empty($q['vendor'])) {
            return $html.'<p>Use Filter to Get The Data.</p></div>';
        }
        $html .= '<table><thead><tr><th><input type="checkbox"></th><th>P. ID</th><th>Vendor Name</th><th>Customer Name</th><th>Customer Contact</th><th>Customer Address</th>'
            .'<th>P. Amount</th><th>Pick Up Charge</th><th>Delivery Charge</th><th>Status</th><th>Remarks</th></tr></thead><tbody>';
        foreach ($this->parcels as $number => $p) {
            if (str_starts_with($shops[$q['vendor']], $p[0])) {
                $html .= "<tr><td><input type=\"checkbox\" name=\"invoice_package_numbers[]\" value=\"{$number}\"></td><td>{$number}</td><td>{$p[0]}</td><td>Buyer</td><td>-</td><td>Patan</td>"
                    .'<td>'.number_format($p[1])."</td><td>{$p[2]}</td><td>{$p[3]}</td><td>{$p[4]}</td><td></td></tr>";
            }
        }

        return $html.'</tbody></table></div>';
    }

    private function invoicePage(): string
    {
        $html = '<table><thead><tr><th></th><th>Proforma Invoice ID</th><th>Total Package</th><th>Date of Issue</th><th>Vendor Name</th><th>Package Charge</th>'
            .'<th>Pick Up Charge</th><th>Rider Charge</th><th>Courier Charge</th><th>Proforma Invoice Status</th></tr></thead><tbody>';
        foreach ($this->invoices as $n => $i) {
            $html .= "<tr><td></td><td>{$n}</td><td>{$i[1]}</td><td>2026-12-27</td><td>{$i[0]}</td><td>{$i[2]}</td><td>{$i[3]}</td><td>{$i[4]}</td><td>0</td><td>Unpaid</td></tr>";
        }

        return $html.'<tr><th>Total</th><th colspan="9">No. of Invoices: '.count($this->invoices).'</th></tr></tbody></table>';
    }

    /** Every shop's, whatever the filter says: the panel's filters fall open. */
    private function cancelledPage(): string
    {
        $html = '<table><tr><th></th><th>Branch</th><th>P. ID</th><th>Total Package</th><th>Date of Issue</th><th>Vendor Name</th><th>Package Charge</th>'
            .'<th>Pick Up Charge</th><th>Rider Charge</th><th>Courier Charge</th><th>Proforma Invoice Status</th><th>Action</th></tr>';
        foreach ($this->gone as $n => $i) {
            $html .= "<tr><td></td><td>Main</td><td>{$n}</td><td>1</td><td>{$i[1]}</td><td>{$i[0]}</td><td>{$i[2]}</td><td>0</td><td>{$i[3]}</td><td>{$i[4]}</td><td>{$i[5]}</td><td></td></tr>";
        }

        return $html.'<tr><th></th><th></th><th>Total</th><th>No. of Invoices: '.count($this->gone).'</th></tr></table>';
    }

    private function url(string $path): string
    {
        return "/api/companies/{$this->company->id}/{$path}";
    }

    private function press(array $with = []): TestResponse
    {
        return $this->postJson($this->url('ready-to-invoice'), $with + ['vendor' => 'Sample Shop', 'parcels' => ['AA11BB22', 'CC33DD44']]);
    }

    public function test_the_list_has_the_vendors_that_are_due_first_with_what_the_dms_would_invoice(): void
    {
        // Second Shop is invoiced on Sundays and was last week. Sample Shop has an invoice of today already.
        CashoutInvoiceSetting::query()->update(['days_learnt_at' => now()]);
        VendorInvoiceDay::create(['company_id' => $this->company->id, 'vendor_name' => 'Second Shop', 'days' => ['Sunday' => [20, 24]], 'invoices' => 20, 'last_issued_on' => '2026-12-20']);
        VendorInvoiceDay::create(['company_id' => $this->company->id, 'vendor_name' => 'Sample Shop', 'days' => [], 'every_days' => 9, 'invoices' => 12, 'last_issued_on' => '2026-12-18']);
        $this->artisan('dms:fill-cashouts')->assertSuccessful();

        $got = $this->getJson($this->url('ready-to-invoice'))->assertOk()->assertJsonPath('enabled', true)->json('vendors');

        $this->assertSame(['Second Shop', 'Sample Shop'], array_column($got, 'vendor_name'));
        $this->assertSame(['state' => 'today', 'on' => '2026-12-27', 'last' => '2026-12-20', 'days' => ['Sunday'], 'every' => null], $got[0]['due']);
        // Nine days on is a Tuesday, and invoices here are only made on Sundays.
        $this->assertSame(['later', '2027-01-10'], [$got[1]['due']['state'], $got[1]['due']['on']]);
        // Counted from its last invoice, and never called late: it is a guess.
        $this->travelTo(CarbonImmutable::parse('2027-01-10 11:00', 'Asia/Kathmandu'));
        $this->assertSame('likely', collect($this->getJson($this->url('ready-to-invoice'))->json('vendors'))->firstWhere('vendor_name', 'Sample Shop')['due']['state']);
        // Only the vendor that is due was read parcel by parcel, and none of its customers is kept.
        $this->assertSame([['parcels' => 1, 'cod' => 0, 'charges' => 120], null], array_column($got, 'verified'));
        $this->assertSame(['Second Shop'], DmsReadyVendor::pluck('vendor_name')->all());
        $this->assertSame([], $this->sent, 'a reading never makes an invoice');
    }

    public function test_a_name_the_report_escapes_is_the_same_vendor(): void
    {
        $this->assertTrue(VendorName::same('Asha&#039;s Shop', "Asha's Shop"));
        $this->assertTrue(VendorName::same('Asha&amp;#039;s Bags &amp;amp; Shoes', "Asha's Bags & Shoes"));
        $this->assertFalse(VendorName::same('Bags & Shoes', 'Bags Shoes'));
    }

    public function test_a_missed_day_is_late_and_days_set_by_hand_win(): void
    {
        CashoutInvoiceSetting::query()->update(['days_learnt_at' => now()]);
        VendorInvoiceDay::create(['company_id' => $this->company->id, 'vendor_name' => 'Second Shop', 'days' => ['Friday' => [20, 24]], 'invoices' => 20, 'last_issued_on' => '2026-12-18']);
        $this->artisan('dms:fill-cashouts')->assertSuccessful();
        $due = fn () => collect($this->getJson($this->url('ready-to-invoice'))->json('vendors'))->firstWhere('vendor_name', 'Second Shop')['due'];

        $this->assertSame(['late', '2026-12-25'], [$due()['state'], $due()['on']]);

        Vendor::create(['company_id' => $this->company->id, 'name' => 'Second Shop', 'payment_days' => 'Monday', 'is_active' => true, 'created_by' => $this->user->id]);
        // The first Monday after its last invoice.
        $this->assertSame(['late', '2026-12-21', ['Monday']], [$due()['state'], $due()['on'], $due()['days']]);
    }

    public function test_an_invoice_moves_the_vendor_on_to_its_next_day(): void
    {
        CashoutInvoiceSetting::query()->update(['days_learnt_at' => now()]);
        VendorInvoiceDay::create(['company_id' => $this->company->id, 'vendor_name' => 'Second Shop', 'days' => ['Sunday' => [20, 24]], 'invoices' => 20, 'last_issued_on' => '2026-12-20']);
        $this->artisan('dms:fill-cashouts')->assertSuccessful();
        $this->travel(1)->minutes();

        $this->press(['vendor' => 'Second Shop', 'parcels' => ['EE55FF66']])->assertOk()->assertJsonPath('state', 'made');

        $this->assertNull(collect($this->getJson($this->url('ready-to-invoice'))->json('vendors'))->firstWhere('vendor_name', 'Second Shop'));
    }

    public function test_the_day_each_parcel_was_created_comes_from_the_dms_parcel_list(): void
    {
        // The list has another shop's parcel on it too, as it does when its filter falls open.
        $this->getJson($this->url('ready-to-invoice/dates?vendor=Sample%20Shop'))->assertOk()
            ->assertExactJson(['dates' => ['AA11BB22' => '2026-12-21', 'CC33DD44' => '2026-12-21']]);
        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'package_status[0]=9') && str_contains($r->url(), 'from_date=2026-06-27'));

        $this->parcels = [];
        $this->getJson($this->url('ready-to-invoice/dates?vendor=Sample%20Shop'))->assertOk()->assertExactJson(['dates' => []]);
    }

    public function test_the_parcel_dates_go_to_the_dms_own_filter(): void
    {
        $this->getJson($this->url('ready-to-invoice/parcels?vendor=Sample%20Shop&from=2026-12-01&to=2026-12-10'))->assertOk();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'from_date=2026-12-01') && str_contains($r->url(), 'to_date=2026-12-10'));

        $this->getJson($this->url('ready-to-invoice/parcels?vendor=Sample%20Shop&from=2026-12-10&to=2026-12-01'))->assertStatus(422);
    }

    public function test_nothing_is_asked_of_the_dms_while_it_is_switched_off(): void
    {
        $this->putJson($this->url('ready-to-invoice/settings'), ['enabled' => false])->assertOk()->assertJsonPath('enabled', false);

        $this->getJson($this->url('ready-to-invoice/parcels?vendor=Sample%20Shop'))->assertStatus(422);
        $this->press()->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_it_shows_only_the_verified_parcels_of_that_vendor(): void
    {
        $this->parcels['GG77HH88'] = ['Sample Shop', 700, 0, 100, 'Delivered'];

        $this->getJson($this->url('ready-to-invoice/parcels?vendor=Sample%20Shop'))->assertOk()
            ->assertJsonPath('vendor', 'Sample Shop (Main)')->assertJsonCount(2, 'parcels')
            ->assertJsonPath('parcels.0', ['number' => 'AA11BB22', 'customer' => 'Buyer', 'address' => 'Patan', 'cod' => 3000, 'pickup' => 0, 'delivery' => 100]);
    }

    public function test_a_name_two_dms_vendors_share_is_left_to_a_person(): void
    {
        $this->getJson($this->url('ready-to-invoice/parcels?vendor=Twin%20(Shop)'))->assertStatus(422)
            ->assertJsonPath('message', 'The DMS has two vendors by that name, so make this invoice there.');
        $this->getJson($this->url('ready-to-invoice/parcels?vendor=Nobody'))->assertStatus(422);
    }

    public function test_one_press_makes_one_invoice_and_its_waiting_cashout(): void
    {
        $this->press()->assertOk()->assertJsonPath('state', 'made')->assertJsonPath('number', '30002');

        $this->assertCount(1, $this->sent);
        $this->assertSame(['AA11BB22', 'CC33DD44'], $this->sent[0]['invoice_package_numbers']);
        $this->assertSame('tok3n', $this->sent[0]['csrf_test_name']);
        $cashout = CodCashout::sole();
        $this->assertSame(['30002', 'pending', null], [$cashout->reference_no, $cashout->status, $cashout->payment_method]);
        $this->assertEquals([5000, 250, 50, 4690], [$cashout->total_cod_payment, $cashout->inside_valley_charges, $cashout->additional_charges, $cashout->cashout_amount]);
        $this->assertSame('made', DmsInvoiceRequest::sole()->state);

        // The next reading finds it done already.
        $this->artisan('dms:fill-cashouts')->assertSuccessful();
        $this->assertSame(1, CodCashout::where('reference_no', '30002')->count());
        $this->press()->assertStatus(422);
        $this->assertCount(1, $this->sent);
    }

    private function openCancelled(): array
    {
        return $this->getJson($this->url('ready-to-invoice/parcels?vendor=Sample%20Shop'))->assertOk()->json('cancelled');
    }

    public function test_unpaid_cancelled_invoices_come_off_the_payment_once(): void
    {
        $this->gone = [
            '30001' => ['Sample Shop', '2026-12-20', 900, 0, 145, 'Unpaid'],
            '29990' => ['Sample Shop', '2026-12-02', 0, 20, 0, 'Unpaid'],
            '29991' => ['Sample Shop', '2026-12-03', 500, 0, 0, 'Unpaid'],
            '29992' => ['Sample Shop', '2026-12-04', 0, 60, 0, 'Paid'],
            '29993' => ['Second Shop', '2026-12-05', 0, 70, 0, 'Unpaid'],
        ];
        // Oldest first, and not the one with no charge, the paid one or another shop's.
        $this->assertSame(['rows' => [
            ['number' => '29990', 'issued_on' => '2026-12-02', 'parcels' => 1, 'charge' => 20, 'earlier' => false],
            ['number' => '30001', 'issued_on' => '2026-12-20', 'parcels' => 1, 'charge' => 145, 'earlier' => false],
        ], 'taken_on' => null], $this->openCancelled());

        $this->press(['cancelled' => ['29993']])->assertStatus(422);
        $this->press(['cancelled' => ['29992']])->assertStatus(422);
        $this->assertSame([], $this->sent);

        $this->press(['parcels' => ['AA11BB22'], 'cancelled' => ['29990', '30001'], 'hold_amount' => 100, 'hold_reason' => 'Damaged item'])
            ->assertOk()->assertJsonPath('state', 'made')->assertJsonPath('message', null)->assertJsonPath('cashout.cashout_amount', '2625.00');
        $cashout = CodCashout::sole();
        $this->assertEquals([2900, 100, 165, 2625], [$cashout->total_cod_payment, $cashout->inside_valley_charges, $cashout->cancellation_charges, $cashout->cashout_amount]);
        $this->assertSame('Cancelled invoices: 29990, 30001', $cashout->description);
        $this->assertSame([], array_filter($this->sent[0], fn ($k) => ! in_array($k, ['csrf_test_name', 'invoice_package_numbers', 'cancelled'], true), ARRAY_FILTER_USE_KEY));

        // The DMS still says Unpaid, and it isn't offered again.
        $this->assertSame([], $this->openCancelled()['rows']);
        $this->travel(11)->minutes();
        $this->press(['parcels' => ['CC33DD44'], 'cancelled' => ['30001']])->assertStatus(422);

        // The next reading keeps the charge where it is.
        $this->artisan('dms:fill-cashouts')->assertSuccessful();
        $this->assertEquals([165, 2625], [$cashout->fresh()->cancellation_charges, $cashout->fresh()->cashout_amount]);
        $cashout->fresh()->update(['status' => 'cancelled']);
        $this->assertCount(2, $this->openCancelled()['rows'], 'a rejected cashout took nothing');
    }

    public function test_cancelled_charges_a_person_took_by_hand_are_told_apart(): void
    {
        $this->gone = ['29990' => ['Sample Shop', '2026-12-02', 0, 20, 0, 'Unpaid'], '29995' => ['Sample Shop', '2026-12-15', 0, 30, 0, 'Unpaid']];
        $hand = CodCashout::create(['company_id' => $this->company->id, 'vendor_name' => 'sample shop', 'date' => '2026-12-09', 'total_cod_payment' => 500, 'cancellation_charges' => 20,
            'cashout_amount' => 480, 'reference_no' => '29950', 'status' => 'completed', 'created_by' => $this->user->id]);

        $open = $this->openCancelled();
        $this->assertSame('2026-12-09', $open['taken_on']);
        $this->assertSame(['29990' => true, '29995' => false], array_column($open['rows'], 'earlier', 'number'));

        $hand->update(['status' => 'cancelled']);
        $this->assertNull($this->openCancelled()['taken_on']);
    }

    public function test_cancelled_charges_never_take_the_whole_payment_and_a_lowered_charge_is_open_again(): void
    {
        $this->gone = ['29990' => ['Sample Shop', '2026-12-02', 0, 4690, 0, 'Unpaid'], '29995' => ['Sample Shop', '2026-12-15', 0, 30, 0, 'Unpaid']];
        $this->press(['cancelled' => ['29990', '29995']])->assertStatus(422);
        $this->assertSame([], $this->sent);

        $this->press(['cancelled' => ['29995']])->assertOk()->assertJsonPath('state', 'made');
        $cashout = CodCashout::sole();
        $cashout->update(['cashout_amount' => 4660]);
        $this->assertSame(1, CashoutCancelledInvoice::count());
        $cashout->update(['cancellation_charges' => 0, 'cashout_amount' => 4690]);
        $this->assertSame(0, CashoutCancelledInvoice::count());

        // Deleted with its cashout as well.
        CashoutCancelledInvoice::create(['company_id' => $this->company->id, 'cod_cashout_id' => $cashout->id, 'vendor_name' => 'Sample Shop', 'number' => '1', 'issued_on' => '2026-12-01', 'charge' => 5]);
        $cashout->delete();
        $this->assertSame(0, CashoutCancelledInvoice::count());
    }

    public function test_an_invoice_can_be_made_while_the_cancelled_ones_cannot_be_read(): void
    {
        $this->mood = 'no cancelled';
        $this->getJson($this->url('ready-to-invoice/parcels?vendor=Sample%20Shop'))->assertOk()->assertJsonPath('cancelled', null)->assertJsonCount(2, 'parcels');
        $this->press(['cancelled' => ['29990']])->assertStatus(422);
        $this->press()->assertOk()->assertJsonPath('state', 'made');
    }

    public function test_only_the_picked_parcels_go_on_it(): void
    {
        $this->press(['parcels' => ['CC33DD44']])->assertOk();

        $this->assertSame(['CC33DD44'], $this->sent[0]['invoice_package_numbers']);
        $this->assertArrayHasKey('AA11BB22', $this->parcels);
    }

    public function test_a_parcel_that_is_not_waiting_any_more_stops_it(): void
    {
        $this->press(['parcels' => ['AA11BB22', 'EE55FF66']])->assertStatus(422);
        $this->press(['parcels' => ['ZZ99ZZ99']])->assertStatus(422);

        $this->assertSame([], $this->sent);
        $this->assertSame(0, DmsInvoiceRequest::count());
    }

    public function test_a_no_from_the_dms_is_said_and_can_be_tried_again(): void
    {
        $this->mood = 'refuses';
        $this->press()->assertOk()->assertJsonPath('state', 'refused')->assertJsonPath('cashout', null);
        $this->assertSame(0, CodCashout::count());

        $this->mood = 'makes';
        $this->press()->assertOk()->assertJsonPath('state', 'made');
    }

    public function test_a_lost_answer_is_settled_by_the_dms_own_list(): void
    {
        $this->mood = 'silent';

        $this->press()->assertOk()->assertJsonPath('state', 'made')->assertJsonPath('number', '30002');
        $this->assertCount(1, $this->sent);
    }

    public function test_when_nobody_can_tell_it_says_so_and_does_not_send_again(): void
    {
        $this->mood = 'gone';
        $this->press()->assertOk()->assertJsonPath('state', 'unsure');
        $this->press()->assertStatus(422);

        $this->assertCount(1, $this->sent);
        $this->getJson($this->url('ready-to-invoice'))->assertOk()->assertJsonPath('unsure.0.parcels', 2);
    }

    public function test_an_invoice_with_no_cod_gets_no_cashout(): void
    {
        $this->press(['vendor' => 'Second Shop', 'parcels' => ['EE55FF66']])->assertOk()
            ->assertJsonPath('state', 'made')->assertJsonPath('cashout', null);

        $this->assertSame(0, CodCashout::count());
        $this->assertSame(1, DmsInvoice::where('number', '30002')->count());
    }

    public function test_part_of_it_can_be_held_from_the_start(): void
    {
        $this->press(['hold_amount' => 6000, 'hold_reason' => 'Too much'])->assertStatus(422);
        $this->press(['hold_amount' => 1000])->assertStatus(422);
        $this->assertSame([], $this->sent, 'a wrong hold stops it before the DMS is asked');

        $this->press(['hold_amount' => 1000, 'hold_reason' => 'Return to check'])->assertOk()->assertJsonPath('message', null);

        $this->assertEquals([4000, 3690], [CodCashout::sole()->total_cod_payment, CodCashout::sole()->cashout_amount]);
        $this->assertSame(['Return to check', 'held'], [VendorHold::sole()->reason, VendorHold::sole()->state()]);
    }

    public function test_a_hold_is_no_charge_and_stays_owed_until_it_is_released(): void
    {
        $this->press()->assertOk();
        $cashout = CodCashout::sole();

        $this->postJson($this->url("cod-cashouts/{$cashout->id}/hold"), ['amount' => 4690, 'reason' => 'All'])->assertStatus(422);
        $this->postJson($this->url("cod-cashouts/{$cashout->id}/hold"), ['amount' => 690, 'reason' => 'Return'])->assertCreated()->assertJsonPath('can_cancel', true);
        $this->putJson($this->url("cod-cashouts/{$cashout->id}"), ['payment_method' => 'cash'])->assertOk();

        // The income is the charges and nothing of the hold.
        $this->assertEquals(310, Transaction::where('source', 'cod_cashout')->sole()->amount);
        $this->postJson($this->url("cod-cashouts/{$cashout->id}/approve"))->assertOk();
        $this->assertEquals(4000, $cashout->fresh()->cashout_amount);
        // The vendor's ledger goes down by what was settled, so the held part is still owed there.
        $cashout->fresh()->update(['description' => 'Paid by transfer']);
        $this->assertEquals(-4310, DmsVendorLedgerEntry::where('source_id', $cashout->id)->sole()->amount);

        $hold = VendorHold::sole();
        $this->postJson($this->url("vendor-holds/{$hold->id}/cancel"))->assertStatus(422);
        $this->postJson($this->url("vendor-holds/{$hold->id}/release"))->assertOk()->assertJsonPath('state', 'released');
        $this->postJson($this->url("vendor-holds/{$hold->id}/release"))->assertStatus(422);

        $second = CodCashout::whereKeyNot($cashout->id)->sole();
        $this->assertSame(['30002 hold', 'pending', null], [$second->reference_no, $second->status, $second->payment_method]);
        $this->assertEquals([690, 690, 0], [$second->total_cod_payment, $second->cashout_amount, $second->inside_valley_charges]);
        $this->assertSame([], InvoiceNumbers::in($second->reference_no), 'the invoice still has one cashout');
        $this->assertEquals(5000, CodCashout::sum('total_cod_payment'), 'the two settle the whole COD');

        // Its payment never went out, so the money is held again.
        $this->postJson($this->url("cod-cashouts/{$second->id}/reject"))->assertOk();
        $this->getJson($this->url('vendor-holds'))->assertOk()->assertJsonPath('total', 690)->assertJsonCount(1, 'held');
    }

    public function test_a_hold_can_be_put_back_and_goes_with_a_rejected_cashout(): void
    {
        $this->press()->assertOk();
        $id = CodCashout::sole()->id;
        $hold = $this->postJson($this->url("cod-cashouts/{$id}/hold"), ['amount' => 500, 'reason' => 'Mistake'])->json('id');
        $this->postJson($this->url("vendor-holds/{$hold}/cancel"))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertEquals([5000, 4690], [CodCashout::sole()->total_cod_payment, CodCashout::sole()->cashout_amount]);

        $this->postJson($this->url("cod-cashouts/{$id}/hold"), ['amount' => 500, 'reason' => 'Again'])->assertCreated();
        $this->postJson($this->url("cod-cashouts/{$id}/reject"))->assertOk();
        $this->getJson($this->url('vendor-holds'))->assertOk()->assertJsonPath('total', 0);
        $this->assertEquals(5000, CodCashout::sole()->total_cod_payment);
    }

    public function test_a_change_in_the_dms_keeps_the_hold(): void
    {
        $this->press()->assertOk();
        $this->postJson($this->url('cod-cashouts/'.CodCashout::sole()->id.'/hold'), ['amount' => 500, 'reason' => 'Return'])->assertCreated();

        $this->invoices['30002'][2] = 5200;
        CashoutInvoiceSetting::query()->update(['requested_at' => now()]);
        $this->artisan('dms:fill-cashouts')->assertSuccessful();

        $cashout = CodCashout::where('reference_no', '30002')->sole();
        $this->assertEquals([4700, 4390], [$cashout->total_cod_payment, $cashout->cashout_amount]);
        $this->getJson($this->url('cod-cashouts?with_invoices=1'))->assertOk()->assertJsonFragment(['reason' => 'Return']);
    }

    public function test_two_cashouts_put_together_keep_their_holds(): void
    {
        $this->artisan('dms:fill-cashouts')->assertSuccessful();
        $this->press()->assertOk();
        [$first, $second] = [CodCashout::where('reference_no', '30001')->sole(), CodCashout::where('reference_no', '30002')->sole()];
        $this->postJson($this->url("cod-cashouts/{$second->id}/hold"), ['amount' => 500, 'reason' => 'Return'])->assertCreated();

        $this->postJson($this->url("cod-cashouts/{$first->id}/combine"), ['cashout_ids' => [$second->id]])->assertOk();

        $this->assertEquals(5400, CodCashout::sole()->total_cod_payment);
        $this->assertSame([$first->id, 'held'], [VendorHold::sole()->cod_cashout_id, VendorHold::sole()->state()]);
    }

    public function test_someone_who_can_only_look_cannot_press(): void
    {
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'password_hash' => Hash::make('StrongPass!234'), 'role' => 'user', 'password_changed_at' => now()]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $viewer->id, 'role' => 'viewer']);

        $this->actingAs($viewer);
        $this->press()->assertForbidden();
        $this->assertSame([], $this->sent);
    }
}
