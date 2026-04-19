<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Category;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\BackfillService;
use App\Services\Accounting\BankReconciliationService;
use App\Services\Accounting\BankStatementImporter;
use App\Services\Accounting\CompanyProvisioningService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BankReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Tester', 'email' => 'tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Bank Recon',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'ar'], $this->user,
        );
        $this->user->assignRole('Owner');

        $this->bank = BankAccount::create([
            'company_id' => $this->company->id,
            'account_name' => 'Main Checking',
            'account_number' => '1234567890',
            'bank_name' => 'NIC Asia Bank',
            'account_type' => 'checking',
            'opening_balance' => '0',
        ]);
    }

    public function test_statement_import_creates_bank_transactions(): void
    {
        $batch = app(BankStatementImporter::class)->import(
            $this->company, $this->bank,
            [
                ['date' => '2026-06-01', 'description' => 'Deposit', 'debit' => '0', 'credit' => '1000', 'balance' => '1000'],
                ['date' => '2026-06-02', 'description' => 'Withdrawal', 'debit' => '200', 'credit' => '0', 'balance' => '800'],
            ],
            $this->user,
        );

        $this->assertEquals(2, $batch->row_count);
        $this->assertEquals(2, \App\Models\BankTransaction::where('import_batch_id', $batch->id)->count());
    }

    public function test_book_balance_reflects_ledger(): void
    {
        // Make the BankAccount appear in CoA by backfilling a transaction that uses it.
        $incomeCat = Category::create(['company_id' => $this->company->id, 'name' => 'Sales', 'type' => 'income']);

        Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'income',
            'amount' => '1500.00',
            'category_id' => $incomeCat->id,
            'particulars' => 'Cash sale',
            'date' => '2026-06-01',
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bank->id,
            'created_by_id' => $this->user->id,
            'status' => 'approved',
        ]);

        app(BackfillService::class)->backfillTransactions($this->company, $this->user);

        $book = app(BankReconciliationService::class)
            ->bookBalance($this->company, $this->bank, CarbonImmutable::create(2026, 6, 30));

        $this->assertEquals('1500.00', (string) $book);
    }

    public function test_reconciliation_cannot_close_with_nonzero_difference(): void
    {
        $recon = app(BankReconciliationService::class)->createReconciliation(
            $this->company, $this->bank,
            CarbonImmutable::create(2026, 6, 30),
            statementBalance: '1000',
        );

        $this->assertEquals('pending', $recon->status);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('difference');

        app(BankReconciliationService::class)->complete($recon, $this->user);
    }

    public function test_reconciliation_closes_when_zero_difference(): void
    {
        $recon = app(BankReconciliationService::class)->createReconciliation(
            $this->company, $this->bank,
            CarbonImmutable::create(2026, 6, 30),
            statementBalance: '0',
        );

        $closed = app(BankReconciliationService::class)->complete($recon, $this->user);
        $this->assertEquals('completed', $closed->status);
        $this->assertNotNull($closed->completed_at);
    }
}
