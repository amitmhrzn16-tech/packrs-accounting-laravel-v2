<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The staff picker: names for the screens that need to say who.
 *
 * Advances, attendance, daily cash and the transaction forms all need a list
 * of people. They used to fetch the staff list itself, so somebody granted
 * Advances but not Staff got a 403 on that second request and the page they
 * had been granted rendered blank — one module made useless by another they
 * had never been given.
 *
 * What is pinned here is the narrowness of the fix: names to whoever holds a
 * module that needs them, nothing to anyone else, and no staff record — no
 * phone, no bank details, and pay only where the salary grant already says so.
 */
class StaffPickerAccessTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = User::create([
            'name' => 'Owner', 'email' => 'picker-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Picker Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->owner->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['payroll', 'staff', 'advances', 'salary'], $this->owner,
        );

        foreach (['payroll', 'staff', 'advances', 'salary', 'expense_vouchers'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Bahadur',
            'position' => 'rider', 'is_active' => true, 'salary' => 25000,
            'phone' => '9800000000', 'created_by' => $this->owner->id,
        ]);
        Staff::create([
            'company_id' => $this->company->id, 'name' => 'Gone Away',
            'position' => 'rider', 'is_active' => false, 'salary' => 20000,
            'created_by' => $this->owner->id,
        ]);
    }

    /** A user with the given module grants and nothing else. */
    private function userWith(string $module, string $email, array $actions = ['view']): User
    {
        $user = User::create([
            'name' => 'Iman', 'email' => $email,
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $user->id, 'role' => 'accountant',
        ]);
        foreach ($actions as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id, 'user_id' => $user->id,
                'module_key' => $module, 'action' => $action,
            ]);
        }

        return $user;
    }

    /**
     * The case that was reported: granted Advances, refused the staff list,
     * and the Advances page never loaded.
     */
    public function test_an_advances_user_can_read_the_picker_without_the_staff_module(): void
    {
        $user = $this->userWith('advances', 'picker-advances@example.test');

        // The old route still refuses them, as it should — that is the module.
        $this->actingAs($user)->getJson("{$this->base}/staff")->assertStatus(403);

        $rows = $this->actingAs($user)->getJson("{$this->base}/staff/options")
            ->assertOk()
            ->json('data');

        $this->assertSame(['Ram Bahadur'], array_column($rows, 'name'));
    }

    /** Names, not staff records. */
    public function test_the_picker_serves_names_and_not_personal_details(): void
    {
        $user = $this->userWith('advances', 'picker-fields@example.test');

        $row = $this->actingAs($user)->getJson("{$this->base}/staff/options")->json('data.0');

        $this->assertSame(['id', 'name', 'position', 'is_active'], array_keys($row));
        $this->assertArrayNotHasKey('phone', $row);
        $this->assertArrayNotHasKey('salary', $row);
    }

    /** Pay comes with the grant that already means "may see what people are paid". */
    public function test_pay_is_served_only_to_the_salary_module(): void
    {
        $payroll = $this->userWith('salary', 'picker-salary@example.test');

        $row = $this->actingAs($payroll)->getJson("{$this->base}/staff/options")->json('data.0');

        $this->assertArrayHasKey('salary', $row);
        $this->assertArrayHasKey('join_date', $row);
        $this->assertEqualsWithDelta(25000.0, (float) $row['salary'], 0.01);
    }

    /** Holding none of the modules that need names gets nothing. */
    public function test_a_user_with_an_unrelated_module_is_refused(): void
    {
        $user = $this->userWith('bank_recon', 'picker-bank@example.test');

        $this->actingAs($user)->getJson("{$this->base}/staff/options")->assertStatus(403);
    }

    /** Somebody who left is off the list unless they are asked for. */
    public function test_inactive_staff_are_left_out_unless_asked_for(): void
    {
        $user = $this->userWith('advances', 'picker-inactive@example.test');

        $names = array_column(
            $this->actingAs($user)->getJson("{$this->base}/staff/options?include_inactive=1")->json('data'),
            'name',
        );

        $this->assertSame(['Gone Away', 'Ram Bahadur'], $names);
    }

    /** A different company's staff are nobody else's business. */
    public function test_the_picker_is_scoped_to_the_company(): void
    {
        $other = Company::create([
            'name' => 'Someone Else',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->owner->id,
        ]);
        Staff::create([
            'company_id' => $other->id, 'name' => 'Their Rider',
            'is_active' => true, 'created_by' => $this->owner->id,
        ]);

        $user = $this->userWith('advances', 'picker-scope@example.test');

        $names = array_column(
            $this->actingAs($user)->getJson("{$this->base}/staff/options")->json('data'),
            'name',
        );

        $this->assertSame(['Ram Bahadur'], $names);
    }

    /** And somebody outside the company entirely gets nowhere. */
    public function test_an_outsider_is_refused(): void
    {
        $outsider = User::create([
            'name' => 'Outsider', 'email' => 'picker-outsider@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);

        $this->actingAs($outsider)->getJson("{$this->base}/staff/options")->assertStatus(403);
    }
}
