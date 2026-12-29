<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\ExpenseVoucher;
use App\Models\McpConnection;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\ProfitLossReport;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The connector tells the money as the app tells it.
 *
 * The ledger tools read journal entries, which only the nightly posting run
 * writes, so between runs they can read zero while the Profit & Loss page
 * shows the month's income. These tools read what the page reads — income and
 * expense entries, and the service charges on COD cashouts — and cut it by the
 * statuses the app itself uses, so "approved" here is the word on the screen.
 */
class McpBooksByStatusTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = User::create([
            'name' => 'Amit', 'email' => 'mcp-books@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->owner->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['staff', 'expense_vouchers'], $this->owner,
        );

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->owner->id,
            'role' => 'company_admin',
        ]);

        $modules = ['reports', 'cod_cashout', 'expense_vouchers', 'general_ledger', 'dms_sync'];
        foreach ($modules as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
            CompanyUserModule::firstOrCreate([
                'company_id' => $this->company->id,
                'user_id' => $this->owner->id,
                'module_key' => $module,
                'action' => 'view',
            ]);
        }
        CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $this->owner->id, 'module_key' => 'dms_cod_report', 'action' => 'view']);
        $this->owner->givePermissionTo(['reports.financial.view']);

        $this->token = McpConnection::issue(
            $this->company->id, $this->owner->id, "Amit's laptop",
        )['token'];
    }

    private function callTool(string $name, array $arguments): array
    {
        $result = $this->withHeaders([
            'Authorization' => 'Bearer '.$this->token,
            'Accept' => 'application/json, text/event-stream',
        ])->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ])->assertOk()->json('result');

        $this->assertFalse($result['isError'] ?? true, json_encode($result));

        return json_decode($result['content'][0]['text'], true);
    }

    private function txn(string $type, float $amount, string $status, string $source = 'manual'): Transaction
    {
        return Transaction::create([
            'company_id' => $this->company->id,
            'type' => $type,
            'amount' => $amount,
            'date' => '2026-11-10',
            'particulars' => "{$type} {$status}",
            'payment_method' => 'cash',
            'status' => $status,
            'source' => $source,
            'created_by_id' => $this->owner->id,
        ]);
    }

    private function cashout(string $status, float $commission, float $banking = 0): CodCashout
    {
        return CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => 'Girliyapa',
            'date' => '2026-11-12',
            'collection_amount' => 10_000,
            'cashout_amount' => 0,
            'commission' => $commission,
            'banking_charges' => $banking,
            'payment_method' => 'bank',
            'status' => $status,
            'created_by' => $this->owner->id,
        ]);
    }

    private function voucher(string $no, float $amount, string $status, string $verification, ?string $txnId = null): ExpenseVoucher
    {
        return ExpenseVoucher::create([
            'company_id' => $this->company->id,
            'voucher_no' => $no,
            'date' => '2026-11-15',
            'amount' => $amount,
            'status' => $status,
            'verification_status' => $verification,
            'transaction_id' => $txnId,
            'created_by_id' => $this->owner->id,
        ]);
    }

    private const RANGE = ['from' => '2026-11-01', 'to' => '2026-11-30'];

    public function test_the_new_tools_are_offered(): void
    {
        $names = array_column($this->withHeaders([
            'Authorization' => 'Bearer '.$this->token,
            'Accept' => 'application/json, text/event-stream',
        ])->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertOk()->json('result.tools'), 'name');

        foreach (['profit_and_loss', 'cod_cashouts', 'expense_vouchers'] as $tool) {
            $this->assertContains($tool, $names);
        }
    }

    /**
     * Income with nothing posted yet: the ledger reads zero, the records do not.
     */
    public function test_profit_and_loss_counts_cod_service_charges_before_anything_is_posted(): void
    {
        $this->txn('income', 1_000, 'approved');
        $this->txn('income', 400, 'pending');
        $this->txn('expense', 300, 'approved');
        $this->txn('expense', 200, 'pending');
        $this->cashout('completed', 500, 50);
        $this->cashout('pending', 250);
        $this->cashout('cancelled', 999);

        $out = $this->callTool('profit_and_loss', self::RANGE);

        $page = $out['as_on_the_profit_and_loss_page'];
        // 1,000 + 400 entered income, plus 550 + 250 in charges; the
        // cancelled cashout's charges are not income.
        $this->assertEqualsWithDelta(1_400, $page['income']['transactions'], 0.01);
        $this->assertEqualsWithDelta(800, $page['income']['cod_charges'], 0.01);
        $this->assertEqualsWithDelta(2_200, $page['income']['total'], 0.01);

        // Exactly what the page's own class says.
        $this->assertEquals(
            app(ProfitLossReport::class)->summary($this->company->id, '2026-11-01', '2026-11-30'),
            $page,
        );

        $status = $out['by_status'];
        $this->assertEqualsWithDelta(1_000, $status['approved_only']['income_transactions'], 0.01);
        $this->assertEqualsWithDelta(550, $status['approved_only']['cod_charges_completed'], 0.01);
        $this->assertEqualsWithDelta(300, $status['approved_only']['expense_transactions'], 0.01);
        $this->assertEqualsWithDelta(400, $status['awaiting']['income_transactions_pending'], 0.01);
        $this->assertEqualsWithDelta(250, $status['awaiting']['cod_charges_on_pending_cashouts'], 0.01);
        $this->assertEqualsWithDelta(200, $status['awaiting']['expense_transactions_pending'], 0.01);

        // The ledger has nothing, and says what is waiting to go in.
        $this->assertEqualsWithDelta(0, (float) $out['ledger']['revenue'], 0.01);
        $this->assertSame(2, $out['not_yet_in_ledger']['income_transactions']['count']);
        $this->assertSame(1, $out['not_yet_in_ledger']['completed_cod_cashouts']['count']);
    }

    /** The income statement says why it may read low. */
    public function test_the_income_statement_reports_what_is_not_yet_in_the_ledger(): void
    {
        $this->txn('income', 1_000, 'approved');
        $this->txn('income', 50, 'rejected');

        $out = $this->callTool('income_statement', self::RANGE);

        $this->assertArrayHasKey('not_yet_in_ledger', $out);
        $this->assertSame(1, $out['not_yet_in_ledger']['income_transactions']['count']);
        $this->assertEqualsWithDelta(1_000, $out['not_yet_in_ledger']['income_transactions']['amount'], 0.01);
    }

    public function test_cod_cashouts_split_by_status(): void
    {
        $this->cashout('completed', 500, 50);
        $this->cashout('pending', 250);
        $this->cashout('cancelled', 999);

        $out = $this->callTool('cod_cashouts', self::RANGE);

        $this->assertSame(['pending', 'completed', 'cancelled'], $out['statuses']);
        $this->assertSame(1, $out['by_status']['completed']['count']);
        $this->assertEqualsWithDelta(550, $out['by_status']['completed']['service_charges'], 0.01);
        $this->assertEqualsWithDelta(50, $out['by_status']['completed']['charges_breakdown']['banking_charges'], 0.01);
        $this->assertEqualsWithDelta(250, $out['by_status']['pending']['service_charges'], 0.01);
        $this->assertSame(1, $out['by_status']['cancelled']['count']);
        $this->assertSame('Girliyapa', $out['by_vendor'][0]['vendor']);
    }

    /** The stages use the app's own words, and the totals are not capped. */
    public function test_expense_vouchers_by_stage(): void
    {
        $posted = $this->txn('expense', 700, 'pending', 'expense_voucher');

        $this->voucher('EV-1', 100, 'pending', 'pending');
        $this->voucher('EV-2', 200, 'pending', 'verified');
        $this->voucher('EV-3', 300, 'pending', 'failed');
        $this->voucher('EV-4', 700, 'approved', 'verified', $posted->id);
        $this->voucher('EV-5', 50, 'rejected', 'verified');

        $out = $this->callTool('expense_vouchers', self::RANGE);
        $stages = $out['summary']['stages'];

        $this->assertSame(['pending', 'approved', 'rejected'], $out['summary']['statuses']);
        $this->assertSame(['pending', 'verified', 'failed'], $out['summary']['verification_statuses']);
        $this->assertEqualsWithDelta(100, $stages['pending_awaiting_verification']['amount'], 0.01);
        $this->assertEqualsWithDelta(200, $stages['pending_verified_awaiting_approval']['amount'], 0.01);
        $this->assertEqualsWithDelta(300, $stages['pending_verification_failed']['amount'], 0.01);
        $this->assertEqualsWithDelta(700, $stages['approved']['amount'], 0.01);
        $this->assertEqualsWithDelta(50, $stages['rejected']['amount'], 0.01);
        $this->assertSame(5, $out['summary']['all']['count']);

        // The approved voucher's expense is still pending in Transactions.
        $this->assertSame(1, $out['summary']['approved_by_transaction_status']['pending']['count']);
        $this->assertSame(0, $out['summary']['approved_by_transaction_status']['approved']['count']);

        $verified = $this->callTool('expense_vouchers', self::RANGE + ['verification_status' => 'verified']);
        $this->assertSame(3, $verified['matching']);
    }

    /** More than one page of vouchers: the totals see all, offset pages the list. */
    public function test_pending_vouchers_page_past_the_cap(): void
    {
        for ($i = 1; $i <= 205; $i++) {
            $this->voucher(sprintf('EV-%03d', $i), 10, 'pending', $i <= 5 ? 'verified' : 'pending');
        }

        $first = $this->callTool('pending_expense_vouchers', self::RANGE);
        $this->assertSame(205, $first['pending_count']);
        $this->assertEqualsWithDelta(2_050, $first['pending_amount'], 0.01);
        $this->assertSame(200, $first['showing']);
        $this->assertTrue($first['truncated']);
        $this->assertSame(200, $first['next_offset']);
        $this->assertSame(5, $first['by_verification']['verified']['count']);
        $this->assertSame(200, $first['by_verification']['pending']['count']);

        $second = $this->callTool('pending_expense_vouchers', self::RANGE + ['offset' => 200]);
        $this->assertSame(5, $second['showing']);
        $this->assertFalse($second['truncated']);
        $this->assertNull($second['next_offset']);
    }

    /** An empty COD report says where it comes from. */
    public function test_an_empty_cod_report_says_how_it_is_filled(): void
    {
        $out = $this->callTool('cod_report', self::RANGE);

        $this->assertNull($out['synced_at']);
        $this->assertStringContainsString('cod_cashouts', $out['note']);
    }
}
