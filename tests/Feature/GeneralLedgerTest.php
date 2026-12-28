<?php

namespace Tests\Feature;

use App\Exceptions\Accounting\PostingException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\DashboardFigures;
use App\Services\Accounting\FiscalPeriodService;
use App\Services\Accounting\IncomeStatementService;
use App\Services\Accounting\JournalLineDraft;
use App\Services\Accounting\LedgerReportService;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\TrialBalanceService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class GeneralLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private Account $cash;

    private Account $salesRevenue;

    private Account $salaryExpense;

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

        $npr = Currency::where('code', 'NPR')->first();

        $this->company = Company::create([
            'name' => 'Packrs Test Co',
            'base_currency_id' => $npr->id,
            'fiscal_year_start_month' => 4,
            'currency' => 'NPR',
            'is_vat_registered' => true,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        /** @var CompanyProvisioningService $provisioner */
        $provisioner = app(CompanyProvisioningService::class);
        $provisioner->provision(
            company: $this->company,
            templateKey: 'service',
            enabledModules: ['banking', 'payroll', 'ar', 'ap'],
            by: $this->user,
        );

        $this->user->assignRole('Owner');

        $this->cash = Account::where('code', '1110')->firstOrFail();
        $this->salesRevenue = Account::where('code', '4100')->firstOrFail();
        $this->salaryExpense = Account::where('code', '6100')->firstOrFail();
    }

    public function test_company_is_provisioned_with_chart_of_accounts(): void
    {
        $count = Account::query()->count();
        $this->assertGreaterThan(20, $count);
        $this->assertDatabaseHas('accounts', ['code' => '1110', 'company_id' => $this->company->id, 'is_system' => true]);
        $this->assertDatabaseHas('accounts', ['code' => '2120', 'control_type' => 'vat_output']);

        // Tree: sub-accounts should have parent set by code prefix.
        $current = Account::where('code', '1100')->firstOrFail();
        $cashParent = Account::where('code', '1110')->firstOrFail()->parent_id;
        $this->assertEquals($current->id, $cashParent);
    }

    public function test_posting_rejects_unbalanced_entry(): void
    {
        $this->expectException(PostingException::class);
        $this->expectExceptionMessage('not balanced');

        app(PostingService::class)->post(
            company: $this->company,
            entryDate: CarbonImmutable::now(),
            currencyId: $this->company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $this->cash->id, debit: '100'),
                new JournalLineDraft(accountId: $this->salesRevenue->id, credit: '90'),
            ],
            createdBy: $this->user,
        );
    }

    public function test_posting_rejects_line_with_both_debit_and_credit(): void
    {
        $this->expectException(PostingException::class);

        app(PostingService::class)->post(
            company: $this->company,
            entryDate: CarbonImmutable::now(),
            currencyId: $this->company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $this->cash->id, debit: '100', credit: '100'),
                new JournalLineDraft(accountId: $this->salesRevenue->id, credit: '100'),
            ],
            createdBy: $this->user,
        );
    }

    public function test_posting_a_balanced_entry_creates_journal_and_lines(): void
    {
        $entry = app(PostingService::class)->post(
            company: $this->company,
            entryDate: CarbonImmutable::create(2026, 6, 1),
            currencyId: $this->company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $this->cash->id, debit: '1000'),
                new JournalLineDraft(accountId: $this->salesRevenue->id, credit: '1000'),
            ],
            memo: 'Initial sale',
            createdBy: $this->user,
        );

        $this->assertTrue($entry->is_posted);
        $this->assertNotNull($entry->posted_at);
        $this->assertEquals(2, $entry->lines->count());
        $this->assertEquals('1000.0000', (string) $entry->lines[0]->debit);
        $this->assertEquals('1000.0000', (string) $entry->lines[0]->debit_base);
        $this->assertTrue($entry->isBalanced());
    }

    public function test_posting_enforces_period_lock(): void
    {
        $fpService = app(FiscalPeriodService::class);
        $date = CarbonImmutable::create(2026, 6, 1);
        $period = $fpService->findForDate($this->company, $date);
        $fpService->lock($period, $this->user);

        $this->expectException(PostingException::class);
        $this->expectExceptionMessage('locked');

        app(PostingService::class)->post(
            company: $this->company,
            entryDate: $date,
            currencyId: $this->company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $this->cash->id, debit: '100'),
                new JournalLineDraft(accountId: $this->salesRevenue->id, credit: '100'),
            ],
            createdBy: $this->user,
        );
    }

    public function test_reversal_creates_a_balanced_reversing_entry_linked_to_original(): void
    {
        $original = app(PostingService::class)->post(
            company: $this->company,
            entryDate: CarbonImmutable::create(2026, 6, 1),
            currencyId: $this->company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $this->cash->id, debit: '500'),
                new JournalLineDraft(accountId: $this->salesRevenue->id, credit: '500'),
            ],
            createdBy: $this->user,
        );

        $reversal = app(PostingService::class)->reverse(
            $original,
            CarbonImmutable::create(2026, 6, 2),
            by: $this->user,
        );

        $original->refresh();
        $this->assertTrue($original->is_reversed);
        $this->assertEquals($reversal->id, $original->reversed_by_id);
        $this->assertEquals($original->id, $reversal->reverses_id);
        $this->assertTrue($reversal->isBalanced());

        // The cash line in reversal should be credit 500 (flipped from debit).
        $cashLine = $reversal->lines->firstWhere('account_id', $this->cash->id);
        $this->assertEquals('0.0000', (string) $cashLine->debit);
        $this->assertEquals('500.0000', (string) $cashLine->credit);

        // Re-reversing should fail.
        $this->expectException(PostingException::class);
        app(PostingService::class)->reverse($original, CarbonImmutable::create(2026, 6, 3), by: $this->user);
    }

    public function test_trial_balance_sums_to_zero_after_posted_entries(): void
    {
        $service = app(PostingService::class);

        $service->post(
            company: $this->company,
            entryDate: CarbonImmutable::create(2026, 6, 1),
            currencyId: $this->company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $this->cash->id, debit: '1000'),
                new JournalLineDraft(accountId: $this->salesRevenue->id, credit: '1000'),
            ],
            createdBy: $this->user,
        );

        $service->post(
            company: $this->company,
            entryDate: CarbonImmutable::create(2026, 6, 15),
            currencyId: $this->company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $this->salaryExpense->id, debit: '600'),
                new JournalLineDraft(accountId: $this->cash->id, credit: '600'),
            ],
            createdBy: $this->user,
        );

        $tb = app(TrialBalanceService::class)->generate(
            $this->company,
            CarbonImmutable::create(2026, 4, 1),
            CarbonImmutable::create(2026, 6, 30),
        );

        $this->assertTrue($tb['totals']['balanced'], 'Trial balance must be balanced');
        $this->assertEquals('1600.0000', $tb['totals']['debit']);
        $this->assertEquals('1600.0000', $tb['totals']['credit']);

        $cashRow = collect($tb['lines'])->firstWhere('account_id', $this->cash->id);
        $this->assertEquals('400.0000', $cashRow['balance']); // 1000 debit - 600 credit
    }

    /**
     * A sale of 1,000 stands. A sale of 500 on 1 June is reversed on 2 July.
     * June shows both, July shows the 500 going out, and together only the
     * 1,000 is left.
     */
    public function test_a_reversed_entry_and_its_reversal_cancel_out_in_every_report(): void
    {
        $service = app(PostingService::class);
        $sale = fn (string $amount) => $service->post(
            company: $this->company,
            entryDate: CarbonImmutable::create(2026, 6, 1),
            currencyId: $this->company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $this->cash->id, debit: $amount),
                new JournalLineDraft(accountId: $this->salesRevenue->id, credit: $amount),
            ],
            createdBy: $this->user,
        );
        $sale('1000');
        $service->reverse($sale('500'), CarbonImmutable::create(2026, 7, 2), by: $this->user);

        $june = [CarbonImmutable::create(2026, 6, 1), CarbonImmutable::create(2026, 6, 30)];
        $july = [CarbonImmutable::create(2026, 7, 1), CarbonImmutable::create(2026, 7, 31)];
        $both = [$june[0], $july[1]];

        foreach ([[$june, 1500], [$july, -500], [$both, 1000]] as [[$from, $to], $expected]) {
            $trial = app(TrialBalanceService::class)->generate($this->company, $from, $to);
            $this->assertTrue($trial['totals']['balanced']);
            $this->assertEqualsWithDelta(
                $expected,
                (float) collect($trial['lines'])->firstWhere('account_id', $this->cash->id)['balance'],
                0.001,
            );

            $this->assertEqualsWithDelta(
                $expected,
                (float) (string) app(IncomeStatementService::class)->netProfit($this->company, $from, $to),
                0.001,
            );

            $flow = app(CashFlowService::class)->generate($this->company, $from, $to);
            $this->assertEqualsWithDelta($expected, (float) $flow['net_change'], 0.001);

            $figures = app(DashboardFigures::class)->profitAndLoss($this->company->id, $from, $to);
            $this->assertEqualsWithDelta($expected, (float) $figures['net'], 0.001);
        }

        $ledger = app(LedgerReportService::class)->forAccount($this->company, $this->cash, ...$july);
        $this->assertEqualsWithDelta(1500, (float) $ledger['opening_balance'], 0.001);
        $this->assertEqualsWithDelta(1000, (float) $ledger['closing_balance'], 0.001);
    }

    public function test_draft_entry_does_not_enforce_period_lock(): void
    {
        $fpService = app(FiscalPeriodService::class);
        $date = CarbonImmutable::create(2026, 6, 1);
        $period = $fpService->findForDate($this->company, $date);
        $fpService->lock($period, $this->user);

        $draft = app(PostingService::class)->draft(
            company: $this->company,
            entryDate: $date,
            currencyId: $this->company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $this->cash->id, debit: '100'),
                new JournalLineDraft(accountId: $this->salesRevenue->id, credit: '100'),
            ],
            createdBy: $this->user,
        );

        $this->assertFalse($draft->is_posted);
        $this->assertNull($draft->posted_at);

        // But posting the draft into the locked period should fail.
        $this->expectException(PostingException::class);
        app(PostingService::class)->postDraft($draft, $this->user);
    }

    public function test_fx_conversion_to_base_currency_is_correct(): void
    {
        $usd = Currency::where('code', 'USD')->firstOrFail();

        $entry = app(PostingService::class)->post(
            company: $this->company,
            entryDate: CarbonImmutable::create(2026, 6, 1),
            currencyId: $usd->id,
            exchangeRate: '133.50',
            lines: [
                new JournalLineDraft(accountId: $this->cash->id, debit: '100'),
                new JournalLineDraft(accountId: $this->salesRevenue->id, credit: '100'),
            ],
            createdBy: $this->user,
        );

        // debit (entry ccy) = 100 USD -> 13350 NPR base.
        $cashLine = $entry->lines->firstWhere('account_id', $this->cash->id);
        $this->assertEquals('100.0000', (string) $cashLine->debit);
        $this->assertEquals('13350.0000', (string) $cashLine->debit_base);
    }
}
