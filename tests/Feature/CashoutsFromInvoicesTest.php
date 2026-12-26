<?php

namespace Tests\Feature;

use App\Models\CashoutInvoiceSetting;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsInvoice;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorBill;
use App\Models\VendorInvoiceDay;
use App\Services\Accounting\CompanyProvisioningService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A pending cashout for every new DMS invoice.
 *
 * What matters most is what must not happen: two cashouts for one invoice, a
 * payment or an approval nobody gave, a person's change written over, or half
 * a page of invoices taken for all of them.
 */
class CashoutsFromInvoicesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    /** number => [parcels, date, vendor, cod, pickup, rider, courier, status] */
    private array $invoices = [];

    private ?int $total = null;

    /** The COD report's lines. Null when it is down. */
    private ?array $report = [];

    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        config(['services.dms.live_sync' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-25 11:00', 'Asia/Kathmandu'));

        $this->user = User::create([
            'name' => 'Admin', 'email' => 'invoices@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = $this->company('Courier');
        $this->invoices = [
            '30001' => [3, '2026-12-25', 'Sample Shop', 10000, 0, 300, 170, 'Unpaid'],
            '30002' => [1, '2026-12-25', 'Second Shop', 2500, 50, 100, 0, 'Unpaid'],
        ];

        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->answer($r));
        $this->actingAs($this->user);
    }

    private function company(string $name): Company
    {
        $company = Company::create([
            'name' => $name, 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->user->id,
        ]);
        app()->instance('currentCompany', $company);
        setPermissionsTeamId($company->id);
        app(CompanyProvisioningService::class)->provision($company, 'logistics', ['banking', 'cod_cashout'], $this->user);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $this->user->id, 'role' => 'company_admin']);
        DmsSyncConfig::create([
            'company_id' => $company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1',
        ]);

        return $company;
    }

    /** The panel, as its pages really look. */
    private function answer(Request $r): mixed
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        $this->asked[] = $r->method().' '.$path;
        if ($path === '/dmsadmin/login') {
            return Http::response($r->method() === 'GET' ? '<form action="/dmsadmin/login"><input name="username"><input name="password"></form>' : '<h1>Dashboard</h1>');
        }
        if (str_starts_with($path, '/dmsadmin/invoice/download/')) {
            return Http::response('%PDF-1.4 '.$path, 200, ['Content-Type' => 'application/pdf']);
        }
        if ($path === '/dmsadmin/reports/load-cod-report') {
            return $this->report === null ? Http::response('down', 500) : Http::response([
                'success' => true, 'data' => $this->report, 'totals' => [], 'totalRows' => count($this->report), 'currentPage' => 1, 'totalPages' => 1,
            ]);
        }
        if ($path !== '/dmsadmin/invoice') {
            return Http::response('not here', 404);
        }

        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $rows = array_filter($this->invoices, fn ($i, $n) => (empty($q['invoice_id']) || $q['invoice_id'] === (string) $n)
            && (empty($q['from_invoice_date']) || ($i[1] >= $q['from_invoice_date'] && $i[1] <= $q['to_invoice_date'])), ARRAY_FILTER_USE_BOTH);

        $html = '<table><thead><tr><th><input type="checkbox"></th><th>Branch</th><th>Proforma Invoice ID</th><th>Total Package</th>'
            .'<th>Date of Issue</th><th>Vendor Name</th><th>Package Charge</th><th>Pick Up Charge</th><th>Rider Charge</th>'
            .'<th>Courier Charge</th><!-- <th>Total</th>--><th>Proforma Invoice Status</th><th>Action</th></tr></thead><tbody>';
        foreach ($rows as $n => $i) {
            $html .= "<tr><td></td><td>Main</td><td>{$n}</td><td>{$i[0]}</td><td>{$i[1]}</td><td> {$i[2]} </td><td>{$i[3]}</td><td>{$i[4]}</td><td>{$i[5]}</td><td>{$i[6]}</td><!-- <td>--><!--</td>--><td>{$i[7]}</td>"
                ."<td><a href=\"https://dms.example.test/dmsadmin/invoice/download/aB!{$n}\$cD\"></a><a href=\"javascript:void(0);\" title=\"Delete\"></a></td></tr>";
        }
        if ($rows) {
            $html .= '<tr><th>Total</th><th colspan="9">No. of Invoices: '.($this->total ?? count($rows)).'</th><th>4</th><th colspan="9"></th><th colspan="">12500</th><th colspan="">50</th><th colspan="">400</th><th colspan="">170</th><th colspan="9"></th></tr>';
        }

        return Http::response($html.'</tbody></table>');
    }

    private function url(string $path): string
    {
        return "/api/companies/{$this->company->id}/{$path}";
    }

    private function switchOn(array $with = []): void
    {
        $this->putJson($this->url('cashout-invoices/settings'), ['enabled' => true] + $with)->assertOk()->assertJsonPath('enabled', true);
    }

    private function read(): CashoutInvoiceSetting
    {
        $this->postJson($this->url('cashout-invoices/read'))->assertStatus(202);
        $this->artisan('dms:fill-cashouts')->assertSuccessful();

        return CashoutInvoiceSetting::sole();
    }

    private function byHand(array $with = [])
    {
        return $this->postJson($this->url('cod-cashouts'), $with + [
            'vendor_name' => 'Sample Shop', 'date' => '2026-12-25', 'collection_amount' => 10000, 'total_cod_payment' => 10000,
            'cashout_amount' => 9520, 'inside_valley_charges' => 300, 'outside_valley_charges' => 170, 'banking_charges' => 10,
            'reference_no' => '30001',
        ]);
    }

    public function test_it_is_off_until_switched_on_and_then_asks_the_dms_nothing(): void
    {
        $this->artisan('dms:fill-cashouts')->assertSuccessful();
        $this->postJson($this->url('cashout-invoices/read'))->assertStatus(422);

        $this->assertSame([], $this->asked);
        $this->assertSame(0, CodCashout::count());
        // And by hand everything works as it did, a repeated reference too.
        $this->byHand()->assertCreated();
        $this->byHand()->assertCreated();
    }

    public function test_each_invoice_becomes_one_pending_cashout(): void
    {
        DmsVendorAccount::create([
            'company_id' => $this->company->id, 'config_id' => DmsSyncConfig::value('id'), 'dms_vendor_ref' => '7',
            'vendor_name' => 'Second Shop (Main)', 'cashout_vendor_name' => 'Second Shop Nepal',
        ]);
        $this->switchOn();
        $setting = $this->read();
        $this->assertNull($setting->note);

        $one = CodCashout::where('reference_no', '30001')->sole();
        $this->assertSame('pending', $one->status);
        $this->assertNull($one->payment_method);
        $this->assertSame('Sample Shop', $one->vendor_name);
        $this->assertSame('2026-12-25', $one->date->toDateString());
        $this->assertEquals([10000, 10000, 300, 170, 10, 9520], [
            $one->collection_amount, $one->total_cod_payment, $one->inside_valley_charges,
            $one->outside_valley_charges, $one->banking_charges, $one->cashout_amount,
        ]);
        $this->assertNotNull($one->invoice_no);

        // A pickup charge is an extra charge with its name on it, and the books' name for the shop is used.
        $two = CodCashout::where('reference_no', '30002')->sole();
        $this->assertSame('Second Shop Nepal', $two->vendor_name);
        $this->assertEquals([['label' => 'Pickup', 'amount' => 50]], $two->extra_charges);
        $this->assertEquals([50, 2340], [$two->additional_charges, $two->cashout_amount]);

        // Nothing is income until somebody says how it was paid.
        $this->assertSame(0, Transaction::count());

        $this->read();
        $this->assertSame(2, CodCashout::count());
        $this->assertSame(2, DmsInvoice::where('made_here', true)->count());
        // It only ever looks.
        $this->assertSame([], array_values(array_filter($this->asked, fn ($a) => str_starts_with($a, 'POST') && $a !== 'POST /dmsadmin/login')));
    }

    public function test_it_reads_once_an_hour_and_not_at_night(): void
    {
        $this->switchOn();
        // The payment days are learnt apart, and not counted here.
        CashoutInvoiceSetting::query()->update(['days_learnt_at' => now()]);
        $this->artisan('dms:fill-cashouts');
        $reads = fn () => count(array_keys($this->asked, 'GET /dmsadmin/invoice', true));
        $this->assertSame(1, $reads());

        $this->travel(30)->minutes();
        $this->artisan('dms:fill-cashouts');
        $this->assertSame(1, $reads());

        $this->travel(31)->minutes();
        $this->artisan('dms:fill-cashouts');
        $this->assertSame(2, $reads());

        $this->travelTo(CarbonImmutable::parse('2026-12-26 03:00', 'Asia/Kathmandu'));
        $this->artisan('dms:fill-cashouts');
        $this->assertSame(2, $reads());
    }

    public function test_an_invoice_the_team_already_entered_is_linked_and_not_made_again(): void
    {
        $this->byHand(['reference_no' => '30001/29950'])->assertCreated();
        $this->switchOn();
        $this->read();

        $this->assertSame(1, CodCashout::where('reference_no', 'like', '%30001%')->count());
        $invoice = DmsInvoice::where('number', '30001')->sole();
        $this->assertFalse($invoice->made_here);
        $this->assertSame('30001/29950', $invoice->cashout->reference_no);
    }

    public function test_a_second_cashout_for_one_invoice_is_refused(): void
    {
        $this->switchOn();
        $this->read();

        $this->byHand()->assertStatus(422)->assertJsonFragment(['message' => 'Invoice 30001 already has a cashout for Sample Shop, '.CodCashout::where('reference_no', '30001')->value('invoice_no').'. Open that one instead.']);
        $two = CodCashout::where('reference_no', '30002')->sole();
        $this->putJson($this->url("cod-cashouts/{$two->id}"), ['reference_no' => '30002/30001'])->assertStatus(422);
        $this->putJson($this->url("cod-cashouts/{$two->id}"), ['reference_no' => '30002', 'description' => 'ok'])->assertOk();
        // Another number that only holds this one is another invoice.
        $this->invoices['13000'] = [1, '2026-11-02', 'Sample Shop', 900, 0, 100, 0, 'Unpaid'];
        $this->byHand(['reference_no' => '13000'])->assertCreated();
    }

    public function test_a_cashout_by_hand_needs_an_invoice_the_dms_has_made(): void
    {
        $old = $this->byHand(['reference_no' => 'cheque 12'])->assertCreated()->json('id');
        $this->switchOn();
        $this->invoices['29990'] = [2, '2026-12-20', 'Old Shop (Main)', 1500, 20, 100, 0, 'Unpaid'];

        // No reading yet, so the DMS itself is asked.
        $this->byHand(['reference_no' => '29990', 'vendor_name' => 'Old Shop'])->assertCreated();
        foreach (['cheque 30001', 'DMS-2026-12-25-sample', '39999', '30002/39999'] as $reference) {
            $this->byHand(['reference_no' => $reference])->assertStatus(422);
        }
        $this->byHand(['reference_no' => '30002/39999'])->assertJsonFragment(['message' => 'The DMS has no invoice 39999. Generate it there first, then add the cashout.']);

        // One already here is left alone until its reference changes.
        $this->putJson($this->url("cod-cashouts/{$old}"), ['reference_no' => 'cheque 12', 'description' => 'kept'])->assertOk();
        $this->putJson($this->url("cod-cashouts/{$old}"), ['reference_no' => 'cheque 13'])->assertStatus(422);
        $this->putJson($this->url("cod-cashouts/{$old}"), ['reference_no' => '30001'])->assertOk();

        // A DMS that is down is not the same as an invoice that isn't there.
        DmsSyncConfig::query()->update(['dms_base_url' => 'https://dms.example.test/down']);
        $this->byHand(['reference_no' => '30002'])->assertStatus(502);
        $this->assertSame(2, CodCashout::count());

        // Another company, not filled from the DMS, types what it likes.
        $this->company = $this->company('Other Courier');
        $this->byHand(['reference_no' => 'cheque 99'])->assertCreated();
    }

    public function test_the_form_can_look_an_invoice_up(): void
    {
        $this->getJson($this->url('cashout-invoices/lookup?reference=30001'))->assertNotFound();
        $this->switchOn();
        $this->getJson($this->url('cashout-invoices/lookup?reference=30001/39999'))->assertOk()
            ->assertJsonPath('invoices.0.number', '30001')->assertJsonPath('invoices.0.books_name', 'Sample Shop')
            ->assertJsonPath('invoices.0.cod', 10000)->assertJsonPath('missing', ['39999'])->assertJsonPath('banking_charge', 10);
        $this->getJson($this->url('cashout-invoices/lookup?reference=cheque'))->assertOk()->assertJsonPath('invoices', [])->assertJsonPath('missing', []);
        $this->assertSame(0, DmsInvoice::count());
    }

    /** Thirteen weeks of invoices: one shop on Mondays and Thursdays, one every Sunday until November, one now and then. */
    private function threeMonths(): void
    {
        $n = 20000;
        for ($d = CarbonImmutable::parse('2026-09-27'); $d->lt('2026-12-25'); $d = $d->addDay()) {
            $shops = match ($d->format('l')) {
                'Saturday' => [],
                'Sunday' => $d->lt('2026-11-15') ? ['Filler', 'Sunday Shop'] : ['Filler'],
                'Monday' => ['Filler', 'Twice Shop'],
                'Thursday' => ['Filler', 'Twice Shop', 'Hand Set Shop'],
                default => ['Filler'],
            };
            if (in_array($d->toDateString(), ['2026-10-07', '2026-11-03', '2026-12-08'], true)) {
                $shops[] = 'Rare Shop';
            }
            // A Monday nobody was invoiced on is a holiday, not a miss.
            if ($d->toDateString() === '2026-10-19') {
                $shops = [];
            }
            foreach ($shops as $shop) {
                $this->invoices[(string) $n++] = [1, $d->toDateString(), $shop, 1000, 0, 100, 0, 'Unpaid'];
            }
        }
    }

    public function test_payment_days_are_learnt_from_months_of_invoices(): void
    {
        $this->threeMonths();
        Vendor::create(['company_id' => $this->company->id, 'name' => 'Hand Set Shop', 'payment_days' => 'Friday', 'is_active' => true, 'created_by' => $this->user->id]);
        $this->switchOn();
        $setting = $this->read();
        $this->assertNotNull($setting->days_learnt_at);

        $days = VendorInvoiceDay::pluck('days', 'vendor_name');
        $this->assertSame(['Monday' => [12, 12], 'Thursday' => [13, 13]], $days['Twice Shop']);
        // A habit that ended and a shop with none have no day.
        $this->assertSame([[], []], [$days['Sunday Shop'], $days['Rare Shop']]);
        // The first came every seventh day, and three invoices say nothing about the days between them.
        $this->assertSame([7, null], [VendorInvoiceDay::where('vendor_name', 'Sunday Shop')->sole()->every_days, VendorInvoiceDay::where('vendor_name', 'Rare Shop')->sole()->every_days]);

        // Friday the 25th: its two invoices are payments with an amount, the usual ones only expected.
        $today = $this->getJson($this->url('cod-cashouts/payment-calendar'))->assertOk()->assertJsonPath('date', '2026-12-25')->assertJsonPath('invoice_required', true);
        $this->assertSame([['Sample Shop', 9520, false], ['Second Shop', 2340, false], ['Filler', null, true], ['Hand Set Shop', null, true]],
            array_map(fn ($r) => [$r['name'], $r['scheduled_amount'], $r['expected']], $today->json('data')));

        $monday = $this->getJson($this->url('cod-cashouts/payment-calendar?date=2026-12-28'))->json('data');
        $this->assertSame([['Filler', 'Usually invoiced on Mondays'], ['Twice Shop', 'Usually invoiced on Mondays']], array_map(fn ($r) => [$r['name'], $r['reasons'][0]], $monday));

        // The days a person set win over the learnt ones.
        $schedule = collect($today->json('schedule.vendors'))->keyBy('name');
        $this->assertSame(['Filler', 'Hand Set Shop', 'Twice Shop'], $schedule->keys()->all());
        $this->assertSame([['Monday', 'Thursday'], '2026-12-28', false], [$schedule['Twice Shop']['days'], $schedule['Twice Shop']['next'], $schedule['Twice Shop']['set_by_hand']]);
        $this->assertSame([['Friday'], '2026-12-25', true], [$schedule['Hand Set Shop']['days'], $schedule['Hand Set Shop']['next'], $schedule['Hand Set Shop']['set_by_hand']]);

        // A day that has passed had its invoices or it did not.
        $this->assertSame([], $this->getJson($this->url('cod-cashouts/payment-calendar?date=2026-12-24'))->json('data'));
    }

    public function test_payment_days_are_learnt_once_a_week_and_a_failure_keeps_the_old_ones(): void
    {
        $this->threeMonths();
        $this->switchOn();
        $this->read();
        $pages = fn () => count(array_keys($this->asked, 'GET /dmsadmin/invoice', true));
        $before = $pages();
        $this->read();
        $this->assertSame($before + 1, $pages());

        // Weeks later, with the DMS in trouble, the old days stay.
        $this->travelTo(CarbonImmutable::parse('2027-01-20 11:00', 'Asia/Kathmandu'));
        $this->total = 1;
        $this->read();
        $this->assertTrue(VendorInvoiceDay::where('vendor_name', 'Twice Shop')->exists());
        $this->assertSame('2026-12-25', CashoutInvoiceSetting::sole()->days_learnt_at->toDateString());
        $asked = $pages();
        $this->read();
        $this->assertSame($asked + 1, $pages());

        // The next day it learns: a shop that came on Tuesdays, and one that stopped coming.
        $this->total = null;
        for ($d = CarbonImmutable::parse('2026-12-25'), $n = 50000; $d->lt('2027-01-21'); $d = $d->addDay()) {
            $this->invoices[(string) $n++] = [1, $d->toDateString(), 'Filler', 1000, 0, 100, 0, 'Unpaid'];
        }
        foreach (['2026-12-29', '2027-01-05', '2027-01-12', '2027-01-19'] as $i => $day) {
            $this->invoices[(string) (40000 + $i)] = [1, $day, 'Moved Shop', 1000, 0, 100, 0, 'Unpaid'];
        }
        $this->travelTo(CarbonImmutable::parse('2027-01-21 11:00', 'Asia/Kathmandu'));
        $this->read();
        $this->assertSame(['Tuesday' => [4, 4]], VendorInvoiceDay::where('vendor_name', 'Moved Shop')->sole()->days);
        $this->assertSame([], VendorInvoiceDay::where('vendor_name', 'Twice Shop')->sole()->days);
    }

    public function test_a_payment_is_due_the_day_its_invoice_is_made_until_it_is_paid(): void
    {
        $this->switchOn();
        $this->read();
        $on = fn (string $day) => $this->getJson($this->url("cod-cashouts/payment-calendar?date={$day}"))->assertOk()->json();
        $one = CodCashout::where('reference_no', '30001')->sole();

        $this->travelTo(CarbonImmutable::parse('2026-12-27 11:00', 'Asia/Kathmandu'));
        $row = $on('2026-12-27')['data'][0];
        $this->assertSame(['Sample Shop', 'Invoice 30001, due 25 Dec', '2026-12-25', $one->id, 'pending', false],
            [$row['name'], $row['reasons'][0], $row['due_on'], $row['cashout_id'], $row['cashout_status'], $row['paid_today']]);
        // Not moved to any other day ahead.
        $this->assertSame([], $on('2026-12-28')['data']);

        $this->putJson($this->url("cod-cashouts/{$one->id}"), ['payment_method' => 'cash'])->assertOk();
        $this->postJson($this->url("cod-cashouts/{$one->id}/approve"))->assertOk();
        $this->postJson($this->url('cod-cashouts/'.CodCashout::where('reference_no', '30002')->value('id').'/reject'))->assertOk();
        $this->assertSame([], $on('2026-12-27')['data']);
        $this->assertSame([['Sample Shop', true]], array_map(fn ($r) => [$r['name'], $r['paid_today']], $on('2026-12-25')['data']));
    }

    public function test_two_invoices_in_one_cashout_are_due_once(): void
    {
        $this->invoices['30003'] = [2, '2026-12-24', 'Sample Shop', 4000, 0, 200, 0, 'Unpaid'];
        $this->switchOn(['start_from' => '2026-12-24']);
        $this->byHand(['reference_no' => '30003/30001', 'cashout_amount' => 13310])->assertCreated();
        $this->read();

        $data = $this->getJson($this->url('cod-cashouts/payment-calendar?date=2026-12-24'))->json();
        $this->assertSame([], $data['data']);
        $this->assertSame(2, $data['week'][1]['count']);
        $row = $this->getJson($this->url('cod-cashouts/payment-calendar'))->json('data.0');
        $this->assertSame(['Invoice 30001 and 30003', 13310], [$row['reasons'][0], $row['scheduled_amount']]);
    }

    public function test_one_somebody_deleted_or_rejected_stays_that_way(): void
    {
        $this->switchOn();
        $this->read();
        $this->deleteJson($this->url('cod-cashouts/'.CodCashout::where('reference_no', '30001')->value('id')), ['reason' => 'wrong'])->assertOk();
        $this->postJson($this->url('cod-cashouts/'.CodCashout::where('reference_no', '30002')->value('id').'/reject'))->assertOk();
        $this->read();

        $this->assertSame(1, CodCashout::count());
        $waiting = $this->getJson($this->url('cashout-invoices'))->assertOk()->json('waiting');
        $this->assertSame([['30001', 'deleted']], array_map(fn ($w) => [$w['number'], $w['why']], $waiting));

        // And can be made again when a person asks for it, once.
        $make = $this->url("cashout-invoices/{$waiting[0]['id']}/cashout");
        $this->postJson($make)->assertCreated()->assertJsonPath('reference_no', '30001');
        $this->postJson($make)->assertStatus(422);
        $this->assertSame([], $this->getJson($this->url('cashout-invoices'))->json('waiting'));
    }

    public function test_it_cannot_be_approved_before_somebody_says_how_it_was_paid(): void
    {
        $this->switchOn();
        $this->read();
        $id = CodCashout::where('reference_no', '30001')->value('id');

        $this->postJson($this->url("cod-cashouts/{$id}/approve"))->assertStatus(422);
        $this->assertSame('pending', CodCashout::find($id)->status);

        $this->putJson($this->url("cod-cashouts/{$id}"), ['payment_method' => 'cash'])->assertOk();
        $this->assertEquals(480, Transaction::where('source', 'cod_cashout')->sole()->amount);
        $this->postJson($this->url("cod-cashouts/{$id}/approve"))->assertOk()->assertJsonPath('status', 'completed');
    }

    public function test_charges_added_later_stay_when_the_dms_changes_the_invoice(): void
    {
        $this->switchOn();
        $this->read();
        $id = CodCashout::where('reference_no', '30001')->value('id');
        $this->putJson($this->url("cod-cashouts/{$id}"), [
            'extra_charges' => [['label' => 'Packaging', 'amount' => 200], ['label' => 'Advance taken', 'amount' => 1000]],
            'cashout_amount' => 8320,
        ])->assertOk()->assertJsonPath('additional_charges', '1200.00')->assertJsonPath('additional_charges_label', 'Packaging, Advance taken');

        $this->invoices['30001'][3] = 11000;
        $this->invoices['30001'][5] = 400;
        $this->read();

        $c = CodCashout::find($id);
        $this->assertEquals([11000, 400, 1200, 9220], [$c->total_cod_payment, $c->inside_valley_charges, $c->additional_charges, $c->cashout_amount]);
        $this->assertCount(2, $c->extra_charges);
    }

    public function test_a_figure_a_person_changed_or_a_paid_cashout_is_never_written_over(): void
    {
        $this->switchOn();
        $this->read();
        $changed = CodCashout::where('reference_no', '30001')->sole();
        $this->putJson($this->url("cod-cashouts/{$changed->id}"), ['inside_valley_charges' => 250, 'cashout_amount' => 9570])->assertOk();
        $paid = CodCashout::where('reference_no', '30002')->sole();
        $this->putJson($this->url("cod-cashouts/{$paid->id}"), ['payment_method' => 'cash'])->assertOk();
        $this->postJson($this->url("cod-cashouts/{$paid->id}/approve"))->assertOk();

        $this->invoices['30001'][3] = 12000;
        $this->invoices['30002'][3] = 5000;
        $this->read();

        $this->assertEquals([10000, 250], [$changed->fresh()->total_cod_payment, $changed->fresh()->inside_valley_charges]);
        $this->assertEquals(2500, $paid->fresh()->total_cod_payment);
        // The page is told what the invoice says now, so it can show that they differ.
        $list = collect($this->getJson($this->url('cod-cashouts?with_invoices=1'))->assertOk()->json('data'));
        $this->assertEquals(12000, $list->firstWhere('id', $changed->id)['dms_invoices'][0]['cod']);
        $this->assertArrayNotHasKey('dms_invoices', $this->getJson($this->url('cod-cashouts'))->json('data.0'));
    }

    public function test_the_old_way_of_sending_one_extra_charge_still_works(): void
    {
        $id = $this->byHand(['extra_charges' => [['label' => 'A', 'amount' => 5]], 'cashout_amount' => 9515])->assertCreated()->json('id');
        $this->putJson($this->url("cod-cashouts/{$id}"), ['additional_charges' => 40, 'additional_charges_label' => 'Tape'])->assertOk();

        $c = CodCashout::find($id);
        $this->assertNull($c->extra_charges);
        $this->assertEquals([40, 'Tape'], [$c->additional_charges, $c->additional_charges_label]);
        $this->putJson($this->url("cod-cashouts/{$id}"), ['extra_charges' => [['label' => '', 'amount' => 5]]])->assertStatus(422);
        $this->putJson($this->url("cod-cashouts/{$id}"), ['extra_charges' => [['label' => 'x', 'amount' => -5]]])->assertStatus(422);
    }

    public function test_invoices_with_nothing_to_pay_and_vendors_left_out_wait_on_the_page(): void
    {
        $this->invoices['30003'] = [2, '2026-12-25', 'Prepaid Shop', 200, 0, 200, 0, 'Paid'];
        $this->switchOn(['skip_vendors' => ['second shop']]);
        $this->read();

        $this->assertSame(['30001'], CodCashout::pluck('reference_no')->all());
        $waiting = $this->getJson($this->url('cashout-invoices'))->json('waiting');
        $this->assertSame(['30003' => 'nothing_to_pay', '30002' => 'left_out'], array_column($waiting, 'why', 'number'));
    }

    public function test_it_starts_from_the_day_it_is_switched_on(): void
    {
        $this->invoices['29999'] = [1, '2026-12-24', 'Old Shop', 900, 0, 100, 0, 'Unpaid'];
        $this->switchOn();
        $this->read();
        $this->assertSame(0, CodCashout::where('reference_no', '29999')->count());

        $this->putJson($this->url('cashout-invoices/settings'), ['start_from' => '2026-12-24'])->assertOk();
        $this->read();
        $this->assertSame(1, CodCashout::where('reference_no', '29999')->count());
        $this->putJson($this->url('cashout-invoices/settings'), ['start_from' => '2026-06-01'])->assertStatus(422);
    }

    public function test_a_cashout_has_only_the_invoice_of_its_own_day(): void
    {
        // The same shop on two days, the first one only read on the second.
        $this->switchOn();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 11:00', 'Asia/Kathmandu'));
        $this->invoices['30003'] = [2, '2026-12-26', 'Sample Shop', 4000, 0, 200, 0, 'Unpaid'];
        $this->read();

        $of = fn (string $day) => CodCashout::whereDate('date', $day)->orderBy('reference_no')->pluck('total_cod_payment', 'reference_no')->map(fn ($v) => (float) $v)->all();
        $this->assertSame([30001 => 10000.0, 30002 => 2500.0], $of('2026-12-25'));
        $this->assertSame([30003 => 4000.0], $of('2026-12-26'));
    }

    public function test_a_page_that_does_not_add_up_changes_nothing(): void
    {
        $this->switchOn();
        $this->total = 3;
        $this->assertStringContainsString('3 invoices', $this->read()->note);
        $this->assertSame([0, 0], [CodCashout::count(), DmsInvoice::count()]);

        $this->total = null;
        $this->invoices['30002'][3] = 'n/a';
        $this->assertStringContainsString('30002', $this->read()->note);
        $this->assertSame(0, CodCashout::count());

        $this->invoices['30002'][3] = 2500;
        $this->assertNull($this->read()->note);
        $this->assertSame(2, CodCashout::count());

        // Every invoice gone at once is a broken page, one gone is a deleted invoice.
        $all = $this->invoices;
        $this->invoices = [];
        $this->assertStringContainsString('no invoices at all', $this->read()->note);
        $this->assertSame(0, DmsInvoice::whereNotNull('gone_at')->count());
        $this->invoices = ['30001' => $all['30001']];
        $this->read();
        $this->assertSame(['30002'], DmsInvoice::whereNotNull('gone_at')->pluck('number')->all());
        $this->assertSame(2, CodCashout::count());
    }

    public function test_two_invoices_are_put_together_into_one_payment(): void
    {
        $this->invoices['30004'] = [4, '2026-12-25', 'Sample Shop', 5000, 0, 200, 0, 'Unpaid'];
        $this->switchOn();
        $this->read();
        $id = fn (string $n) => CodCashout::where('reference_no', $n)->value('id');
        $into = $id('30001');

        $this->postJson($this->url("cod-cashouts/{$into}/combine"), ['cashout_ids' => [$id('30002')]])->assertStatus(422);
        $this->postJson($this->url("cod-cashouts/{$into}/combine"), ['cashout_ids' => [$id('30004')]])->assertOk()
            ->assertJsonPath('reference_no', '30001/30004')->assertJsonCount(2, 'dms_invoices');

        $c = CodCashout::find($into);
        $this->assertEquals([15000, 500, 170, 10, 14320], [
            $c->total_cod_payment, $c->inside_valley_charges, $c->outside_valley_charges, $c->banking_charges, $c->cashout_amount,
        ]);
        $this->read();
        $this->assertSame(2, CodCashout::count());
        $this->assertEquals(15000, $c->fresh()->total_cod_payment);
    }

    public function test_the_invoice_opens_as_the_dms_prints_it(): void
    {
        $this->byHand()->assertCreated();
        $res = $this->get($this->url('cashout-invoices/30001/pdf'))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertContains('GET /dmsadmin/invoice/download/aB!30001$cD', $this->asked);

        // Not one that no cashout here names, though the DMS has it.
        $this->asked = [];
        $this->get($this->url('cashout-invoices/30002/pdf'))->assertNotFound();
        $this->assertSame([], $this->asked);
    }

    /** A shop's login may see its own cashouts. The courier's other invoices are not its business. */
    public function test_a_shop_gets_no_invoices_from_the_couriers_panel(): void
    {
        DmsSyncConfig::where('company_id', $this->company->id)->update(['perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR]);
        $this->byHand()->assertCreated();

        $this->get($this->url('cashout-invoices/30001/pdf'))->assertNotFound();
        $this->putJson($this->url('cashout-invoices/settings'), ['enabled' => true])->assertStatus(422);
        $this->getJson($this->url('cashout-invoices'))->assertOk()->assertJsonPath('available', false);
        $this->assertSame([], $this->asked);
    }

    public function test_somebody_without_the_right_cannot_switch_it_on(): void
    {
        $viewer = User::create([
            'name' => 'Viewer', 'email' => 'viewer@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'viewer', 'password_changed_at' => now(),
        ]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $viewer->id, 'role' => 'viewer']);

        $this->actingAs($viewer)->putJson($this->url('cashout-invoices/settings'), ['enabled' => true])->assertForbidden();
        $this->assertSame(0, CashoutInvoiceSetting::count());
    }

    // ── Delivery bills: charges that no COD covers ──────────────────────────

    private function reportLine(string $vendor, int $left, float $pending, float $cod = 0): array
    {
        return ['sn' => 1, 'vendor_name' => $vendor, 'total_packages' => 9, 'total_left_for_invoice' => $left,
            'total_ready_to_bill_amount' => $cod, 'total_pending_delivery_charges' => $pending];
    }

    /** Two prepaid shops and one whose charges are more than its COD, some from before the cashouts were switched on. */
    private function billsOn(): array
    {
        $this->invoices += [
            '30003' => [4, '2026-12-25', 'Prepaid Shop', 0, 0, 400, 0, 'Unpaid'],
            '29900' => [6, '2026-12-10', 'Prepaid Shop', 0, 0, 100, 500, 'Unpaid'],
            '29901' => [1, '2026-12-10', 'Old Shop', 3000, 0, 100, 0, 'Unpaid'],
            '30004' => [2, '2026-12-25', 'Small Shop', 100, 0, 250, 0, 'Unpaid'],
            '29000' => [2, '2026-11-01', 'Prepaid Shop', 0, 0, 999, 0, 'Unpaid'],
        ];
        $this->report = [
            $this->reportLine('Prepaid Shop', 0, 1000), $this->reportLine('Small Shop', 0, 290, 100),
            $this->reportLine('Waiting Shop', 57, 0), $this->reportLine('Return Shop', 0, 120), $this->reportLine('Sample Shop', 5, 470, 900),
        ];
        $this->switchOn();
        $this->putJson($this->url('vendor-bills/settings'), ['enabled' => true])->assertOk()->assertJsonPath('settings.enabled', true);
        $this->artisan('dms:fill-cashouts')->assertSuccessful();

        return $this->getJson($this->url('vendor-bills'))->assertOk()->json();
    }

    private function bill(array $data, string ...$numbers)
    {
        return $this->postJson($this->url('vendor-bills'), $data + ['invoice_ids' => DmsInvoice::whereIn('number', $numbers)->pluck('id')->all()]);
    }

    public function test_bills_are_off_until_switched_on(): void
    {
        $this->putJson($this->url('vendor-bills/settings'), ['enabled' => true])->assertStatus(422);
        $this->invoices['30003'] = [4, '2026-12-25', 'Prepaid Shop', 0, 0, 400, 0, 'Unpaid'];
        $this->switchOn();
        $this->read();

        $this->getJson($this->url('vendor-bills'))->assertOk()->assertJsonPath('settings.enabled', false)->assertJsonPath('to_bill', []);
        $this->bill([], '30003')->assertStatus(422);
        $this->assertNotContains('GET /dmsadmin/reports/load-cod-report', $this->asked);
        // Where it has always been.
        $this->getJson($this->url('cashout-invoices'))->assertJsonPath('waiting.0.why', 'nothing_to_pay');
    }

    public function test_the_list_has_what_no_cod_covers_beside_the_cod_report(): void
    {
        $page = $this->billsOn();

        $this->assertSame(['Prepaid Shop', 'Small Shop'], array_column($page['to_bill'], 'vendor_name'));
        [$prepaid, $small] = $page['to_bill'];
        $this->assertEquals([1000, 10, true], [$prepaid['amount'], $prepaid['parcels'], $prepaid['zero_cod']]);
        $this->assertSame(['29900', '30003'], array_column($prepaid['invoices'], 'number'));
        $this->assertEquals(['waiting' => 1000, 'more' => 0], $prepaid['report']);
        // Its COD of 100 is kept against charges of 250, and the report has 40 more than the invoice.
        $this->assertEquals([150, false, 40], [$small['amount'], $small['zero_cod'], $small['report']['more']]);

        $this->assertEquals([
            ['vendor_name' => 'Waiting Shop', 'parcels' => 57, 'more' => 0],
            ['vendor_name' => 'Return Shop', 'parcels' => 0, 'more' => 120],
        ], $page['not_invoiced']);

        // Looking further back for bills makes no cashout for the old days, and no bill by itself.
        $this->assertSame(['30001', '30002'], CodCashout::orderBy('reference_no')->pluck('reference_no')->all());
        $this->assertSame(0, VendorBill::count());
        $this->getJson($this->url('cashout-invoices'))->assertJsonPath('waiting', []);
    }

    public function test_an_invoice_is_billed_once_and_never_beside_a_cashout(): void
    {
        $this->billsOn();
        $this->bill([], '29900', '30004')->assertStatus(422);
        $this->bill([], '30001')->assertStatus(422);

        $bill = $this->bill(['extras' => [['label' => 'Returns', 'amount' => 120]]], '29900', '30003')->assertCreated()
            ->assertJsonPath('bill_no', 'VB-2026-00001')->assertJsonPath('state', 'open')->json();
        $this->assertEquals(1120, $bill['amount']);
        $this->bill([], '30003')->assertStatus(422);
        $this->byHand(['vendor_name' => 'Prepaid Shop', 'reference_no' => '30003'])->assertStatus(422);
        $this->assertSame(['Small Shop'], array_column($this->getJson($this->url('vendor-bills'))->json('to_bill'), 'vendor_name'));

        // The DMS gives a billed invoice COD later: no cashout behind the bill's back, and the bill says so.
        $this->invoices['30003'][3] = 5000;
        $this->read();
        $this->assertSame(2, CodCashout::count());
        $this->getJson($this->url('vendor-bills'))->assertJsonPath('bills.0.differs', true);

        // Cancelled, its invoices are free again.
        $this->postJson($this->url("vendor-bills/{$bill['id']}/cancel"), ['reason' => 'Wrong charge'])->assertOk()->assertJsonPath('state', 'cancelled');
        $this->bill([], '29900')->assertCreated()->assertJsonPath('bill_no', 'VB-2026-00002');
    }

    public function test_a_payment_closes_the_bill_and_a_rejected_one_opens_it_again(): void
    {
        $this->billsOn();
        $id = $this->bill([], '29900', '30003')->json('id');
        $pay = ['date' => '2026-12-25', 'payment_method' => 'cash'];
        $this->postJson($this->url("vendor-bills/{$id}/payment"), ['date' => '2026-12-26'] + $pay)->assertStatus(422);
        $this->postJson($this->url("vendor-bills/{$id}/payment"), $pay)->assertOk()->assertJsonPath('state', 'paid');
        $this->postJson($this->url("vendor-bills/{$id}/payment"), $pay)->assertStatus(422);

        $entry = Transaction::sole();
        $this->assertEquals(['income', 1000, 'pending', 'cash', 'vendor_bill'], [$entry->type, $entry->amount, $entry->status, $entry->payment_method, $entry->source]);
        $this->assertSame('Delivery charges', $entry->category->name);

        $entry->update(['status' => 'rejected']);
        $this->getJson($this->url('vendor-bills'))->assertJsonPath('bills.0.state', 'open');
        $entry->delete();
        $this->postJson($this->url("vendor-bills/{$id}/payment"), $pay)->assertOk();
    }

    public function test_a_bill_can_come_off_the_vendors_next_cashout(): void
    {
        $this->invoices['30005'] = [3, '2026-12-25', 'Prepaid Shop', 4000, 0, 100, 0, 'Unpaid'];
        $this->invoices['30006'] = [3, '2026-12-25', 'Prepaid Shop', 2000, 0, 100, 0, 'Unpaid'];
        $this->billsOn();
        $id = $this->bill([], '29900', '30003')->json('id');
        $cashout = CodCashout::where('reference_no', '30005')->sole();
        $other = CodCashout::where('reference_no', '30006')->sole();

        $this->assertCount(2, $this->getJson($this->url('vendor-bills'))->json('bills.0.cashouts'));
        $this->postJson($this->url("vendor-bills/{$id}/cashout"), ['cashout_id' => CodCashout::where('reference_no', '30001')->value('id')])->assertStatus(422);
        $this->postJson($this->url("vendor-bills/{$id}/cashout"), ['cashout_id' => $cashout->id])->assertOk()->assertJsonPath('state', 'taken_off');

        $this->assertEquals([2890, 1000], [$cashout->refresh()->cashout_amount, $cashout->additional_charges]);
        $this->assertSame(0, Transaction::count());

        // Two cashouts put together keep the bill settled. Its line taken out opens it.
        $this->postJson($this->url("cod-cashouts/{$other->id}/combine"), ['cashout_ids' => [$cashout->id]])->assertOk();
        $this->getJson($this->url('vendor-bills'))->assertJsonPath('bills.0.state', 'taken_off');
        $this->putJson($this->url("cod-cashouts/{$other->id}"), ['extra_charges' => []])->assertOk();
        $this->getJson($this->url('vendor-bills'))->assertJsonPath('bills.0.state', 'open');
    }

    public function test_the_cod_report_is_read_once_a_day_and_its_failure_stops_nothing(): void
    {
        $this->billsOn();
        $reports = fn () => count(array_keys($this->asked, 'GET /dmsadmin/reports/load-cod-report', true));
        $this->assertSame(1, $reports());
        $this->travel(61)->minutes();
        $this->artisan('dms:fill-cashouts');
        $this->assertSame(1, $reports());

        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:05', 'Asia/Kathmandu'));
        $this->report = null;
        $this->invoices['30010'] = [1, '2026-12-26', 'Sample Shop', 900, 0, 100, 0, 'Unpaid'];
        $this->artisan('dms:fill-cashouts');
        $this->assertNotNull(CashoutInvoiceSetting::sole()->bills_note);
        $this->assertNull(CashoutInvoiceSetting::sole()->note);
        $this->assertTrue(CodCashout::where('reference_no', '30010')->exists());
        // Yesterday's report still stands.
        $this->getJson($this->url('vendor-bills'))->assertJsonPath('settings.read_on', '2026-12-25')->assertJsonCount(2, 'to_bill');
    }
}
