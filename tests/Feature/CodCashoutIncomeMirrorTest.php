<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\PaymentBalanceService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Locks in the mirrored "Delivery charges" income Transaction emitted
 * by the COD cashout flow. The cashout's total service charges land
 * on P&L as an income row tagged source='cod_cashout' so:
 *
 *   - The reports / Transactions page show service-charge revenue,
 *     attributed to the same payment method the cashout was paid
 *     from.
 *   - PaymentBalanceService EXCLUDES that mirrored income from the
 *     channel balance because the bucket math already retains the
 *     charges via cod_collection − cashout_amount. Counting it twice
 *     would over-credit the bucket.
 */
class CodCashoutIncomeMirrorTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Cashout Tester',
            'email' => 'cashout-tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs COD Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company,
            'logistics',
            ['banking', 'cod_cashout'],
            $this->user,
        );
        $this->user->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        PaymentMethod::create([
            'company_id' => $this->company->id,
            'key' => 'laxmi_sunrise_bank',
            'label' => 'Laxmi Sunrise Bank',
            'opening_balance' => 50_000,
            'is_active' => true,
        ]);
    }

    private function postCashout(array $overrides = [])
    {
        $payload = array_merge([
            'vendor_name' => 'Acme Vendor',
            'date' => '2026-05-01',
            'collection_amount' => 10_000,
            'cashout_amount' => 9_300,
            'commission' => 500,
            'inside_valley_charges' => 100,
            'outside_valley_charges' => 50,
            'banking_charges' => 25,
            'cancellation_charges' => 0,
            'additional_charges' => 25,
            'payment_method' => 'laxmi_sunrise_bank',
            'reference_no' => 'COD-' . uniqid(),
            'status' => 'completed',
        ], $overrides);

        return $this->post(
            "/api/companies/{$this->company->id}/cod-cashouts",
            $payload,
            ['Accept' => 'application/json'],
        );
    }

    public function test_store_creates_mirrored_delivery_charges_income(): void
    {
        $this->actingAs($this->user);
        $this->postCashout()->assertCreated();

        $cashout = CodCashout::where('company_id', $this->company->id)->firstOrFail();

        $txn = Transaction::where('source', 'cod_cashout')
            ->where('source_id', $cashout->id)
            ->first();
        $this->assertNotNull($txn, 'Expected a mirrored income Transaction.');

        // 500 + 100 + 50 + 25 + 25 = 700
        $this->assertEqualsWithDelta(700, (float) $txn->amount, 0.01);
        $this->assertSame('income', $txn->type);
        $this->assertSame('laxmi_sunrise_bank', $txn->payment_method);

        $category = Category::find($txn->category_id);
        $this->assertNotNull($category);
        $this->assertSame('Delivery charges', $category->name);
        $this->assertSame('income', $category->type);
        $this->assertSame($this->company->id, $category->company_id);
    }

    public function test_update_keeps_amount_and_payment_method_in_sync(): void
    {
        $this->actingAs($this->user);
        $this->postCashout()->assertCreated();
        $cashout = CodCashout::where('company_id', $this->company->id)->firstOrFail();

        // Add a second payment method and re-route the cashout.
        PaymentMethod::create([
            'company_id' => $this->company->id,
            'key' => 'cash',
            'label' => 'Cash',
            'opening_balance' => 200_000,
            'is_active' => true,
        ]);

        $this->put(
            "/api/companies/{$this->company->id}/cod-cashouts/{$cashout->id}",
            [
                'commission' => 800, // was 500
                'payment_method' => 'cash', // re-route
                'reference_no' => $cashout->reference_no,
            ],
            ['Accept' => 'application/json'],
        )->assertOk();

        $txn = Transaction::where('source', 'cod_cashout')
            ->where('source_id', $cashout->id)
            ->first();
        $this->assertNotNull($txn);
        // 800 + 100 + 50 + 25 + 0 + 25 = 1000
        $this->assertEqualsWithDelta(1_000, (float) $txn->amount, 0.01);
        $this->assertSame('cash', $txn->payment_method);
    }

    public function test_reusing_one_delivery_charges_category_per_company(): void
    {
        $this->actingAs($this->user);
        $this->postCashout()->assertCreated();
        $this->postCashout(['reference_no' => 'COD-2'])->assertCreated();
        $this->postCashout(['reference_no' => 'COD-3'])->assertCreated();

        $this->assertSame(
            1,
            Category::where('company_id', $this->company->id)
                ->where('type', 'income')
                ->whereRaw('LOWER(name) = ?', ['delivery charges'])
                ->count(),
            'Three cashouts must share a single "Delivery charges" category.',
        );
    }

    public function test_payment_balance_excludes_cod_cashout_income(): void
    {
        $this->actingAs($this->user);
        // Match the cod_collection inflow the bucket would normally receive
        // when a rider drops 10k off into the bank. Without this seed,
        // we'd be testing the wrong shape — the prod bucket sees
        //   +cod_collection − cashout_amount = charges retained.
        Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'cod_collection',
            'amount' => 10_000,
            'date' => '2026-05-01',
            'particulars' => 'Rider deposit',
            'payment_method' => 'laxmi_sunrise_bank',
            'status' => 'approved',
            'created_by_id' => $this->user->id,
        ]);

        $this->postCashout()->assertCreated();

        // Approve cashout to count it in $codCompleted (the controller
        // marked status='completed' already, so it should reflect).
        $cashout = CodCashout::where('company_id', $this->company->id)->firstOrFail();
        $this->assertSame('completed', $cashout->status);

        $balance = app(PaymentBalanceService::class)
            ->breakdownFor($this->company->id, 'laxmi_sunrise_bank');

        // 50_000 opening
        // + 10_000 cod_collection
        // − 9_300 cashout_amount
        // (NOT + 700 income — that's the cod_cashout mirror, must be excluded)
        // = 50_700
        $this->assertEqualsWithDelta(50_700, $balance['approved_balance'], 0.01);
    }

    public function test_cashout_with_no_charges_does_not_create_income(): void
    {
        $this->actingAs($this->user);
        $this->postCashout([
            'cashout_amount' => 10_000,
            'commission' => 0,
            'inside_valley_charges' => 0,
            'outside_valley_charges' => 0,
            'banking_charges' => 0,
            'cancellation_charges' => 0,
            'additional_charges' => 0,
        ])->assertCreated();

        $this->assertSame(
            0,
            Transaction::where('company_id', $this->company->id)
                ->where('source', 'cod_cashout')
                ->count(),
            'Zero-charge cashout should not emit a phantom income Transaction.',
        );
    }
}
