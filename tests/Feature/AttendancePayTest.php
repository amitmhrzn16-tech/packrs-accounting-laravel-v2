<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\LeaveRequest;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * What attendance does to a salary. October 2026 has 31 days, five of them
 * Saturdays (3, 10, 17, 24, 31), so on 31,000 a day is worth 1,000.
 */
class AttendancePayTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Staff $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'attendance-pay@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['staff', 'attendance', 'payroll'], $this->admin,
        );
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        foreach (['payroll', 'hr', 'attendance', 'staff', 'salary'] as $module) {
            CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $module], ['enabled' => true]);
        }
        $this->clerk = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Office Clerk', 'position' => 'accountant',
            'is_active' => true, 'requires_office_checkin' => true, 'salary' => 31000,
            'created_by' => $this->admin->id,
        ]);
    }

    /** Present on every day of October but Saturdays, with these days different. */
    private function october(array $different = []): void
    {
        for ($day = Carbon::parse('2026-10-01'); $day->month === 10; $day->addDay()) {
            $status = $different[$day->day] ?? ($day->isoWeekday() === 6 ? null : 'present');
            if ($status) {
                Attendance::create([
                    'company_id' => $this->company->id, 'staff_id' => $this->clerk->id,
                    'date' => $day->toDateString(), 'status' => $status,
                    'paid_factor' => ['absent' => 0, 'weekend' => 0, 'half_day' => 0.5][$status] ?? 1,
                ]);
            }
        }
    }

    /** The salary screen's figures, checked against both HR reports. */
    private function pay(): array
    {
        $get = fn (string $path) => $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->company->id}{$path}")->assertOk();

        $pay = $get("/salary-payments/attendance-payable?staff_id={$this->clerk->id}&month=2026-10")->json();
        $summary = $get('/attendance/summary?month=2026-10')->json('rows.0');
        $report = $get('/hr/payroll-vs-attendance?month=2026-10')->json('rows.0');

        $this->assertEquals($pay['unpaid_days'], $summary['unpaid_days']);
        $this->assertEquals($pay['attendance_payable'], $summary['attendance_payable']);
        $this->assertEquals($pay['attendance_payable'], $report['attendance_payable']);

        return $pay;
    }

    public function test_unmarked_days_off_are_not_deducted(): void
    {
        $this->october();
        $pay = $this->pay();

        $this->assertEquals(5, $pay['days_off']);
        $this->assertEquals(0, $pay['suggested_deduction']);
        $this->assertEquals(31000, $pay['attendance_payable']);
    }

    public function test_marking_a_day_off_weekend_or_working_it_changes_nothing(): void
    {
        $this->october([3 => 'weekend', 10 => 'present']);

        $this->assertEquals(0, $this->pay()['suggested_deduction']);
    }

    public function test_absences_and_half_days_are_still_deducted(): void
    {
        $this->october([5 => 'absent', 6 => 'half_day']);
        $pay = $this->pay();

        $this->assertEquals(1500, $pay['suggested_deduction']);
        $this->assertEquals(29500, $pay['attendance_payable']);
    }

    /** A holiday is paid once; it used to be counted twice and hide an absence. */
    public function test_a_holiday_does_not_cancel_an_absence(): void
    {
        $this->october([5 => 'absent', 20 => 'holiday']);

        $this->assertEquals(1000, $this->pay()['suggested_deduction']);
    }

    public function test_a_persons_own_days_off_are_used(): void
    {
        // Off Thursdays too (1, 8, 15, 22, 29), and not marked on two of them.
        $this->clerk->update(['weekly_off_days' => [4, 6]]);
        $this->october();
        Attendance::where('staff_id', $this->clerk->id)
            ->where(fn ($q) => $q->whereDateOn('date', '2026-10-08')->orWhere(fn ($q) => $q->whereDateOn('date', '2026-10-15')))
            ->get()->each->delete();

        $this->assertEquals(0, $this->pay()['suggested_deduction']);
    }

    public function test_days_off_before_somebody_joined_are_not_paid(): void
    {
        $this->clerk->update(['join_date' => '2026-10-12']);
        $this->october();
        Attendance::where('staff_id', $this->clerk->id)->whereDateUpTo('date', '2026-10-11')->get()->each->delete();

        $this->assertEquals(11000, $this->pay()['suggested_deduction']);
    }

    public function test_riders_are_paid_by_the_days_marked_for_them(): void
    {
        $this->clerk->update(['requires_office_checkin' => false]);
        $this->october();

        $this->assertEquals(5000, $this->pay()['suggested_deduction']);
    }

    private function fine(string $mode, float $value): void
    {
        $this->actingAs($this->admin)->putJson("/api/companies/{$this->company->id}", [
            'absence_fine_mode' => $mode, 'absence_fine_value' => $value,
        ])->assertOk();
    }

    public function test_absence_without_approved_leave_is_fined_beside_the_lost_day(): void
    {
        $this->october([5 => 'absent', 6 => 'absent', 7 => 'leave', 8 => 'half_day']);
        $this->assertEquals(0, $this->pay()['absence_fine'], 'off until chosen');

        $this->fine('amount', 500);
        $pay = $this->pay();
        $this->assertEquals(2, $pay['absent_days']);
        $this->assertEquals(1000, $pay['absence_fine']);
        $this->assertEquals(2500, $pay['suggested_deduction'], 'the fine is not mixed into the deduction');

        $this->fine('days', 1.5);
        $this->assertEquals(3000, $this->pay()['absence_fine']);
    }

    public function test_approving_the_leave_takes_the_fine_away(): void
    {
        $this->october([5 => 'absent']);
        $this->fine('amount', 500);
        $this->assertEquals(500, $this->pay()['absence_fine']);

        $leave = LeaveRequest::create([
            'company_id' => $this->company->id, 'staff_id' => $this->clerk->id, 'leave_type' => 'sick',
            'start_date' => '2026-10-05', 'end_date' => '2026-10-05', 'days' => 1, 'status' => 'pending',
        ]);
        $this->assertEquals(500, $this->pay()['absence_fine'], 'asking is not approval');

        $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->company->id}/leave-requests/{$leave->id}/approve")->assertOk();
        $this->assertEquals(0, $this->pay()['absence_fine']);
        $this->assertEquals(0, $this->pay()['suggested_deduction']);
    }

    public function test_the_fine_never_exceeds_the_pay_that_is_left(): void
    {
        $this->october(array_fill_keys(range(1, 30), 'absent'));
        $this->fine('amount', 5000);

        $this->assertEquals($this->pay()['attendance_payable'], $this->pay()['absence_fine']);
    }

    public function test_a_fine_of_too_many_days_is_refused(): void
    {
        $this->actingAs($this->admin)->putJson("/api/companies/{$this->company->id}", [
            'absence_fine_mode' => 'days', 'absence_fine_value' => 500,
        ])->assertStatus(422);
    }
}
