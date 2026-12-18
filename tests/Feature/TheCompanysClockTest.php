<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Hr\OfficeAttendanceRules;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * "Today" is the company's day, not the server's.
 *
 * config('app.timezone') is UTC and a company defaults to Asia/Kathmandu, so
 * from 18:15 UTC until midnight the two disagree about the date — which is
 * 00:00 to 05:45 in Nepal, the first five and three quarter hours of every
 * working day. Couriers start before six.
 *
 * Anything that turns "now" into a calendar day and compares it with a stored
 * date got the wrong answer for that window and the right one for the rest of
 * the day, which is exactly why it went unnoticed: the HR dashboard showed
 * yesterday's attendance under today's heading, an invoice fell overdue early,
 * and somebody was marked as having left a day before they had.
 *
 * Every test here freezes the clock at 20:00 UTC, which is 01:45 the next day
 * in Kathmandu. A test that only failed between those hours would pass for
 * weeks and then blame whatever was pushed that evening — which is how this
 * was found in the first place.
 */
class TheCompanysClockTest extends TestCase
{
    use RefreshDatabase;

    /** 20:00 UTC on the 15th is 01:45 on the 16th in Kathmandu. */
    private const UTC_EVENING = '2026-06-15 20:00:00';

    private const SERVER_DAY = '2026-06-15';

    private const COMPANY_DAY = '2026-06-16';

    private Company $company;

    private User $admin;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'clock@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'timezone' => 'Asia/Kathmandu',
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['staff', 'attendance', 'hr'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        foreach (['staff', 'attendance', 'hr', 'payroll'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
            CompanyUserModule::firstOrCreate([
                'company_id' => $this->company->id, 'user_id' => $this->admin->id,
                'module_key' => $module, 'action' => 'view',
            ]);
        }

        Carbon::setTestNow(self::UTC_EVENING);
    }

    // ── The clock itself ────────────────────────────────────────────────────

    public function test_the_company_knows_what_day_it_is_where_it_is(): void
    {
        $this->assertSame(self::SERVER_DAY, Carbon::today()->toDateString());
        $this->assertSame(self::COMPANY_DAY, $this->company->today()->toDateString());
        $this->assertSame('Asia/Kathmandu', $this->company->timezoneName());
    }

    /**
     * A company with no timezone of its own falls back to the app's.
     *
     * Blank, not null: `companies.timezone` is NOT NULL with a default of
     * Asia/Kathmandu, so null is a state the schema will not hold — the first
     * version of this test asserted it and CI rightly refused. Blank is the
     * falsy value the column can actually carry, and the one the fallback is
     * there for.
     */
    public function test_a_company_without_a_timezone_uses_the_apps(): void
    {
        $this->company->update(['timezone' => '']);

        $this->assertSame(
            config('app.timezone'),
            $this->company->fresh()->timezoneName(),
        );
    }

    /**
     * One definition, not two. OfficeAttendanceRules kept its own copy of this
     * rule; it now asks the company, so the rider app and the reports cannot
     * disagree about what day it is.
     */
    public function test_the_attendance_rules_ask_the_company(): void
    {
        $this->assertSame(
            $this->company->timezoneName(),
            OfficeAttendanceRules::for($this->company)->timezone(),
        );
        $this->assertSame(
            self::COMPANY_DAY,
            OfficeAttendanceRules::for($this->company)->now()->toDateString(),
        );
    }

    // ── The HR dashboard ────────────────────────────────────────────────────

    /**
     * The headline number people act on. It read the server's date, so for the
     * first hours of each Nepali day it counted yesterday's rows and called
     * them today's.
     */
    public function test_the_hr_dashboard_counts_the_companys_today(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Bahadur',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        // Yesterday on the server's clock, today on the company's.
        Attendance::create([
            'company_id' => $this->company->id, 'staff_id' => $staff->id,
            'date' => self::COMPANY_DAY, 'status' => 'present',
        ]);

        $body = $this->actingAs($this->admin)
            ->getJson("{$this->base}/hr/overview")
            ->assertOk()
            ->json();

        $this->assertSame(self::COMPANY_DAY, $body['today']['date']);
        $this->assertSame(1, $body['today']['present']);
    }

    /** And does not count the server's day as today. */
    public function test_the_hr_dashboard_does_not_count_yesterday(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Bahadur',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
        Attendance::create([
            'company_id' => $this->company->id, 'staff_id' => $staff->id,
            'date' => self::SERVER_DAY, 'status' => 'present',
        ]);

        $body = $this->actingAs($this->admin)
            ->getJson("{$this->base}/hr/overview")
            ->assertOk()
            ->json();

        $this->assertSame(0, $body['today']['present']);
    }

    /**
     * The salary month comes off the same clock. On the first of a month here
     * the server is still in the last one, and the report would look up a
     * payroll that has not happened yet.
     */
    public function test_the_payroll_month_is_the_companys_month(): void
    {
        Carbon::setTestNow('2026-06-30 20:00:00');   // 1 July in Kathmandu

        $body = $this->actingAs($this->admin)
            ->getJson("{$this->base}/hr/overview")
            ->assertOk()
            ->json();

        $this->assertSame('2026-07', $body['payroll']['month']);
        $this->assertSame('2026-07-01', $body['today']['date']);
    }

    // ── Nothing drifts back ─────────────────────────────────────────────────

    /**
     * The fixed files do not ask the server what day it is.
     *
     * A static scan, and honest about being one: it cannot prove the dates are
     * right, only that nobody has quietly put the server's clock back. That is
     * the realistic way this returns — one new report, one `Carbon::today()`
     * copied from the line above it, wrong for five and three quarter hours a
     * day and right the rest of the time.
     *
     * The dashboard snapshot is here rather than exercised end to end: its
     * change was five call sites collapsing into one accessor, and standing up
     * an Invoice with its customer and accounts to assert a date boundary
     * would test the fixture more than the fix. The accessor's own behaviour
     * is pinned above.
     */
    public function test_the_fixed_reports_do_not_ask_the_servers_clock(): void
    {
        $files = [
            'app/Http/Controllers/Api/HrReportController.php',
            'app/Http/Controllers/Api/AttendanceController.php',
            'app/Http/Controllers/Api/DashboardSnapshotController.php',
        ];

        foreach ($files as $file) {
            $code = file_get_contents(base_path($file));

            // Comments talk about the mistake; only real calls are the mistake.
            $lines = array_filter(
                explode("\n", $code),
                function (string $line) {
                    $t = ltrim($line);

                    return ! str_starts_with($t, '*')
                        && ! str_starts_with($t, '//')
                        && ! str_starts_with($t, '|')
                        && ! str_starts_with($t, '/*');
                },
            );
            $body = implode("\n", $lines);

            $this->assertStringNotContainsString('Carbon::today()', $body, "{$file} asks the server's clock");
            $this->assertStringNotContainsString("now()->toDateString()", $body, "{$file} asks the server's clock");
        }
    }

    // ── The attendance summary ──────────────────────────────────────────────

    /**
     * Their last working day is a day they worked, so they have not left on it
     * — not even in the small hours, when the server thinks it is still
     * yesterday and the arithmetic goes the other way.
     */
    public function test_somebody_on_their_last_day_has_not_left_yet(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Rai',
            'position' => 'rider', 'salary' => 18000, 'is_active' => true,
            'left_on' => self::COMPANY_DAY,
            'created_by' => $this->admin->id,
        ]);
        Attendance::create([
            'company_id' => $this->company->id, 'staff_id' => $staff->id,
            'date' => self::COMPANY_DAY, 'status' => 'present',
        ]);

        $row = collect($this->actingAs($this->admin)
            ->getJson("{$this->base}/attendance/summary?month=2026-06")
            ->assertOk()
            ->json('rows'))
            ->firstWhere('staff_name', 'Sita Rai');

        $this->assertFalse($row['has_left']);
    }

    /** And somebody whose last day has passed has. */
    public function test_somebody_past_their_last_day_has_left(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Rai',
            'position' => 'rider', 'salary' => 18000, 'is_active' => true,
            'left_on' => '2026-06-10',
            'created_by' => $this->admin->id,
        ]);
        Attendance::create([
            'company_id' => $this->company->id, 'staff_id' => $staff->id,
            'date' => '2026-06-09', 'status' => 'present',
        ]);

        $row = collect($this->actingAs($this->admin)
            ->getJson("{$this->base}/attendance/summary?month=2026-06")
            ->assertOk()
            ->json('rows'))
            ->firstWhere('staff_name', 'Sita Rai');

        $this->assertTrue($row['has_left']);
    }
}
