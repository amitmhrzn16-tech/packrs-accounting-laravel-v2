<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyRole;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Approving an income or expense follows the Approve tick in Settings →
 * Permissions, on the module the entry belongs to.
 *
 * Approving in bulk always asked that. Approving one at a time asked
 * `canApprove()` instead, which reads the member's role and accepts only
 * `company_admin` or `accountant` — so the same person could verify a hundred
 * rows at once and be refused on any one of them, and somebody on a role their
 * own company defined was refused either way.
 */
class TransactionApprovalPermissionTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->super = User::create([
            'name' => 'Super Admin', 'email' => 'super@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->super->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', [], $this->super);
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $this->super->id, 'role' => 'company_admin',
        ]);
    }

    /**
     * @param  string[]  $actions  granted on $module
     */
    private function member(string $email, string $role, string $module, array $actions): User
    {
        if (! CompanyRole::where('company_id', $this->company->id)->where('key', $role)->exists()) {
            CompanyRole::create([
                'company_id' => $this->company->id, 'key' => $role,
                'label' => ucfirst(str_replace('_', ' ', $role)), 'is_system' => false,
            ]);
        }

        $user = User::create([
            'name' => $email, 'email' => $email,
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $user->id, 'role' => $role,
        ]);
        foreach ($actions as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id, 'user_id' => $user->id,
                'module_key' => $module, 'action' => $action,
            ]);
        }

        return $user;
    }

    private function txn(string $type): Transaction
    {
        $category = Category::firstOrCreate(
            ['company_id' => $this->company->id, 'name' => 'General', 'type' => $type],
            ['created_by_id' => $this->super->id],
        );

        return Transaction::create([
            'company_id' => $this->company->id,
            'type' => $type,
            'amount' => 500,
            'date' => '2026-07-01',
            'particulars' => 'test',
            'status' => 'pending',
            'category_id' => $category->id,
            'created_by_id' => $this->super->id,
        ]);
    }

    public function test_a_company_defined_role_granted_approve_can_approve_income(): void
    {
        $user = $this->member('income@example.test', 'branch_manager', 'income', ['view', 'approve']);
        $txn = $this->txn('income');

        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/{$txn->id}/approve")
            ->assertOk();

        $this->assertSame('approved', $txn->fresh()->status);
    }

    public function test_a_company_defined_role_granted_approve_can_approve_an_expense(): void
    {
        $user = $this->member('exp@example.test', 'branch_manager', 'expenses', ['view', 'approve']);
        $txn = $this->txn('expense');

        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/{$txn->id}/approve")
            ->assertOk();

        $this->assertSame('approved', $txn->fresh()->status);
    }

    /** Rejecting is the other half of the same tick. */
    public function test_the_same_grant_covers_reject(): void
    {
        $user = $this->member('rej@example.test', 'branch_manager', 'expenses', ['view', 'approve']);
        $txn = $this->txn('expense');

        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/{$txn->id}/reject", [
                'reason' => 'Missing the bill',
            ])->assertOk();

        $this->assertSame('rejected', $txn->fresh()->status);
    }

    /** No tick, no approval — even for a company_admin. */
    public function test_an_admin_without_the_grant_is_refused(): void
    {
        $user = $this->member('admin@example.test', 'company_admin', 'expenses', ['view', 'add', 'edit']);
        $txn = $this->txn('expense');

        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/{$txn->id}/approve")
            ->assertStatus(403);

        $this->assertSame('pending', $txn->fresh()->status);
    }

    /**
     * The grant is per module, as the bulk path has always had it: approving
     * income is not approving expenses.
     */
    public function test_approving_income_does_not_approve_expenses(): void
    {
        $user = $this->member('split@example.test', 'company_admin', 'income', ['view', 'approve']);

        $income = $this->txn('income');
        $expense = $this->txn('expense');

        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/{$income->id}/approve")
            ->assertOk();

        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/{$expense->id}/approve")
            ->assertStatus(403);

        $this->assertSame('approved', $income->fresh()->status);
        $this->assertSame('pending', $expense->fresh()->status);
    }

    /**
     * One at a time and in bulk now answer the same question. They used to
     * disagree: the batch went by the grant, the single by the role.
     */
    public function test_single_and_bulk_agree(): void
    {
        $user = $this->member('both@example.test', 'branch_manager', 'expenses', ['view', 'approve']);

        $one = $this->txn('expense');
        $two = $this->txn('expense');

        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/{$one->id}/approve")
            ->assertOk();

        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/batch-approve", [
                'ids' => [$two->id],
            ])->assertOk();

        $this->assertSame('approved', $one->fresh()->status);
        $this->assertSame('approved', $two->fresh()->status);
    }

    /** A grant on the Transactions module itself covers both kinds. */
    public function test_a_transactions_grant_covers_both(): void
    {
        $user = $this->member('txn@example.test', 'branch_manager', 'transactions', ['view', 'approve']);

        $income = $this->txn('income');
        $expense = $this->txn('expense');

        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/{$income->id}/approve")
            ->assertOk();
        $this->actingAs($user)
            ->postJson("/api/companies/{$this->company->id}/transactions/{$expense->id}/approve")
            ->assertOk();

        $this->assertSame('approved', $income->fresh()->status);
        $this->assertSame('approved', $expense->fresh()->status);
    }
}
