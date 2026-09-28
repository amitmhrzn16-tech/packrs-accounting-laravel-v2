<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The HR dashboard draws on two modules: its own overview, and pending leaves
 * and today's attendance, which belong to Attendance.
 *
 * Somebody granted HR and not Attendance is entitled to the first and refused
 * the others, and the page used to load all of it in one Promise.all — so the
 * refusal threw away the overview too and left an empty dashboard for a person
 * allowed to see most of it. The page now settles each call on its own.
 *
 * What is pinned here is the split the page depends on: a 200 they are entitled
 * to, alongside the 403 they are not. If these ever stop disagreeing, the
 * reasoning in HrDashboardPage stops being true.
 */
class HrDashboardPartialGrantTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $hrOnly;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $owner = User::create([
            'name' => 'Owner', 'email' => 'hr-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'HR Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $owner->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['payroll', 'staff'], $owner,
        );

        foreach (['payroll', 'hr', 'attendance', 'staff'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        $this->hrOnly = User::create([
            'name' => 'HR without Attendance', 'email' => 'hr-only@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->hrOnly->id,
            'role' => 'hr_manager',
        ]);
        CompanyUserModule::create([
            'company_id' => $this->company->id,
            'user_id' => $this->hrOnly->id,
            'module_key' => 'hr',
            'action' => 'view',
        ]);
    }

    /** The half they are entitled to still answers. */
    public function test_hr_alone_reads_the_overview(): void
    {
        $this->actingAs($this->hrOnly)->getJson("{$this->base}/hr/overview")->assertOk();
    }

    /**
     * And the half they are not is refused — which is correct, and is exactly
     * why the dashboard must not ask for both as one request.
     */
    public function test_hr_alone_is_refused_leaves_and_attendance(): void
    {
        $this->actingAs($this->hrOnly)
            ->getJson("{$this->base}/leave-requests?status=pending")
            ->assertStatus(403);

        $this->actingAs($this->hrOnly)
            ->getJson("{$this->base}/attendance")
            ->assertStatus(403);
    }
}
