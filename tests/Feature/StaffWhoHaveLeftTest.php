<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Somebody leaving stops the future and does not rewrite the past.
 *
 * Marking a staff member inactive takes them off the attendance sheet and stops
 * any further salary being raised for them. What it must never do is make the
 * time they did work, or the money they were actually paid, disappear — which
 * is what it used to do, quietly, in both places at once.
 */
class StaffWhoHaveLeftTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Staff $stayed;

    private Staff $left;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'leaver-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'staff', 'payroll'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        foreach (['attendance', 'salary', 'staff'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }
        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 500_000, 'is_active' => true,
        ]);

        $this->stayed = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Still Here',
            'position' => 'rider', 'salary' => 30_000, 'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $this->left = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Gone Away',
            'position' => 'rider', 'salary' => 30_000, 'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
    }

    private function workedOn(Staff $staff, string $date): void
    {
        Attendance::create([
            'company_id' => $this->company->id,
            'staff_id' => $staff->id,
            'date' => $date,
            'status' => 'present',
            'paid_factor' => 1,
        ]);
    }

    private function resign(Staff $staff): void
    {
        $staff->forceFill(['is_active' => false])->save();
    }

    // ===================== Attendance =====================

    /**
     * The record survives the person. This is the failure worth catching: the
     * rows were fetched and then thrown away, so a month somebody was paid for
     * came back empty the moment they resigned.
     */
    public function test_a_leaver_keeps_the_attendance_they_worked(): void
    {
        $this->workedOn($this->left, '2026-09-10');
        $this->workedOn($this->stayed, '2026-09-10');
        $this->resign($this->left);

        $rows = $this->actingAs($this->admin)
            ->getJson("{$this->base}/attendance/summary?month=2026-09")
            ->assertOk()
            ->json('rows');

        $names = array_column($rows, 'staff_name');
        $this->assertContains('Gone Away', $names);
        $this->assertContains('Still Here', $names);

        $gone = collect($rows)->firstWhere('staff_name', 'Gone Away');
        $this->assertSame(1.0, (float) $gone['paid_days']);
        // Marked, so the screen can say why they are not on the marking sheet.
        $this->assertTrue($gone['has_left']);
        $this->assertFalse(collect($rows)->firstWhere('staff_name', 'Still Here')['has_left']);
    }

    /** A month they were never here for does not invent them. */
    public function test_a_leaver_is_absent_from_a_month_they_did_not_work(): void
    {
        $this->workedOn($this->left, '2026-09-10');
        $this->resign($this->left);

        $rows = $this->actingAs($this->admin)
            ->getJson("{$this->base}/attendance/summary?month=2026-10")
            ->assertOk()
            ->json('rows');

        $this->assertNotContains('Gone Away', array_column($rows, 'staff_name'));
    }

    /** And they cannot be marked present again. */
    public function test_a_leaver_cannot_be_marked_present(): void
    {
        $this->resign($this->left);

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/attendance/bulk", [
                'date' => '2026-10-01',
                'entries' => [['staff_id' => $this->left->id, 'status' => 'present']],
            ])->assertStatus(422);
    }

    // ===================== Salary =====================

    /** Money that was actually paid stays on the list. */
    public function test_a_leavers_paid_salary_is_still_listed(): void
    {
        SalaryPayment::create([
            'company_id' => $this->company->id,
            'staff_id' => $this->left->id,
            'month' => '2026-09',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'base_salary' => 30_000,
            'net_payable' => 30_000,
            'status' => 'paid',
            'created_by' => $this->admin->id,
        ]);
        $this->resign($this->left);

        $rows = $this->actingAs($this->admin)
            ->getJson("{$this->base}/salary-payments")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($this->left->id, $rows[0]['staff_id']);
    }

    /** But no further salary can be raised for them. */
    public function test_a_leaver_cannot_be_paid_again(): void
    {
        $this->resign($this->left);

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments", [
                'staff_id' => $this->left->id,
                'month' => '2026-10',
                'base_salary' => 30_000,
                'status' => 'paid',
                'payment_method' => 'cash',
            ])->assertStatus(422);

        $this->assertTrue($res->json('staff_inactive'));
        $this->assertSame(0, SalaryPayment::where('staff_id', $this->left->id)->count());
    }

    /** Somebody still here is unaffected by any of it. */
    public function test_current_staff_can_still_be_paid(): void
    {
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments", [
                'staff_id' => $this->stayed->id,
                'month' => '2026-10',
                'base_salary' => 30_000,
                'status' => 'paid',
                'payment_method' => 'cash',
            ])->assertCreated();
    }

    /** The picker that drives every pay form leaves them out. */
    public function test_the_staff_picker_omits_a_leaver_unless_asked(): void
    {
        $this->resign($this->left);

        $current = $this->actingAs($this->admin)
            ->getJson("{$this->base}/staff/options")->assertOk()->json('data');
        $this->assertNotContains('Gone Away', array_column($current, 'name'));

        // And can still produce them, which is how their records stay findable.
        $all = $this->actingAs($this->admin)
            ->getJson("{$this->base}/staff/options?include_inactive=1")->assertOk()->json('data');
        $this->assertContains('Gone Away', array_column($all, 'name'));
    }
}
