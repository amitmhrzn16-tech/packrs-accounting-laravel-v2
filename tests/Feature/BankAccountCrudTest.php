<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * HTTP coverage for editing/deleting a bank account. Regression guard: the
 * controller had show/update/destroy methods but the PUT/DELETE/GET-by-id
 * routes were never registered, so the UI's Edit/Delete failed with
 * "PUT method not supported" (the SPA catch-all answers GET, hence 405).
 */
class BankAccountCrudTest extends TestCase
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
            'name' => 'Tester', 'email' => 'bank-crud@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Bank CRUD Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking'], $this->user,
        );
        $this->user->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        $this->bank = BankAccount::create([
            'company_id' => $this->company->id,
            'account_name' => 'Main Checking',
            'account_number' => '1234567890',
            'bank_name' => 'NIC Asia Bank',
            'account_type' => 'checking',
            'opening_balance' => '0',
        ]);

        Sanctum::actingAs($this->user);
    }

    public function test_update_bank_account(): void
    {
        $res = $this->putJson(
            "/api/companies/{$this->company->id}/bank-accounts/{$this->bank->id}",
            ['account_name' => 'Renamed Account', 'opening_balance' => 500],
        );

        $res->assertOk();
        $this->assertSame('Renamed Account', $this->bank->fresh()->account_name);
        $this->assertEqualsWithDelta(500, (float) $this->bank->fresh()->opening_balance, 0.01);
    }

    public function test_delete_bank_account(): void
    {
        $res = $this->deleteJson(
            "/api/companies/{$this->company->id}/bank-accounts/{$this->bank->id}",
        );

        $res->assertOk();
        $this->assertDatabaseMissing('bank_accounts', ['id' => $this->bank->id]);
    }
}
