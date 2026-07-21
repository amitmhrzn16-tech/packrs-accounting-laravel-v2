<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\PermissionCatalog;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CompanyCreationAndModulesTest extends TestCase
{
    use RefreshDatabase;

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
    }

    private function createCompanyPayload(array $overrides = []): array
    {
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        return array_merge([
            'name' => 'Packrs Courier',
            'base_currency_id' => $npr->id,
            'fiscal_year_start_month' => 4,
            'template' => 'logistics',
            'modules' => ['banking', 'payroll', 'ar'],
        ], $overrides);
    }

    public function test_create_company_provisions_chart_of_accounts_and_modules(): void
    {
        $this->actingAs($this->user);

        $response = $this->postJson('/api/companies', $this->createCompanyPayload());

        $response->assertCreated();
        $companyId = $response->json('id');
        $this->assertNotNull($companyId);

        $this->assertGreaterThan(20, Account::withoutGlobalScope('company')->where('company_id', $companyId)->count());
        $this->assertTrue(CompanyModule::where('company_id', $companyId)->where('module_key', 'banking')->where('enabled', true)->exists());
        $this->assertTrue(CompanyModule::where('company_id', $companyId)->where('module_key', 'ar')->where('enabled', true)->exists());
        $this->assertTrue(CompanyModule::where('company_id', $companyId)->where('module_key', 'ap')->where('enabled', false)->exists());

        // Owner role granted for this company.
        setPermissionsTeamId($companyId);
        $this->assertTrue($this->user->fresh()->hasRole('Owner'));
    }

    public function test_create_company_with_opening_balances_posts_balanced_journal_entry(): void
    {
        $this->actingAs($this->user);

        $resp = $this->postJson('/api/companies', $this->createCompanyPayload([
            'name' => 'Packrs with Openings',
            'opening_balance_date' => '2026-03-31',
            'opening_balances' => [
                ['account_code' => '1110', 'amount' => '50000'],   // Cash
                ['account_code' => '1120', 'amount' => '200000'],  // Bank
                ['account_code' => '2110', 'amount' => '75000'],   // AP balance (liability)
            ],
        ]));

        $resp->assertCreated();
        $companyId = $resp->json('id');

        $openingJe = JournalEntry::withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('source_type', 'OpeningBalance')
            ->with('lines')
            ->first();

        $this->assertNotNull($openingJe, 'Opening balance JE should be created');
        $this->assertTrue($openingJe->isBalanced());

        // Assets (cash + bank) = 250,000. AP = 75,000. Net delta to equity = 175,000.
        $totalDebit = (string) $openingJe->lines->sum('debit_base');
        $totalCredit = (string) $openingJe->lines->sum('credit_base');
        $this->assertEquals($totalDebit, $totalCredit, 'JE totals must match');
    }

    public function test_module_toggle_flips_enabled_state(): void
    {
        $this->actingAs($this->user);

        $resp = $this->postJson('/api/companies', $this->createCompanyPayload());
        $companyId = $resp->json('id');

        setPermissionsTeamId($companyId);
        $this->user->fresh()->assignRole('Owner');

        $toggle = $this->putJson("/api/companies/{$companyId}/modules/fixed_assets", ['enabled' => true]);
        $toggle->assertOk();

        $this->assertTrue(CompanyModule::where('company_id', $companyId)->where('module_key', 'fixed_assets')->where('enabled', true)->exists());

        $toggleOff = $this->putJson("/api/companies/{$companyId}/modules/fixed_assets", ['enabled' => false]);
        $toggleOff->assertOk();
        $this->assertTrue(CompanyModule::where('company_id', $companyId)->where('module_key', 'fixed_assets')->where('enabled', false)->exists());
    }

    public function test_cannot_disable_core_module(): void
    {
        $this->actingAs($this->user);

        $resp = $this->postJson('/api/companies', $this->createCompanyPayload());
        $companyId = $resp->json('id');

        setPermissionsTeamId($companyId);
        $this->user->fresh()->assignRole('Owner');

        $this->putJson("/api/companies/{$companyId}/modules/gl", ['enabled' => false])
            ->assertStatus(422)
            ->assertJsonPath('error', "Core module 'gl' cannot be disabled.");
    }

    public function test_disabling_a_module_blocks_its_endpoints(): void
    {
        $this->actingAs($this->user);

        // Create with payroll enabled.
        $resp = $this->postJson('/api/companies', $this->createCompanyPayload());
        $companyId = $resp->json('id');

        setPermissionsTeamId($companyId);
        $this->user->fresh()->assignRole('Owner');

        // While payroll enabled, /staff should be accessible (200/paginated empty).
        $this->getJson("/api/companies/{$companyId}/staff")->assertOk();

        // Disable payroll.
        $this->putJson("/api/companies/{$companyId}/modules/payroll", ['enabled' => false])
            ->assertOk();

        // Now /staff should 404.
        $this->getJson("/api/companies/{$companyId}/staff")
            ->assertStatus(404);
    }

    public function test_personal_template_provisions_income_accounts_and_default_categories(): void
    {
        $this->actingAs($this->user);

        // No explicit modules -> personal profile should default to banking only.
        $resp = $this->postJson('/api/companies', $this->createCompanyPayload([
            'name' => 'My Household',
            'template' => 'personal',
            'modules' => null,
        ]));

        $resp->assertCreated();
        $companyId = $resp->json('id');

        // Personal income accounts exist in the CoA (from the personal template).
        $accounts = Account::withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->pluck('name_en', 'code');
        $this->assertSame('Salary Income', $accounts['4100'] ?? null);
        $this->assertSame('Freelance & Side Income', $accounts['4110'] ?? null);

        // Default personal categories were seeded (income + expense).
        $incomeCats = \App\Models\Category::where('company_id', $companyId)->where('type', 'income')->pluck('name');
        $expenseCats = \App\Models\Category::where('company_id', $companyId)->where('type', 'expense')->pluck('name');
        $this->assertContains('Salary & Wages', $incomeCats->all());
        $this->assertContains('Food & Dining', $expenseCats->all());
        $this->assertGreaterThanOrEqual(6, $incomeCats->count());
        $this->assertGreaterThanOrEqual(10, $expenseCats->count());

        // Banking on (reconciliation), payroll off — the personal default set.
        $this->assertTrue(CompanyModule::where('company_id', $companyId)->where('module_key', 'banking')->where('enabled', true)->exists());
        $this->assertTrue(CompanyModule::where('company_id', $companyId)->where('module_key', 'payroll')->where('enabled', false)->exists());
    }

    public function test_personal_template_listed_in_coa_templates_endpoint(): void
    {
        $this->actingAs($this->user);

        $resp = $this->getJson('/api/coa-templates');
        $resp->assertOk();

        $keys = collect($resp->json())->pluck('key')->all();
        $this->assertContains('personal', $keys);
    }

    public function test_invalid_template_rejected(): void
    {
        $this->actingAs($this->user);

        $this->postJson('/api/companies', $this->createCompanyPayload(['template' => 'nope']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('template');
    }

    public function test_invalid_module_rejected(): void
    {
        $this->actingAs($this->user);

        $this->postJson('/api/companies', $this->createCompanyPayload(['modules' => ['ar', 'banking', 'not-a-real-module']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('modules.2');
    }
}
