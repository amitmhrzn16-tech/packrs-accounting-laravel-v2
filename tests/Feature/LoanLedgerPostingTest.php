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

    public function test_partial_repayments_accumulate_and_debit_each_method(): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'Admin', 'email' => 'loan-partial@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'Partial Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);

        app()->instance('currentCompany', $company);
        setPermissionsTeamId($company->id);
        app(CompanyProvisioningService::class)->provision($company, 'logistics', ['banking'], $user);
        $user->assignRole('Owner');

        // Two channels start with cash on hand so repayments have something to draw down.
        PaymentMethod::create(['company_id' => $company->id, 'key' => 'cash', 'label' => 'Cash', 'opening_balance' => 30000, 'is_active' => true]);
        PaymentMethod::create(['company_id' => $company->id, 'key' => 'bank', 'label' => 'Bank', 'opening_balance' => 30000, 'is_active' => true]);

        Sanctum::actingAs($user);
        $base = "/api/companies/{$company->id}/liabilities";
        $balance = app(PaymentBalanceService::class);

        // A payable of 20,000 (no borrow cash-in — just money owed).
        $id = $this->postJson($base, [
            'type' => 'payable', 'counterparty' => 'Supplier X',
            'amount' => 20000, 'date' => '2026-07-10',
        ])->assertStatus(201)->json('id');

        // Pay 5,000 from cash — stays outstanding.
        $this->postJson("{$base}/{$id}/repay", [
            'paid_amount' => 5000, 'paid_date' => '2026-07-12', 'paid_payment_method' => 'cash',
        ])->assertOk()->assertJsonPath('status', 'outstanding')->assertJsonPath('paid_amount', '5000.00');

        // Overpaying the remaining 15,000 is rejected.
        $this->postJson("{$base}/{$id}/repay", [
            'paid_amount' => 15001, 'paid_date' => '2026-07-13', 'paid_payment_method' => 'bank',
        ])->assertStatus(422);

        // Pay the remaining 15,000 from bank — now fully paid.
        $this->postJson("{$base}/{$id}/repay", [
            'paid_amount' => 15000, 'paid_date' => '2026-07-15', 'paid_payment_method' => 'bank',
        ])->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('paid_amount', '20000.00');

        // Each channel was debited its own share, not the whole 20,000.
        $this->assertEqualsWithDelta(25000, $balance->balanceFor($company->id, 'cash'), 0.01); // 30000 - 5000
        $this->assertEqualsWithDelta(15000, $balance->balanceFor($company->id, 'bank'), 0.01); // 30000 - 15000

        // No further payment allowed on a settled entry.
        $this->postJson("{$base}/{$id}/repay", [
            'paid_amount' => 100, 'paid_date' => '2026-07-16', 'paid_payment_method' => 'cash',
        ])->assertStatus(422);
    }

    public function test_deleting_a_loan_undoes_its_balance_and_ledger(): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'Admin', 'email' => 'loan-delete@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'Delete Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);

        app()->instance('currentCompany', $company);
        setPermissionsTeamId($company->id);
        app(CompanyProvisioningService::class)->provision($company, 'logistics', ['banking'], $user);
        $user->assignRole('Owner');

        PaymentMethod::create([
            'company_id' => $company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 500, 'is_active' => true,
        ]);

        Sanctum::actingAs($user);
        $base = "/api/companies/{$company->id}/liabilities";
        $balance = app(PaymentBalanceService::class);

        $id = $this->postJson($base, [
            'type' => 'loan_borrowed', 'counterparty' => 'Example Bank',
            'payment_method' => 'cash', 'amount' => 1000, 'date' => '2026-07-15',
        ])->assertStatus(201)->json('id');
        $this->postJson("{$base}/{$id}/repay", [
            'paid_amount' => 300, 'paid_date' => '2026-07-20', 'paid_payment_method' => 'cash',
        ])->assertOk();
        $this->assertEqualsWithDelta(1200, $balance->balanceFor($company->id, 'cash'), 0.01);

        $this->deleteJson("{$base}/{$id}", ['reason' => 'Entered by mistake'])->assertOk();

        $this->assertNull(LiabilityEntry::find($id));
        $this->assertEqualsWithDelta(500, $balance->balanceFor($company->id, 'cash'), 0.01);

        // The ledger keeps the history, and nets to nothing owed.
        $loanAcct = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)->where('name_en', 'Loans Payable')->firstOrFail();
        $this->assertEqualsWithDelta(1300, (float) $loanAcct->lines()->sum('credit'), 0.01);
        $this->assertEqualsWithDelta(1300, (float) $loanAcct->lines()->sum('debit'), 0.01);

        // What went, and why, is on the Deleted Entries page.
        $this->assertDatabaseHas('entry_logs', [
            'company_id' => $company->id, 'module' => 'liability_entries',
            'entry_id' => $id, 'action' => 'deleted', 'notes' => 'Entered by mistake',
        ]);
    }
}
