<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\Accounting\ArAgingService;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\InvoicePostingService;
use App\Services\Accounting\PaymentAllocationService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ArInvoiceFlowTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private Customer $customer;
    private Account $revenue;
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
            'name' => 'Packrs AR Test',
            'base_currency_id' => $this->npr->id,
            'currency' => 'NPR',
            'is_vat_registered' => true,
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['ar', 'banking'], $this->user,
        );
        $this->user->assignRole('Owner');

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'code' => 'CUST-001',
            'name' => 'ACME Courier Ltd',
            'pan' => '300123456',
            'tax_treatment' => 'vat',
            'currency_id' => $this->npr->id,
            'payment_terms_days' => 15,
        ]);

        $this->revenue = Account::where('code', '4100')->firstOrFail();
        $this->vat = TaxRate::where('company_id', $this->company->id)->where('name', 'VAT 13%')->firstOrFail();
    }

    public function test_creating_and_posting_a_vat_invoice_creates_balanced_je(): void
    {
        $invoice = app(InvoicePostingService::class)->createInvoice(
            company: $this->company,
            customer: $this->customer,
            issueDate: CarbonImmutable::create(2026, 6, 1),
            lines: [
                ['description' => 'Delivery service', 'qty' => '10', 'unit_price' => '100', 'tax_rate_id' => $this->vat->id, 'revenue_account_id' => $this->revenue->id],
            ],
            currencyId: $this->npr->id,
            post: true,
            by: $this->user,
        );

        $this->assertEquals('1000.0000', (string) $invoice->subtotal);
        $this->assertEquals('130.0000', (string) $invoice->tax_total);
        $this->assertEquals('1130.0000', (string) $invoice->total);
        $this->assertEquals('1130.0000', (string) $invoice->balance);
        $this->assertEquals('sent', $invoice->status);
        $this->assertNotNull($invoice->journal_entry_id);

        $entry = $invoice->entry()->with('lines')->first();
        $this->assertTrue($entry->isBalanced());
        // 3 lines: AR debit 1130, Revenue credit 1000, VAT credit 130.
        $this->assertEquals(3, $entry->lines->count());
    }

    public function test_partial_payment_flips_invoice_to_partial_then_paid(): void
    {
        $invoice = app(InvoicePostingService::class)->createInvoice(
            company: $this->company,
            customer: $this->customer,
            issueDate: CarbonImmutable::create(2026, 6, 1),
            lines: [
                ['description' => 'Service', 'qty' => '1', 'unit_price' => '1000', 'revenue_account_id' => $this->revenue->id],
            ],
            currencyId: $this->npr->id,
            post: true,
            by: $this->user,
        );

        app(PaymentAllocationService::class)->recordCustomerPayment(
            company: $this->company,
            customer: $this->customer,
            paymentDate: CarbonImmutable::create(2026, 6, 5),
            method: 'bank_transfer',
            amount: '300',
            currencyId: $this->npr->id,
            allocations: [['invoice_id' => $invoice->id, 'amount' => '300']],
            by: $this->user,
        );

        $invoice->refresh();
        $this->assertEquals('partial', $invoice->status);
        $this->assertEquals('300.0000', (string) $invoice->paid_total);
        $this->assertEquals('700.0000', (string) $invoice->balance);

        app(PaymentAllocationService::class)->recordCustomerPayment(
            company: $this->company,
            customer: $this->customer,
            paymentDate: CarbonImmutable::create(2026, 6, 10),
            method: 'cash',
            amount: '700',
            currencyId: $this->npr->id,
            allocations: [['invoice_id' => $invoice->id, 'amount' => '700']],
            by: $this->user,
        );

        $invoice->refresh();
        $this->assertEquals('paid', $invoice->status);
        $this->assertEquals('1000.0000', (string) $invoice->paid_total);
        $this->assertEquals('0.0000', (string) $invoice->balance);
    }

    public function test_overallocation_rejected(): void
    {
        $invoice = app(InvoicePostingService::class)->createInvoice(
            company: $this->company, customer: $this->customer,
            issueDate: CarbonImmutable::create(2026, 6, 1),
            lines: [['description' => 'Service', 'qty' => '1', 'unit_price' => '500', 'revenue_account_id' => $this->revenue->id]],
            currencyId: $this->npr->id, post: true, by: $this->user,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('exceeds balance');

        app(PaymentAllocationService::class)->recordCustomerPayment(
            company: $this->company, customer: $this->customer,
            paymentDate: CarbonImmutable::create(2026, 6, 5),
            method: 'cash', amount: '700', currencyId: $this->npr->id,
            allocations: [['invoice_id' => $invoice->id, 'amount' => '700']],
            by: $this->user,
        );
    }

    public function test_voiding_an_unpaid_invoice_reverses_the_je(): void
    {
        $invoice = app(InvoicePostingService::class)->createInvoice(
            company: $this->company, customer: $this->customer,
            issueDate: CarbonImmutable::create(2026, 6, 1),
            lines: [['description' => 'Service', 'qty' => '1', 'unit_price' => '500', 'revenue_account_id' => $this->revenue->id]],
            currencyId: $this->npr->id, post: true, by: $this->user,
        );

        $originalEntry = $invoice->entry;
        $this->assertTrue($originalEntry->is_posted);

        app(InvoicePostingService::class)->void($invoice, 'Customer cancelled', $this->user);

        $invoice->refresh();
        $this->assertEquals('void', $invoice->status);
        $originalEntry->refresh();
        $this->assertTrue($originalEntry->is_reversed);
    }

    public function test_ar_aging_puts_overdue_invoices_in_correct_bucket(): void
    {
        // Overdue 45 days as of 2026-07-20 (issued 2026-06-05, due 2026-06-05 → 45 days later).
        app(InvoicePostingService::class)->createInvoice(
            company: $this->company, customer: $this->customer,
            issueDate: CarbonImmutable::create(2026, 6, 5),
            lines: [['description' => 'Service', 'qty' => '1', 'unit_price' => '1000', 'revenue_account_id' => $this->revenue->id]],
            currencyId: $this->npr->id, post: true, by: $this->user,
        );

        // Current (issued today, due future).
        app(InvoicePostingService::class)->createInvoice(
            company: $this->company, customer: $this->customer,
            issueDate: CarbonImmutable::create(2026, 7, 15),
            lines: [['description' => 'Service', 'qty' => '1', 'unit_price' => '2000', 'revenue_account_id' => $this->revenue->id]],
            currencyId: $this->npr->id, post: true, by: $this->user,
        );

        $aging = app(ArAgingService::class)->generate($this->company, CarbonImmutable::create(2026, 7, 20));

        $this->assertEquals('3000.0000', $aging['grand_total']);
        // issue 2026-06-05, term 15d -> due 2026-06-20, asof 2026-07-20 -> 30 days overdue -> 1_30 bucket.
        $this->assertEquals('1000.0000', $aging['totals']['1_30']);
        $this->assertEquals('2000.0000', $aging['totals']['current']);
    }
}
