<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\InvoicePostingService;
use App\Services\Accounting\BillPostingService;
use App\Services\Accounting\PaymentAllocationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Creates a fully-wired demo company with owner user, sample customer, vendor,
 * one paid invoice and one open bill. Idempotent — skips if the demo email
 * already exists.
 */
class DemoCompanySeeder extends Seeder
{
    public function run(): void
    {
        if (User::where('email', 'demo@packrs.test')->exists()) {
            $this->command?->warn('Demo user already exists; skipping.');
            return;
        }

        $user = User::create([
            'name' => 'Demo Owner',
            'email' => 'demo@packrs.test',
            'password_hash' => Hash::make('DemoPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();

        $company = Company::create([
            'name' => 'Packrs Courier & Packaging',
            'legal_name' => 'Packrs Courier & Packaging Pvt Ltd',
            'pan' => '300123456',
            'is_vat_registered' => true,
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'date_preference' => 'both',
            'locale' => 'en',
            'created_by_id' => $user->id,
        ]);

        \App\Models\CompanyUser::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'role' => 'company_admin',
        ]);

        app()->instance('currentCompany', $company);
        setPermissionsTeamId($company->id);

        app(CompanyProvisioningService::class)->provision(
            $company,
            'logistics',
            ['ar', 'ap', 'banking', 'payroll', 'inventory', 'fixed_assets'],
            $user,
        );
        $user->assignRole('Owner');

        $revenue = \App\Models\Account::where('code', '4100')->firstOrFail();
        $rentExpense = \App\Models\Account::where('code', '6200')->firstOrFail();
        $vat = \App\Models\TaxRate::where('company_id', $company->id)->where('name', 'VAT 13%')->firstOrFail();

        $customer = Customer::create([
            'company_id' => $company->id,
            'code' => 'CUST-001',
            'name' => 'Demo Retail Client',
            'pan' => '300999888',
            'email' => 'client@example.com',
            'tax_treatment' => 'vat',
            'currency_id' => $npr->id,
            'payment_terms_days' => 15,
        ]);

        $vendor = Vendor::create([
            'company_id' => $company->id,
            'name' => 'Demo Office Landlord',
            'pan_vat' => '400111222',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        // One posted invoice (VAT).
        $invoice = app(InvoicePostingService::class)->createInvoice(
            company: $company, customer: $customer,
            issueDate: CarbonImmutable::now()->subDays(5),
            lines: [
                ['description' => 'Nationwide delivery service', 'qty' => '10', 'unit_price' => '500', 'tax_rate_id' => $vat->id, 'revenue_account_id' => $revenue->id],
            ],
            currencyId: $npr->id, post: true, by: $user,
        );

        // Partial payment against the invoice.
        app(PaymentAllocationService::class)->recordCustomerPayment(
            company: $company, customer: $customer,
            paymentDate: CarbonImmutable::now()->subDays(2),
            method: 'bank_transfer', amount: '2000', currencyId: $npr->id,
            allocations: [['invoice_id' => $invoice->id, 'amount' => '2000']],
            by: $user,
        );

        // One open bill.
        app(BillPostingService::class)->createBill(
            company: $company, vendor: $vendor,
            billDate: CarbonImmutable::now()->subDays(3),
            lines: [
                ['description' => 'Monthly rent', 'qty' => '1', 'unit_price' => '8000', 'tax_rate_id' => $vat->id, 'expense_account_id' => $rentExpense->id],
            ],
            currencyId: $npr->id, post: true, by: $user,
        );

        $this->command?->info("Demo company created: {$company->name} ({$company->id})");
        $this->command?->info("Login: demo@packrs.test / DemoPass!234");
    }
}
