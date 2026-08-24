<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\BillPostingService;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\InvoicePostingService;
use App\Services\Accounting\LedgerReportService;
use App\Services\Accounting\PaymentAllocationService;
use App\Services\Accounting\VatReturnService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class VatReturnAndLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Customer $customer;

    private Vendor $vendor;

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
            'name' => 'Packrs VAT',
            'base_currency_id' => $this->npr->id, 'currency' => 'NPR',
            'is_vat_registered' => true, 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['ar', 'ap'], $this->user,
        );
        $this->user->assignRole('Owner');

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'code' => 'C-1', 'name' => 'Test Customer',
            'tax_treatment' => 'vat', 'currency_id' => $this->npr->id,
        ]);
        $this->vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Test Vendor', 'is_active' => true, 'created_by' => $this->user->id,
        ]);

        $this->vat = TaxRate::where('company_id', $this->company->id)->where('name', 'VAT 13%')->firstOrFail();
    }

    public function test_vat_return_nets_output_vs_input(): void
    {
        $revenue = Account::where('code', '4100')->firstOrFail();
        $expense = Account::where('code', '6200')->firstOrFail();

        // 1 sales invoice of 10,000 + 1,300 VAT output.
        app(InvoicePostingService::class)->createInvoice(
            company: $this->company, customer: $this->customer,
            issueDate: CarbonImmutable::create(2026, 6, 15),
            lines: [['description' => 'Sale', 'qty' => '1', 'unit_price' => '10000', 'tax_rate_id' => $this->vat->id, 'revenue_account_id' => $revenue->id]],
            currencyId: $this->npr->id, post: true, by: $this->user,
        );

        // 1 bill of 4,000 + 520 VAT input.
        app(BillPostingService::class)->createBill(
            company: $this->company, vendor: $this->vendor,
            billDate: CarbonImmutable::create(2026, 6, 18),
            lines: [['description' => 'Utility', 'qty' => '1', 'unit_price' => '4000', 'tax_rate_id' => $this->vat->id, 'expense_account_id' => $expense->id]],
            currencyId: $this->npr->id, post: true, by: $this->user,
        );

        $return = app(VatReturnService::class)->generate(
            $this->company,
            CarbonImmutable::create(2026, 6, 1),
            CarbonImmutable::create(2026, 6, 30),
        );

        $this->assertEquals('1300.0000', $return['totals']['output_tax']);
        $this->assertEquals('520.0000', $return['totals']['input_tax']);
        $this->assertEquals('780.0000', $return['totals']['net_payable']);
        $this->assertTrue($return['totals']['is_payable']);
    }

    public function test_sales_and_purchase_books_list_documents(): void
    {
        $revenue = Account::where('code', '4100')->firstOrFail();
        $expense = Account::where('code', '6200')->firstOrFail();

        app(InvoicePostingService::class)->createInvoice(
            company: $this->company, customer: $this->customer,
            issueDate: CarbonImmutable::create(2026, 6, 15),
            lines: [['description' => 'Sale', 'qty' => '1', 'unit_price' => '5000', 'tax_rate_id' => $this->vat->id, 'revenue_account_id' => $revenue->id]],
            currencyId: $this->npr->id, post: true, by: $this->user,
        );
        app(BillPostingService::class)->createBill(
            company: $this->company, vendor: $this->vendor,
            billDate: CarbonImmutable::create(2026, 6, 18),
            lines: [['description' => 'Utility', 'qty' => '1', 'unit_price' => '2000', 'tax_rate_id' => $this->vat->id, 'expense_account_id' => $expense->id]],
            currencyId: $this->npr->id, post: true, by: $this->user,
        );

        $sales = app(VatReturnService::class)->salesBook(
            $this->company,
            CarbonImmutable::create(2026, 6, 1),
            CarbonImmutable::create(2026, 6, 30),
        );
        $this->assertCount(1, $sales['lines']);
        $this->assertEquals('5650.0000', $sales['totals']['gross']); // 5000 + 13% VAT

        $purchases = app(VatReturnService::class)->purchaseBook(
            $this->company,
            CarbonImmutable::create(2026, 6, 1),
            CarbonImmutable::create(2026, 6, 30),
        );
        $this->assertCount(1, $purchases['lines']);
        $this->assertEquals('2260.0000', $purchases['totals']['gross']); // 2000 + 13%
    }

    public function test_ledger_for_cash_account_shows_running_balance(): void
    {
        $cash = Account::where('code', '1110')->firstOrFail();
        $revenue = Account::where('code', '4100')->firstOrFail();

        // Cash sale 1000.
        $inv = Invoice::query()->getModel(); // just to silence unused-import
        app(InvoicePostingService::class)->createInvoice(
            company: $this->company, customer: $this->customer,
            issueDate: CarbonImmutable::create(2026, 6, 1),
            lines: [['description' => 'Cash sale', 'qty' => '1', 'unit_price' => '1000', 'revenue_account_id' => $revenue->id]],
            currencyId: $this->npr->id, post: true, by: $this->user,
        );
        // Simulate receiving payment to cash.
        app(PaymentAllocationService::class)->recordCustomerPayment(
            company: $this->company, customer: $this->customer,
            paymentDate: CarbonImmutable::create(2026, 6, 3),
            method: 'cash', amount: '1000', currencyId: $this->npr->id,
            allocations: [['invoice_id' => Invoice::query()->firstOrFail()->id, 'amount' => '1000']],
            by: $this->user,
        );

        $ledger = app(LedgerReportService::class)->forAccount(
            $this->company, $cash,
            CarbonImmutable::create(2026, 6, 1),
            CarbonImmutable::create(2026, 6, 30),
        );

        $this->assertCount(1, $ledger['lines']);
        $this->assertEquals('1000.0000', $ledger['lines'][0]['debit']);
        $this->assertEquals('1000.0000', $ledger['closing_balance']);
    }
}
