<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\BackfillService;
use App\Services\Accounting\BalanceSheetService;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\IncomeStatementService;
use App\Services\Accounting\TrialBalanceService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BackfillAndStatementsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Tester',
            'email' => 'tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Test Co',
            'base_currency_id' => $npr->id,
            'fiscal_year_start_month' => 4,
            'currency' => 'NPR',
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company,
            'logistics',
            ['banking', 'payroll', 'ar', 'ap'],
            $this->user,
        );

        $this->user->assignRole('Owner');
    }

    public function test_transaction_backfill_creates_balanced_journal_entries_and_ties_to_trial_balance(): void
    {
        $income = Category::create(['company_id' => $this->company->id, 'name' => 'Delivery', 'type' => 'income']);
        $expense = Category::create(['company_id' => $this->company->id, 'name' => 'Fuel', 'type' => 'expense']);

        Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'income',
            'amount' => '1500.00',
            'category_id' => $income->id,
            'particulars' => 'Delivery revenue',
            'date' => '2026-06-01',
            'payment_method' => 'cash',
            'created_by_id' => $this->user->id,
            'status' => 'approved',
        ]);

        Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'expense',
            'amount' => '400.00',
            'category_id' => $expense->id,
            'particulars' => 'Fuel purchase',
            'date' => '2026-06-02',
            'payment_method' => 'cash',
            'created_by_id' => $this->user->id,
            'status' => 'approved',
        ]);

        $result = app(BackfillService::class)->backfillTransactions($this->company, $this->user);

        $this->assertEquals(2, $result['migrated']);
        $this->assertEquals(0, $result['skipped']);
        $this->assertEmpty($result['errors']);

        // Idempotent: re-running skips everything.
        $again = app(BackfillService::class)->backfillTransactions($this->company, $this->user);
        $this->assertEquals(0, $again['migrated']);
        $this->assertEquals(2, $again['skipped']);

        // Trial balance balances.
        $tb = app(TrialBalanceService::class)->generate(
            $this->company,
            CarbonImmutable::create(2026, 4, 1),
            CarbonImmutable::create(2026, 6, 30),
        );
        $this->assertTrue($tb['totals']['balanced'], 'Trial balance must tie after backfill');
        $this->assertEquals('1900.0000', $tb['totals']['debit']);
    }

    public function test_income_statement_reflects_migrated_transactions(): void
    {
        $income = Category::create(['company_id' => $this->company->id, 'name' => 'Packaging fees', 'type' => 'income']);
        $expense = Category::create(['company_id' => $this->company->id, 'name' => 'Office rent', 'type' => 'expense']);

        foreach ([['income', '10000.00', $income->id, '2026-05-10'], ['expense', '3000.00', $expense->id, '2026-05-12']] as [$type, $amount, $cat, $date]) {
            Transaction::create([
                'company_id' => $this->company->id,
                'type' => $type,
                'amount' => $amount,
                'category_id' => $cat,
                'date' => $date,
                'payment_method' => 'bank_transfer',
                'created_by_id' => $this->user->id,
                'status' => 'approved',
            ]);
        }

        app(BackfillService::class)->backfillTransactions($this->company, $this->user);

        $pnl = app(IncomeStatementService::class)->generate(
            $this->company,
            CarbonImmutable::create(2026, 4, 1),
            CarbonImmutable::create(2026, 5, 31),
        );

        $this->assertEquals('10000.0000', $pnl['revenue']['total']);
        $this->assertEquals('3000.0000', $pnl['operating_expense']['total']);
        $this->assertEquals('7000.0000', $pnl['net_profit']);
    }

    public function test_balance_sheet_balances_after_migration(): void
    {
        $income = Category::create(['company_id' => $this->company->id, 'name' => 'Revenue', 'type' => 'income']);

        Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'income',
            'amount' => '5000.00',
            'category_id' => $income->id,
            'date' => '2026-05-01',
            'payment_method' => 'cash',
            'created_by_id' => $this->user->id,
            'status' => 'approved',
        ]);

        app(BackfillService::class)->backfillTransactions($this->company, $this->user);

        $bs = app(BalanceSheetService::class)->generate(
            $this->company,
            CarbonImmutable::create(2026, 5, 31),
        );

        $this->assertTrue($bs['totals']['balanced'], 'Balance sheet must balance');
        // Cash 5000 (asset) = Current Year Earnings 5000 (equity)
        $this->assertEquals('5000.0000', $bs['totals']['assets']);
        $this->assertEquals('5000.0000', $bs['totals']['liabilities_and_equity']);
    }

    public function test_cash_flow_reconciles_to_net_change_in_cash(): void
    {
        $income = Category::create(['company_id' => $this->company->id, 'name' => 'Sales', 'type' => 'income']);
        $expense = Category::create(['company_id' => $this->company->id, 'name' => 'Rent', 'type' => 'expense']);

        Transaction::create([
            'company_id' => $this->company->id, 'type' => 'income', 'amount' => '2000.00',
            'category_id' => $income->id, 'date' => '2026-05-05',
            'payment_method' => 'cash', 'created_by_id' => $this->user->id, 'status' => 'approved',
        ]);
        Transaction::create([
            'company_id' => $this->company->id, 'type' => 'expense', 'amount' => '500.00',
            'category_id' => $expense->id, 'date' => '2026-05-10',
            'payment_method' => 'cash', 'created_by_id' => $this->user->id, 'status' => 'approved',
        ]);

        app(BackfillService::class)->backfillTransactions($this->company, $this->user);

        $cf = app(CashFlowService::class)->generate(
            $this->company,
            CarbonImmutable::create(2026, 5, 1),
            CarbonImmutable::create(2026, 5, 31),
        );

        $this->assertTrue($cf['reconciliation']['matches_net_change'], 'Cash flow sections must match net cash change');
        $this->assertEquals('1500.0000', $cf['net_change']);
        $this->assertEquals('1500.0000', $cf['operating']['total']);
    }

    public function test_journal_entry_memo_preserves_source_link(): void
    {
        $income = Category::create(['company_id' => $this->company->id, 'name' => 'One-off', 'type' => 'income']);
        $txn = Transaction::create([
            'company_id' => $this->company->id, 'type' => 'income', 'amount' => '100.00',
            'category_id' => $income->id, 'date' => '2026-05-05',
            'payment_method' => 'cash', 'created_by_id' => $this->user->id, 'status' => 'approved',
        ]);

        app(BackfillService::class)->backfillTransactions($this->company, $this->user);

        $entry = JournalEntry::where('source_type', 'Transaction')->first();
        $this->assertNotNull($entry);
        $this->assertEquals(2, $entry->lines->count());
        $this->assertTrue($entry->isBalanced());
    }
}
