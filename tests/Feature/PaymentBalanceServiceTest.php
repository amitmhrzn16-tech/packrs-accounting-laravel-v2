<?php

namespace Tests\Feature;

use App\Models\AdvancePayment;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\PaymentMethod;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Models\User;
use App\Services\PaymentBalanceService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Locks in the daily_cash inflow/outflow classification used by the
 * Contra Entries balance formula.
 *
 * Regression target (2026-05-14): "COD collection" daily-cash rows were
 * mis-classified as outflows by dailyCashSplit() and silently subtracted
 * from the per-method balance, dragging Available-to-Transfer into deep
 * negatives — laxmi Sunrise Bank showed -96.35L when the real position
 * was a positive surplus. The fix recognises both `cod_collection` and
 * "COD collection" (production data carries both spellings) as inflows.
 */
class PaymentBalanceServiceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Staff $staff;

    private PaymentBalanceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Tester',
            'email' => 'pb-tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Balance Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        $this->staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Test Rider',
            'position' => 'rider',
            'salary' => 0,
            'created_by' => $this->user->id,
        ]);

        $this->service = app(PaymentBalanceService::class);
    }

    private function makeMethod(string $key, ?string $label = null, float $opening = 0): PaymentMethod
    {
        return PaymentMethod::create([
            'company_id' => $this->company->id,
            'key' => $key,
            'label' => $label ?? ucfirst($key),
            'opening_balance' => $opening,
            'is_active' => true,
        ]);
    }

    private function makeDailyCash(string $category, string $methodKey, float $amount, ?array $lines = null): DailyCashPayment
    {
        return DailyCashPayment::create([
            'company_id' => $this->company->id,
            'staff_id' => $this->staff->id,
            'date' => '2026-05-01',
            'amount' => $amount,
            'category' => $category,
            'payment_method' => $methodKey,
            'lines' => $lines,
            'status' => 'approved',
            'created_by' => $this->user->id,
        ]);
    }

    public function test_cod_collection_with_space_is_treated_as_inflow(): void
    {
        $this->makeMethod('laxmi_sunrise_bank', 'Laxmi Sunrise Bank', 1_000_000);

        // Production stores the category as "COD collection" (space, capital C),
        // not the underscored form. dailyCashSplit must normalise on read.
        $this->makeDailyCash('COD collection', 'laxmi_sunrise_bank', 7_433_213);

        $b = $this->service->breakdownFor($this->company->id, 'laxmi_sunrise_bank');
        $this->assertNotNull($b);
        $this->assertEqualsWithDelta(
            1_000_000 + 7_433_213,
            $b['approved_balance'],
            0.01,
            'COD collection must add to balance, not subtract.',
        );
    }

    public function test_rider_collection_category_is_inflow(): void
    {
        $this->makeMethod('cash', 'Cash', 0);
        $this->makeDailyCash('rider_collection', 'cash', 1_586_504);

        $b = $this->service->breakdownFor($this->company->id, 'cash');
        $this->assertEqualsWithDelta(1_586_504, $b['approved_balance'], 0.01);
    }

    public function test_fuel_category_is_outflow(): void
    {
        $this->makeMethod('fonepay_qr', 'Fonepay QR', 50_000);
        $this->makeDailyCash('fuel', 'fonepay_qr', 20_120);

        $b = $this->service->breakdownFor($this->company->id, 'fonepay_qr');
        // 50_000 opening minus 20_120 fuel = 29_880
        $this->assertEqualsWithDelta(29_880, $b['approved_balance'], 0.01);
    }

    public function test_split_lines_per_payment_method_route_inflow_correctly(): void
    {
        $this->makeMethod('cash', 'Cash');
        $this->makeMethod('fonepay_qr', 'Fonepay QR');
        $this->makeMethod('laxmi_sunrise_bank', 'Laxmi Sunrise Bank');

        // Single COD collection deposit split across three buckets — each
        // bucket should see its own line as an inflow, not as outflow.
        $this->makeDailyCash('COD collection', 'mixed', 13_581_635, [
            ['payment_method' => 'cash',                'amount' => 2_756_715, 'category' => 'COD collection'],
            ['payment_method' => 'fonepay_qr',          'amount' => 3_391_707, 'category' => 'COD collection'],
            ['payment_method' => 'laxmi_sunrise_bank',  'amount' => 7_433_213, 'category' => 'COD collection'],
        ]);

        $this->assertEqualsWithDelta(
            2_756_715,
            $this->service->breakdownFor($this->company->id, 'cash')['approved_balance'],
            0.01,
        );
        $this->assertEqualsWithDelta(
            3_391_707,
            $this->service->breakdownFor($this->company->id, 'fonepay_qr')['approved_balance'],
            0.01,
        );
        $this->assertEqualsWithDelta(
            7_433_213,
            $this->service->breakdownFor($this->company->id, 'laxmi_sunrise_bank')['approved_balance'],
            0.01,
        );
    }

    private function makeCashout(string $status, float $net, ?string $method, ?array $lines = null): CodCashout
    {
        return CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => 'Vendor X',
            'date' => '2026-05-10',
            'collection_amount' => $net,
            'total_cod_payment' => $net,
            'cashout_amount' => $net,
            'payment_method' => $method,
            'payment_lines' => $lines,
            'reference_no' => 'REF-'.$status,
            'status' => $status,
            'created_by' => $this->user->id,
        ]);
    }

    public function test_split_cashout_deducts_each_method_when_completed(): void
    {
        $this->makeMethod('cash', 'Cash', 100_000);
        $this->makeMethod('bank', 'Bank', 100_000);

        // Net payout of 9,000 split across two methods, completed → each
        // method's share leaves its bucket.
        $this->makeCashout('completed', 9_000, 'mixed', [
            ['payment_method' => 'cash', 'amount' => 3_000],
            ['payment_method' => 'bank', 'amount' => 6_000],
        ]);

        $this->assertEqualsWithDelta(
            97_000,
            $this->service->breakdownFor($this->company->id, 'cash')['available'],
            0.01,
        );
        $this->assertEqualsWithDelta(
            94_000,
            $this->service->breakdownFor($this->company->id, 'bank')['available'],
            0.01,
        );
    }

    public function test_pending_split_cashout_does_not_reduce_available(): void
    {
        $this->makeMethod('cash', 'Cash', 100_000);
        $this->makeMethod('bank', 'Bank', 100_000);

        $this->makeCashout('pending', 9_000, 'mixed', [
            ['payment_method' => 'cash', 'amount' => 3_000],
            ['payment_method' => 'bank', 'amount' => 6_000],
        ]);

        $cash = $this->service->breakdownFor($this->company->id, 'cash');
        $bank = $this->service->breakdownFor($this->company->id, 'bank');

        // Available is untouched while pending; the obligation shows in pending_out.
        $this->assertEqualsWithDelta(100_000, $cash['available'], 0.01);
        $this->assertEqualsWithDelta(100_000, $bank['available'], 0.01);
        $this->assertEqualsWithDelta(3_000, $cash['pending_out'], 0.01);
        $this->assertEqualsWithDelta(6_000, $bank['pending_out'], 0.01);
    }

    public function test_unknown_category_defaults_to_outflow(): void
    {
        // We want unknown / new categories to stay on the conservative
        // (outflow) side so a typo can't silently inflate balances.
        $this->makeMethod('cash', 'Cash', 100_000);
        $this->makeDailyCash('office_supplies', 'cash', 5_000);

        $b = $this->service->breakdownFor($this->company->id, 'cash');
        $this->assertEqualsWithDelta(95_000, $b['approved_balance'], 0.01);
    }

    public function test_rejected_and_pending_rows_do_not_move_balance(): void
    {
        $this->makeMethod('cash', 'Cash', 100_000);

        // Approved inflow lands.
        $this->makeDailyCash('COD collection', 'cash', 10_000);

        // Pending / rejected rows are skipped (status != approved).
        DailyCashPayment::create([
            'company_id' => $this->company->id,
            'staff_id' => $this->staff->id,
            'date' => '2026-05-02',
            'amount' => 999_999,
            'category' => 'COD collection',
            'payment_method' => 'cash',
            'status' => 'pending',
            'created_by' => $this->user->id,
        ]);

        $b = $this->service->breakdownFor($this->company->id, 'cash');
        $this->assertEqualsWithDelta(110_000, $b['approved_balance'], 0.01);
    }

    /**
     * Money that never left must not be treated as spent.
     *
     * Both sums ran without a status filter, so a cancelled advance and a
     * salary run somebody had drafted but not paid were subtracted from the
     * spendable balance. Nothing on screen says a balance is low; the first
     * anyone hears of it is a COD cashout being refused for want of funds
     * that are sitting in the account.
     */
    public function test_cancelled_advances_and_unpaid_salaries_are_still_in_the_account(): void
    {
        $this->makeMethod('cash', 'Cash', 100_000);

        AdvancePayment::create([
            'company_id' => $this->company->id, 'staff_id' => $this->staff->id,
            'amount' => 30_000, 'date' => '2026-05-01', 'payment_method' => 'cash',
            'status' => 'cancelled', 'created_by' => $this->user->id,
        ]);

        SalaryPayment::create([
            'company_id' => $this->company->id, 'staff_id' => $this->staff->id,
            'month' => '2026-05', 'net_amount' => 25_000, 'payment_method' => 'cash',
            'status' => 'pending', 'created_by' => $this->user->id,
        ]);

        $b = $this->service->breakdownFor($this->company->id, 'cash');

        $this->assertEqualsWithDelta(100_000, $b['available'], 0.01);
        $this->assertEqualsWithDelta(0, $b['components']['advances'], 0.01);
        $this->assertEqualsWithDelta(0, $b['components']['salaries_paid'], 0.01);
    }

    /** What has genuinely gone out still goes out. */
    public function test_a_paid_salary_and_a_live_advance_do_reduce_it(): void
    {
        $this->makeMethod('cash', 'Cash', 100_000);

        AdvancePayment::create([
            'company_id' => $this->company->id, 'staff_id' => $this->staff->id,
            'amount' => 30_000, 'date' => '2026-05-01', 'payment_method' => 'cash',
            'status' => 'pending', 'created_by' => $this->user->id,
        ]);

        SalaryPayment::create([
            'company_id' => $this->company->id, 'staff_id' => $this->staff->id,
            'month' => '2026-05', 'net_amount' => 25_000, 'payment_method' => 'cash',
            'status' => 'paid', 'created_by' => $this->user->id,
        ]);

        $this->assertEqualsWithDelta(
            45_000,
            $this->service->breakdownFor($this->company->id, 'cash')['available'],
            0.01,
        );
    }

    /**
     * A refusal has to say which figure to go and look at.
     *
     * "Insufficient balance. Available: X, required: Y" gives two numbers and
     * no route from one to the other, so a balance that looks wrong stays
     * wrong — there are a dozen inputs and no way to tell which one is off.
     */
    public function test_the_refusal_shows_its_working(): void
    {
        $this->makeMethod('cash', 'Cash', 5_000);

        try {
            $this->service->assertSufficient($this->company->id, 'cash', 9_000);
            $this->fail('Expected the shortfall to be refused.');
        } catch (HttpResponseException $e) {
            $body = json_decode($e->getResponse()->getContent(), true);

            $this->assertStringContainsString('cash', $body['message']);
            $this->assertStringContainsString('opening balance 5,000.00', $body['message']);
            $this->assertSame('cash', $body['payment_method']);
            $this->assertEqualsWithDelta(5_000, $body['components']['opening_balance'], 0.01);
        }
    }
}
