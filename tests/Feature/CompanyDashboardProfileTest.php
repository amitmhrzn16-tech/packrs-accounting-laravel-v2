<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Support\CompanyProfile;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The dashboard adapts to what kind of business the company is, and reads its
 * figures from whichever ledger that company actually uses.
 */
class CompanyDashboardProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'dash@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        Sanctum::actingAs($this->admin);
    }

    private function company(string $profile): Company
    {
        $company = Company::create([
            'name' => "Test {$profile}",
            'profile' => $profile,
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $company->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );

        app()->instance('currentCompany', $company);
        setPermissionsTeamId($company->id);

        return $company;
    }

    private function dashboard(Company $company)
    {
        return $this->getJson("/api/companies/{$company->id}/dashboard");
    }

    private function enable(Company $company, string $module): void
    {
        CompanyModule::updateOrCreate(
            ['company_id' => $company->id, 'module_key' => $module],
            ['enabled' => true],
        );
    }

    public function test_a_courier_keeps_its_existing_sections(): void
    {
        $company = $this->company('logistics');

        $res = $this->dashboard($company)->assertOk();

        $this->assertTrue($res->json('is_courier'));
        $sections = $res->json('sections');

        // The courier view is the one running in production; these are the
        // panels it has always had.
        $this->assertContains('cod_flow', $sections);
        $this->assertContains('riders', $sections);
        $this->assertContains('daily_cash', $sections);
        $this->assertContains('dms_packages', $sections);

        // And none of the trading panels that would mean nothing to it.
        $this->assertNotContains('inventory', $sections);
        $this->assertNotContains('top_items', $sections);
    }

    public function test_a_clothing_shop_gets_trading_sections_not_courier_ones(): void
    {
        $company = $this->company('clothing');
        // Inventory is an accounting module: opt-in, so it has to be switched
        // on before its sections can appear.
        $this->enable($company, 'inventory');

        $sections = $this->dashboard($company)->assertOk()->json('sections');

        $this->assertContains('inventory', $sections);
        $this->assertContains('top_items', $sections);
        $this->assertContains('profit_loss', $sections);

        // A clothing shop has no riders to reconcile and no COD to cash out.
        $this->assertNotContains('cod_flow', $sections);
        $this->assertNotContains('dms_packages', $sections);
        $this->assertNotContains('riders', $sections);
    }

    public function test_personal_finances_get_a_minimal_layout(): void
    {
        $company = $this->company('personal');

        $sections = $this->dashboard($company)->assertOk()->json('sections');

        $this->assertContains('cash_summary', $sections);
        $this->assertContains('expense_categories', $sections);

        // No customers, no stock, no staff — a personal ledger has none of it.
        foreach (['receivables', 'payables', 'inventory', 'top_customers', 'payroll'] as $absent) {
            $this->assertNotContains($absent, $sections);
        }
    }

    public function test_a_disabled_module_removes_its_section(): void
    {
        $company = $this->company('retail');
        $this->enable($company, 'inventory');

        $this->assertContains('inventory', $this->dashboard($company)->json('sections'));

        CompanyModule::updateOrCreate(
            ['company_id' => $company->id, 'module_key' => 'inventory'],
            ['enabled' => false],
        );

        $sections = $this->dashboard($company)->assertOk()->json('sections');

        // Profile asks for it, the company switched it off — off wins.
        $this->assertNotContains('inventory', $sections);
        $this->assertNotContains('top_items', $sections);
        $this->assertContains('profit_loss', $sections);
    }

    public function test_figures_fall_back_to_transactions_when_there_is_no_journal(): void
    {
        $company = $this->company('personal');

        $category = Category::create([
            'company_id' => $company->id, 'name' => 'Groceries', 'type' => 'expense',
        ]);

        Transaction::create([
            'company_id' => $company->id, 'type' => 'income', 'amount' => 5000,
            'date' => now()->toDateString(), 'created_by_id' => $this->admin->id,
        ]);
        Transaction::create([
            'company_id' => $company->id, 'type' => 'expense', 'amount' => 1200,
            'category_id' => $category->id,
            'date' => now()->toDateString(), 'created_by_id' => $this->admin->id,
        ]);

        $res = $this->dashboard($company)->assertOk();

        // No journal postings exist, so the legacy ledger answers — and says so.
        $this->assertSame('transactions', $res->json('ledger'));
        $this->assertSame('transactions', $res->json('financials.profit_loss.source'));
        $this->assertSame(5000.0, (float) $res->json('financials.profit_loss.revenue'));
        $this->assertSame(1200.0, (float) $res->json('financials.profit_loss.expenses'));
        $this->assertSame(3800.0, (float) $res->json('financials.profit_loss.net'));

        $this->assertSame('Groceries', $res->json('financials.expense_categories.items.0.label'));
    }

    public function test_the_balance_sheet_is_withheld_rather_than_zeroed_without_a_journal(): void
    {
        $company = $this->company('retail');

        $res = $this->dashboard($company)->assertOk();

        // A fabricated zero would read as "this company owns nothing", which is
        // a different claim from "this ledger can't answer that".
        $this->assertFalse($res->json('financials.balance_sheet.available'));
        $this->assertNotNull($res->json('financials.balance_sheet.reason'));
    }

    public function test_an_unknown_profile_falls_back_to_the_generic_layout(): void
    {
        $company = $this->company('blank');
        $company->forceFill(['profile' => 'something-we-removed'])->save();

        $sections = $this->dashboard($company)->assertOk()->json('sections');

        $this->assertSame(
            CompanyProfile::resolve('blank', CompanyProfile::moduleState($company->id)),
            $sections,
        );
    }

    public function test_the_profile_can_be_corrected_after_creation(): void
    {
        $company = $this->company('blank');

        $this->enable($company, 'inventory');

        $this->putJson("/api/companies/{$company->id}", ['profile' => 'clothing'])->assertOk();

        $this->assertSame('clothing', $company->fresh()->profile);
        $this->assertContains('inventory', $this->dashboard($company)->json('sections'));
    }

    /**
     * Reads the real seeded chart of accounts and a real posted entry, because
     * the control-account lookup is matched on a string the templates own —
     * a mismatch there returns a silent zero rather than an error.
     */
    public function test_receivables_and_payables_come_from_the_control_accounts(): void
    {
        $company = $this->company('service');
        $this->enable($company, 'ar');
        $this->enable($company, 'ap');

        app(CompanyProvisioningService::class)
            ->provision($company, 'service', ['ar', 'ap'], $this->admin);

        $ar = Account::where('company_id', $company->id)
            ->where('control_type', 'ar')->firstOrFail();
        $ap = Account::where('company_id', $company->id)
            ->where('control_type', 'ap')->firstOrFail();

        // Provisioning created the fiscal year and its periods; an entry has to
        // land inside one.
        $period = FiscalPeriod::whereHas(
            'fiscalYear',
            fn ($q) => $q->where('company_id', $company->id),
        )->orderBy('start_date')->firstOrFail();

        $entry = JournalEntry::create([
            'company_id' => $company->id,
            'entry_no' => 'JE-TEST-1',
            'fiscal_period_id' => $period->id,
            'currency_id' => $company->base_currency_id,
            'entry_date' => now()->toDateString(),
            'is_posted' => true,
            'is_reversed' => false,
            'created_by' => $this->admin->id,
        ]);

        // Customer owes us 3,000; we owe a supplier 1,250.
        JournalLine::create([
            'journal_entry_id' => $entry->id, 'line_no' => 1,
            'account_id' => $ar->id, 'debit' => 3000, 'credit' => 0,
        ]);
        JournalLine::create([
            'journal_entry_id' => $entry->id, 'line_no' => 2,
            'account_id' => $ap->id, 'debit' => 0, 'credit' => 1250,
        ]);

        $res = $this->dashboard($company)->assertOk();

        $this->assertSame('journal', $res->json('ledger'));
        // How far the ledger is posted, so half a year is not read as a whole.
        $this->assertSame(now()->toDateString(), $res->json('posted_to'));
        $this->assertTrue($res->json('financials.receivables.available'));
        $this->assertSame(3000.0, (float) $res->json('financials.receivables.balance'));
        // Payable is a credit balance; it reads positive as "we owe this much".
        $this->assertSame(1250.0, (float) $res->json('financials.payables.balance'));
    }

    public function test_a_company_you_cannot_access_is_refused(): void
    {
        $company = $this->company('retail');

        $outsider = User::create([
            'name' => 'Outsider', 'email' => 'out@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        Sanctum::actingAs($outsider);

        $this->getJson("/api/companies/{$company->id}/dashboard")->assertForbidden();
    }
}
