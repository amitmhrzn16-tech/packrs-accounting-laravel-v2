<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Currency;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\ApAgingService;
use App\Services\Accounting\BillPostingService;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\PaymentAllocationService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ApBillFlowTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Vendor $vendor;

    private Account $rentExpense;

    private TaxRate $vat;

    private Currency $npr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Tester', 'email' => 'tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs AP Test',
            'base_currency_id' => $this->npr->id,
            'currency' => 'NPR',
            'is_vat_registered' => true,
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['ap', 'banking'], $this->user,
        );
        $this->user->assignRole('Owner');

        $this->vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Office Landlord Pvt Ltd',
            'pan_vat' => '600999888',
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        $this->rentExpense = Account::where('code', '6200')->firstOrFail();
        $this->vat = TaxRate::where('company_id', $this->company->id)->where('name', 'VAT 13%')->firstOrFail();
    }

    public function test_creating_and_posting_a_vat_bill_creates_balanced_je(): void
    {
        $bill = app(BillPostingService::class)->createBill(
            company: $this->company,
            vendor: $this->vendor,
            billDate: CarbonImmutable::create(2026, 6, 1),
            lines: [
                ['description' => 'Monthly rent', 'qty' => '1', 'unit_price' => '10000', 'tax_rate_id' => $this->vat->id, 'expense_account_id' => $this->rentExpense->id],
            ],
            currencyId: $this->npr->id,
            post: true,
            by: $this->user,
        );

        $this->assertEquals('10000.0000', (string) $bill->subtotal);
        $this->assertEquals('1300.0000', (string) $bill->tax_total);
        $this->assertEquals('11300.0000', (string) $bill->total);
        $this->assertEquals('11300.0000', (string) $bill->balance);
        $this->assertEquals('open', $bill->status);

        $entry = $bill->entry()->with('lines')->first();
        $this->assertTrue($entry->isBalanced());
        // 3 lines: Rent 10000 DR, VAT input 1300 DR, AP 11300 CR.
        $this->assertEquals(3, $entry->lines->count());
    }

    public function test_vendor_payment_allocates_and_flips_bill_status(): void
    {
        $bill = app(BillPostingService::class)->createBill(
            company: $this->company,
            vendor: $this->vendor,
            billDate: CarbonImmutable::create(2026, 6, 1),
            lines: [['description' => 'Rent', 'qty' => '1', 'unit_price' => '5000', 'expense_account_id' => $this->rentExpense->id]],
            currencyId: $this->npr->id,
            post: true,
            by: $this->user,
        );

        app(PaymentAllocationService::class)->recordVendorPayment(
            company: $this->company,
            vendor: $this->vendor,
            paymentDate: CarbonImmutable::create(2026, 6, 5),
            method: 'bank_transfer',
            amount: '2000',
            currencyId: $this->npr->id,
            allocations: [['bill_id' => $bill->id, 'amount' => '2000']],
            by: $this->user,
        );

        $bill->refresh();
        $this->assertEquals('partial', $bill->status);
        $this->assertEquals('2000.0000', (string) $bill->paid_total);
        $this->assertEquals('3000.0000', (string) $bill->balance);

        app(PaymentAllocationService::class)->recordVendorPayment(
            company: $this->company,
            vendor: $this->vendor,
            paymentDate: CarbonImmutable::create(2026, 6, 8),
            method: 'cash',
            amount: '3000',
            currencyId: $this->npr->id,
            allocations: [['bill_id' => $bill->id, 'amount' => '3000']],
            by: $this->user,
        );

        $bill->refresh();
        $this->assertEquals('paid', $bill->status);
        $this->assertEquals('0.0000', (string) $bill->balance);
    }

    public function test_ap_aging_buckets_overdue_bills(): void
    {
        app(BillPostingService::class)->createBill(
            company: $this->company,
            vendor: $this->vendor,
            billDate: CarbonImmutable::create(2026, 6, 1),
            dueDate: CarbonImmutable::create(2026, 6, 15),
            lines: [['description' => 'Old bill', 'qty' => '1', 'unit_price' => '5000', 'expense_account_id' => $this->rentExpense->id]],
            currencyId: $this->npr->id,
            post: true,
            by: $this->user,
        );
        app(BillPostingService::class)->createBill(
            company: $this->company,
            vendor: $this->vendor,
            billDate: CarbonImmutable::create(2026, 7, 15),
            dueDate: CarbonImmutable::create(2026, 8, 15),
            lines: [['description' => 'Current bill', 'qty' => '1', 'unit_price' => '2000', 'expense_account_id' => $this->rentExpense->id]],
            currencyId: $this->npr->id,
            post: true,
            by: $this->user,
        );

        $aging = app(ApAgingService::class)->generate($this->company, CarbonImmutable::create(2026, 7, 20));

        $this->assertEquals('7000.0000', $aging['grand_total']);
        // bill 1 due 2026-06-15, asof 2026-07-20 -> 35 days overdue -> 31_60.
        $this->assertEquals('5000.0000', $aging['totals']['31_60']);
        $this->assertEquals('2000.0000', $aging['totals']['current']);
    }
}
