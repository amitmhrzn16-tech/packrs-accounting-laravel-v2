<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyRole;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Every company must have roles, or nobody can be added to it.
 *
 * `company_users.role` is validated against `company_roles`, and the UI
 * disables its role picker when that list is empty — so a company with no roles
 * silently refuses every attempt to add a user, with nothing on screen saying
 * why. The table was seeded by two 2026-04 migrations for the companies alive
 * at the time, and nothing seeded it afterwards.
 */
class CompanyRolesProvisionedTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'roles@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
    }

    private function makeCompany(string $name): Company
    {
        return Company::create([
            'name' => $name, 'profile' => 'blank',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
    }

    public function test_a_provisioned_company_can_have_users_added_to_it(): void
    {
        $company = $this->makeCompany('Fresh Co');

        app(CompanyProvisioningService::class)->provision($company, 'blank', [], $this->admin);

        $roles = CompanyRole::where('company_id', $company->id)->pluck('key')->sort()->values()->all();

        $this->assertSame(['accountant', 'company_admin', 'hr_manager', 'viewer'], $roles);
    }

    /** The whole point: an empty role list is what made "add a user" impossible. */
    public function test_the_add_user_endpoint_accepts_a_system_role(): void
    {
        $company = $this->makeCompany('Portal Co');
        app(CompanyProvisioningService::class)->provision($company, 'blank', [], $this->admin);

        $vendor = User::create([
            'name' => 'Shop Owner', 'email' => 'owner@example.test',
            'password_hash' => Hash::make('ShopPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/companies/{$company->id}/company-users", [
                'user_id' => $vendor->id,
                'role' => 'company_admin',
            ])
            ->assertCreated();

        $this->assertTrue(
            CompanyUser::where('company_id', $company->id)->where('user_id', $vendor->id)->exists(),
        );
    }

    public function test_a_company_with_no_roles_rejects_every_role_it_is_offered(): void
    {
        // The pre-fix state, reproduced: this is what every company created
        // after 2026-04 looked like.
        $company = $this->makeCompany('Legacy Co');
        CompanyRole::where('company_id', $company->id)->delete();

        $vendor = User::create([
            'name' => 'Nobody', 'email' => 'nobody@example.test',
            'password_hash' => Hash::make('ShopPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/companies/{$company->id}/company-users", [
                'user_id' => $vendor->id,
                'role' => 'company_admin',
            ])
            ->assertStatus(422);
    }

    public function test_seeding_is_idempotent_and_keeps_a_renamed_label(): void
    {
        $company = $this->makeCompany('Renamer Co');
        app(CompanyProvisioningService::class)->provision($company, 'blank', [], $this->admin);

        CompanyRole::where('company_id', $company->id)
            ->where('key', 'viewer')
            ->update(['label' => 'Read Only']);

        $this->assertSame(0, CompanyRole::provisionSystemRoles($company->id));
        $this->assertSame(4, CompanyRole::where('company_id', $company->id)->count());
        $this->assertSame(
            'Read Only',
            CompanyRole::where('company_id', $company->id)->where('key', 'viewer')->value('label'),
        );
    }
}
