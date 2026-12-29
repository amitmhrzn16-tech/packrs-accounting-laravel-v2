<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DailyCollection;
use App\Models\HrOnboardingLink;
use App\Models\LeaveRequest;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The HR Analytics page, on staff who are all made up. */
class HrAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Http::preventStrayRequests();
        // 01:30 on 1 December in Kathmandu, still 30 November for the server.
        Carbon::setTestNow('2026-11-30 19:45:00');

        $this->admin = $this->person('Admin', 'super_admin');
        $this->company = Company::create([
            'name' => 'Test Couriers', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        CompanyModule::create(['company_id' => $this->company->id, 'module_key' => 'payroll', 'enabled' => true, 'enabled_at' => now()]);
        $this->url = "/api/companies/{$this->company->id}/hr/analytics";
    }

    private function person(string $name, string $role = 'viewer'): User
    {
        return User::create([
            'name' => $name, 'email' => strtolower($name).'@analytics.example.test',
            'password_hash' => Hash::make('StrongPass!234'), 'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    private function staff(string $name, array $with = []): Staff
    {
        return Staff::create($with + [
            'company_id' => $this->company->id, 'name' => $name, 'position' => 'Rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    private function read(array $query = ['months' => 3]): array
    {
        return $this->actingAs($this->admin)->getJson($this->url.'?'.http_build_query($query))->assertOk()->json();
    }

    public function test_people_by_month_and_the_company_clock(): void
    {
        $this->staff('A', ['join_date' => '2024-01-01']);
        $this->staff('B', ['join_date' => '2026-11-10', 'position' => 'rider']);
        $this->staff('C', ['join_date' => '2026-01-05', 'left_on' => '2026-11-20', 'is_active' => false, 'position' => 'Office']);
        $this->staff('D', ['position' => 'Office']);
        $this->staff('E', ['is_active' => false]);

        $got = $this->read();
        $this->assertSame(['2026-10', '2026-11', '2026-12'], $got['months']);
        $this->assertSame([
            ['month' => '2026-10', 'headcount' => 3, 'joined' => 0, 'left' => 0],
            ['month' => '2026-11', 'headcount' => 3, 'joined' => 1, 'left' => 1],
            ['month' => '2026-12', 'headcount' => 3, 'joined' => 0, 'left' => 0],
        ], $got['people']['by_month']);
        $this->assertSame([3, 2], [$got['people']['active'], $got['people']['riders']]);
        $this->assertSame([['name' => 'Rider', 'count' => 2], ['name' => 'Office', 'count' => 1]], $got['people']['positions']);
        $this->assertSame([1, 0, 0, 0, 1], array_column($got['people']['time_here'], 'count'));
        $this->assertSame(1, $got['gaps']['no_join_date']);
        $this->assertSame(1, $got['gaps']['left_without_a_day']);
    }

    public function test_attendance_counts_half_days_as_half_and_leaves_days_off_out(): void
    {
        $a = $this->staff('A');
        $b = $this->staff('B');
        // Late and overtime are worked out on saving, so they are put there afterwards.
        $mark = function (Staff $s, string $on, string $status, array $with = []) {
            $row = Attendance::create(['company_id' => $this->company->id, 'staff_id' => $s->id, 'date' => $on, 'status' => $status]);
            $with && Attendance::whereKey($row->id)->update($with);
        };
        $mark($a, '2026-11-02', 'present', ['late_minutes' => 12]); // a Monday
        $mark($b, '2026-11-02', 'half_day');
        $mark($a, '2026-11-03', 'absent');
        $mark($b, '2026-11-03', 'present', ['overtime_approved_minutes' => 90]);
        $mark($a, '2026-11-07', 'weekend');
        $mark($b, '2026-07-01', 'absent'); // before the period

        $got = $this->read()['attendance'];
        $this->assertEquals(62.5, $got['total']['rate']); // 2.5 of 4
        $this->assertSame([2, 1, 1, 1], [$got['total']['present'], $got['total']['half_day'], $got['total']['absent'], $got['total']['late']]);
        $this->assertEquals(1.5, $got['by_month'][1]['overtime_hours']);
        $this->assertNull($got['by_month'][0]['rate']);
        $this->assertEquals(75, $got['by_weekday'][1]['rate']);
        $this->assertEquals(50, $got['by_weekday'][2]['rate']);
    }

    public function test_parcels_leave_and_pay(): void
    {
        $a = $this->staff('Asha Example');
        $b = $this->staff('Bikash Example');
        $row = fn (Staff $s, string $on, int $n, string $status = 'approved') => DailyCollection::create([
            'company_id' => $this->company->id, 'staff_id' => $s->id, 'date' => $on, 'delivery_count' => $n, 'return_count' => 1, 'status' => $status,
        ]);
        $row($a, '2026-11-10', 30);
        $row($a, '2026-11-11', 10);
        $row($b, '2026-11-10', 50);
        $row($b, '2026-11-12', 99, 'pending');

        LeaveRequest::create(['company_id' => $this->company->id, 'staff_id' => $a->id, 'leave_type' => 'sick', 'start_date' => '2026-11-04', 'end_date' => '2026-11-05', 'days_count' => 2, 'status' => 'approved']);
        LeaveRequest::create(['company_id' => $this->company->id, 'staff_id' => $a->id, 'leave_type' => 'sick', 'start_date' => '2026-12-04', 'end_date' => '2026-12-05', 'days_count' => 2, 'status' => 'pending']);

        SalaryPayment::create(['company_id' => $this->company->id, 'staff_id' => $a->id, 'month' => '2026-11', 'net_amount' => 20000, 'status' => 'paid', 'created_by' => $this->admin->id]);
        SalaryPayment::create(['company_id' => $this->company->id, 'staff_id' => $b->id, 'month' => '2026-11', 'net_amount' => 15000, 'status' => 'pending', 'created_by' => $this->admin->id]);
        SalaryPayment::create(['company_id' => $this->company->id, 'staff_id' => $b->id, 'month' => '2026-11', 'net_amount' => 999, 'status' => 'cancelled', 'created_by' => $this->admin->id]);

        $got = $this->read();
        $this->assertEquals(['month' => '2026-11', 'parcels' => 90, 'returned' => 3, 'riders' => 2, 'per_rider_day' => 30.0], $got['riders']['by_month'][1]);
        $this->assertSame(['Bikash Example', 'Asha Example'], array_column($got['riders']['top'], 'name'));
        $this->assertEquals(20, $got['riders']['top'][1]['per_day']);
        $this->assertEquals(['waiting' => 1, 'days' => 2, 'by_type' => [['name' => 'Sick', 'days' => 2]]], $got['leave']);
        $this->assertEquals(['month' => '2026-11', 'people' => 2, 'total' => 35000, 'paid' => 20000], $got['pay']['by_month'][1]);
        $this->assertSame(2, $got['gaps']['no_salary_this_month']);
    }

    public function test_pay_needs_its_own_grant_and_the_page_needs_hr(): void
    {
        $hr = $this->person('Hr');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $hr->id, 'role' => 'hr_manager']);
        $this->actingAs($hr)->getJson($this->url)->assertForbidden();

        CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $hr->id, 'module_key' => 'hr_analytics', 'action' => 'view']);
        $got = $this->actingAs($hr->fresh())->getJson($this->url)->assertOk()->json();
        $this->assertNull($got['pay']);
        $this->assertArrayNotHasKey('no_salary_this_month', $got['gaps']);
        $this->assertCount(12, $got['months']);
        $this->assertFalse($got['hiring']['connected']);
        $this->getJson($this->url.'?months=500')->assertUnprocessable();
    }

    public function test_hiring_totals_are_kept_when_the_other_side_is_away(): void
    {
        $link = new HrOnboardingLink(['company_id' => $this->company->id, 'site_url' => 'https://jobs.example.test']);
        $link->issue();
        Http::fakeSequence('jobs.example.test/*')
            ->push([
                'months' => [['month' => '2026-11', 'applied' => 40, 'hired' => 5, 'extra' => 'left out']],
                'stages' => [['key' => 'new', 'label' => 'New', 'count' => 9]], 'roles' => 'nonsense', 'sources' => [],
                'average_days_to_hire' => 6.25, 'joining' => ['open' => 2, 'Bad Key' => 1],
            ])->whenEmpty(Http::response('', 500));

        $first = $this->read()['hiring'];
        $this->assertSame([['month' => '2026-11', 'applied' => 40, 'hired' => 5]], $first['summary']['months']);
        $this->assertSame([], $first['summary']['roles']);
        $this->assertSame(['open' => 2], $first['summary']['joining']);

        $this->read();
        Http::assertSentCount(1);

        $this->travel(11)->minutes();
        $later = $this->read()['hiring'];
        $this->assertEquals($first['summary'], $later['summary']);
        $this->assertNotNull($later['error']);
    }
}
