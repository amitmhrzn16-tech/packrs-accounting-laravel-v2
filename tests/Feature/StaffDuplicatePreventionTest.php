<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Regression: "don't allow users to create duplicate users in staff and
 * riders based on number, role and email id". The store/update endpoints
 * must reject a record that collides with an existing one in the same
 * company AND same position (role) on either phone or email.
 */
class StaffDuplicatePreventionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Staff Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);

        CompanyModule::create([
            'company_id' => $this->company->id,
            'module_key' => 'payroll',
            'enabled' => true,
            'enabled_at' => now(),
        ]);
    }

    public function test_duplicate_phone_in_same_role_is_rejected(): void
    {
        Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Existing Rider',
            'phone' => '9812345678',
            'position' => 'rider',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin);

        $this->postJson("/api/companies/{$this->company->id}/staff", [
            'name' => 'New Rider',
            'phone' => '9812345678',
            'position' => 'rider',
        ])->assertStatus(422);
    }

    public function test_duplicate_email_in_same_role_is_rejected(): void
    {
        Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Existing Office',
            'email' => 'staff@example.test',
            'position' => 'office',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin);

        $this->postJson("/api/companies/{$this->company->id}/staff", [
            'name' => 'New Office',
            'email' => 'STAFF@example.test',
            'position' => 'office',
        ])->assertStatus(422);
    }

    public function test_same_phone_different_role_is_allowed(): void
    {
        Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Rider Bob',
            'phone' => '9812345678',
            'position' => 'rider',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin);

        $this->postJson("/api/companies/{$this->company->id}/staff", [
            'name' => 'Office Bob',
            'phone' => '9812345678',
            'position' => 'office',
        ])->assertCreated();
    }

    public function test_update_does_not_collide_with_self(): void
    {
        $bob = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Bob',
            'phone' => '9812345678',
            'position' => 'rider',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin);

        $this->putJson("/api/companies/{$this->company->id}/staff/{$bob->id}", [
            'name' => 'Bobby',
        ])->assertOk();
    }

    public function test_update_collides_with_other_record(): void
    {
        Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Existing',
            'phone' => '9811111111',
            'position' => 'rider',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $other = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Other',
            'phone' => '9822222222',
            'position' => 'rider',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin);

        $this->putJson("/api/companies/{$this->company->id}/staff/{$other->id}", [
            'phone' => '9811111111',
        ])->assertStatus(422);
    }
}
