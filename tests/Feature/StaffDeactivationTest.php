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
 * Feature: admins can disable staff/riders, and a disabled member drops off
 * the HR dashboard and loses any live rider-portal session.
 */
class StaffDeactivationTest extends TestCase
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

    private function makeStaff(string $name, string $position, bool $active = true): Staff
    {
        return Staff::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'position' => $position,
            'is_active' => $active,
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_hr_overview_excludes_deactivated_staff_and_riders(): void
    {
        $this->makeStaff('Active Office', 'office');
        $rider = $this->makeStaff('Active Rider', 'rider');
        $this->makeStaff('Gone Rider', 'rider');

        $this->actingAs($this->admin);

        // Baseline: 3 headcount, 2 riders.
        $before = $this->getJson("/api/companies/{$this->company->id}/hr/overview")->assertOk();
        $this->assertSame(3, $before->json('headcount'));
        $this->assertSame(3, $before->json('active'));
        $this->assertSame(2, $before->json('riders'));

        // Deactivate one rider via the same call the UI toggle uses.
        $this->putJson("/api/companies/{$this->company->id}/staff/{$rider->id}", [
            'is_active' => false,
        ])->assertOk();

        // Dashboard no longer counts the deactivated rider anywhere.
        $after = $this->getJson("/api/companies/{$this->company->id}/hr/overview")->assertOk();
        $this->assertSame(2, $after->json('headcount'));
        $this->assertSame(2, $after->json('active'));
        $this->assertSame(1, $after->json('riders'));
    }

    public function test_staff_list_hides_deactivated_by_default(): void
    {
        $keep = $this->makeStaff('Keep', 'office');
        $drop = $this->makeStaff('Drop', 'rider', active: false);

        $this->actingAs($this->admin);

        $list = $this->getJson("/api/companies/{$this->company->id}/staff")->assertOk();
        $ids = collect($list->json('data'))->pluck('id')->all();

        $this->assertContains($keep->id, $ids);
        $this->assertNotContains($drop->id, $ids);
    }

    public function test_deactivating_revokes_rider_portal_tokens(): void
    {
        $rider = $this->makeStaff('Portal Rider', 'rider');
        $rider->createToken('rider-portal');
        $this->assertSame(1, $rider->tokens()->count());

        $this->actingAs($this->admin);

        $this->putJson("/api/companies/{$this->company->id}/staff/{$rider->id}", [
            'is_active' => false,
        ])->assertOk();

        $this->assertSame(0, $rider->fresh()->tokens()->count());
    }
}
