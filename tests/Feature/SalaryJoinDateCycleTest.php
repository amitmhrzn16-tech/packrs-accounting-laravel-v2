<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Salary periods anchored to a staff member's join date.
 *
 * Payroll here does not run on calendar months. Somebody who joined on the 10th
 * of April is paid on the 10th of May, for the 10th to the 9th — and every
 * staff member's cycle differs.
 *
 * The endpoint has always taken a period; only the form defaulted to the 1st to
 * the 31st. These pin the shapes that matter, including the one that produces
 * the "restriction" people hit — a calendar month already paid, standing in the
 * way of the cycle that overlaps it.
 */
class SalaryJoinDateCycleTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Staff $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'salary-cycle@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'salary', 'staff'], $this->admin,
        );

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);

        foreach (['payroll', 'salary'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 1_000_000, 'is_active' => true,
        ]);

        $this->staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Ram Bahadur',
            'salary' => 20000,
            'join_date' => '2026-04-10',
            'created_by' => $this->admin->id,
        ]);
    }

    private function pay(string $from, string $to)
    {
        return $this->actingAs($this->admin)->postJson(
            "/api/companies/{$this->company->id}/salary-payments",
            [
                'staff_id' => $this->staff->id,
                'period_start' => $from,
                'period_end' => $to,
                'base_salary' => 20000,
                'net_salary' => 20000,
                'payment_date' => $to,
                'payment_method' => 'cash',
                'status' => 'paid',
            ],
        );
    }

    /** Joined the 10th, paid the 10th, for the 10th to the 9th. */
    public function test_a_join_date_cycle_is_accepted(): void
    {
        $res = $this->pay('2026-04-10', '2026-05-09')->assertCreated();

        $this->assertSame('2026-04-10', substr((string) $res->json('period_start'), 0, 10));
        $this->assertSame('2026-05-09', substr((string) $res->json('period_end'), 0, 10));
        // `month` is derived from where the period starts, not where it ends.
        $this->assertSame('2026-04', $res->json('month'));
    }

    /** The next cycle butts up against it and is not an overlap. */
    public function test_consecutive_cycles_do_not_collide(): void
    {
        $this->pay('2026-04-10', '2026-05-09')->assertCreated();
        $this->pay('2026-05-10', '2026-06-09')->assertCreated();
    }

    /** Paying the same cycle twice still is one, which is the point of the rule. */
    public function test_the_same_cycle_twice_is_refused(): void
    {
        $this->pay('2026-04-10', '2026-05-09')->assertCreated();

        $this->pay('2026-04-10', '2026-05-09')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'SALARY_PERIOD_OVERLAP');
    }

    /**
     * The restriction people actually hit.
     *
     * A calendar month paid earlier covers part of the cycle, so the cycle is
     * refused — correctly, since the days from the 10th to the 30th would
     * otherwise be paid twice. The answer names the range in the way, which is
     * what makes it fixable rather than mysterious.
     */
    public function test_a_calendar_month_already_paid_blocks_the_cycle_and_says_so(): void
    {
        $this->pay('2026-04-01', '2026-04-30')->assertCreated();

        $res = $this->pay('2026-04-10', '2026-05-09')->assertStatus(422);

        $this->assertSame('SALARY_PERIOD_OVERLAP', $res->json('error_code'));
        $this->assertSame('2026-04-01', $res->json('conflict.period_start'));
        $this->assertSame('2026-04-30', $res->json('conflict.period_end'));
        $this->assertStringContainsString('2026-04-01 → 2026-04-30', $res->json('message'));
    }

    /** A cycle clear of what was already paid goes through. */
    public function test_the_cycle_after_a_paid_calendar_month_is_accepted(): void
    {
        $this->pay('2026-04-01', '2026-04-30')->assertCreated();

        $this->pay('2026-05-10', '2026-06-09')->assertCreated();
    }
}
