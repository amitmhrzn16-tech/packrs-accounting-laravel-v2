<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\LiabilityEntry;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\PaymentBalanceService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Loans post to both ledgers: the payment-method (bank/cash) balance and the
 * formal GL (Dr Bank / Cr Loans Payable on borrow, reversed on repay).
 */
class LoanLedgerPostingTest extends TestCase
{
    use RefreshDatabase;

    public function test_borrow_and_repay_hit_bank_balance_and_gl(): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'Admin', 'email' => 'loan-gl@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'Loan Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);

        app()->instance('currentCompany', $company);
        setPermissionsTeamId($company->id);
        app(CompanyProvisioningService::class)->provision($company, 'logistics', ['banking'], $user);
        $user->assignRole('Owner');

        PaymentMethod::create([
            'company_id' => $company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 0, 'is_active' => true,
        ]);

        Sanctum::actingAs($user);
        $base = "/api/companies/{$company->id}/liabilities";
        $balance = app(PaymentBalanceService::class);

        // Borrow 100,000 into cash.
        $res = $this->postJson($base, [
            'type' => 'loan_borrowed', 'counterparty' => 'Nabil Bank',
            'payment_method' => 'cash', 'amount' => 100000, 'date' => '2026-07-15',
        ])->assertStatus(201);

        $id = $res->json('id');
        $entry = LiabilityEntry::findOrFail($id);
        $this->assertNotNull($entry->journal_entry_id, 'Borrow should post a journal entry.');

        // Bank/cash balance reflects the borrowed cash.
        $this->assertEqualsWithDelta(100000, $balance->balanceFor($company->id, 'cash'), 0.01);

        // GL: Loans Payable liability credited 100,000.
        $loanAcct = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)->where('name_en', 'Loans Payable')->firstOrFail();
        $credit = (float) $loanAcct->lines()->sum('credit');
        $this->assertEqualsWithDelta(100000, $credit, 0.01);

        // Repay in full from cash.
        $this->postJson("{$base}/{$id}/repay", [
            'paid_amount' => 100000, 'paid_date' => '2026-07-20', 'paid_payment_method' => 'cash',
        ])->assertOk();

        $entry->refresh();
        $this->assertNotNull($entry->repay_journal_entry_id, 'Repay should post a reversing entry.');
        // Cash back to zero after full repayment.
        $this->assertEqualsWithDelta(0, $balance->balanceFor($company->id, 'cash'), 0.01);
    }
}
