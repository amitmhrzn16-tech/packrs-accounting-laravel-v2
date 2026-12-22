<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BiometricDevice;
use App\Models\BiometricPunch;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Hr\FingerprintAttendance;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Overtime, and what lateness costs. Due 10:00 to 18:00 with 10 minutes' grace;
 * overtime counts from 30 minutes, in quarter hours, up to four hours.
 */
class OvertimeAndLateRulesTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-17'; // a Thursday

    private Company $company;

    private User $admin;

    private Staff $clerk;

    private BiometricDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-18 06:00:00', 'UTC'));
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'overtime@example.test',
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
        $this->rules([
            'attendance_grace_minutes' => 10, 'default_check_in_time' => '10:00',
            'default_check_out_time' => '18:00', 'timezone' => 'Asia/Kathmandu',
            'overtime_mode' => 'after_shift', 'late_action' => 'report_only',
        ]);

        $this->clerk = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Office Clerk', 'position' => 'accountant',
            'is_active' => true, 'requires_office_checkin' => true, 'salary' => 30000,
            'created_by' => $this->admin->id,
        ]);
        $this->device = BiometricDevice::create([
            'company_id' => $this->company->id, 'name' => 'Front door', 'token_hash' => str_repeat('a', 64),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rules(array $settings): void
    {
        $this->company->forceFill($settings)->save();
    }

    /** Punch at each time, then build the day as a sync from the device does. */
    private function punch(string ...$times): Attendance
    {
        foreach ($times as $time) {
            BiometricPunch::create([
                'company_id' => $this->company->id, 'device_id' => $this->device->id,
                'device_user_id' => '7', 'staff_id' => $this->clerk->id,
                'punched_at' => self::DAY.' '.$time,
            ]);
        }
        FingerprintAttendance::rebuild($this->clerk->id, self::DAY);

        return $this->day();
    }

    private function day(): Attendance
    {
        return Attendance::where('staff_id', $this->clerk->id)->sole();
    }

    private function url(string $path): string
    {
        return "/api/companies/{$this->company->id}{$path}";
    }

    public static function days(): array
    {
        return [
            'normal day' => [['09:56:00', '18:04:00'], 0, 0],
            'last minute of grace' => [['10:10:00', '18:00:00'], 0, 0],
            'past the grace' => [['10:11:00', '18:00:00'], 1, 0],
            'late, then stays on' => [['10:25:00', '19:50:00'], 15, 105],
            'just under the minimum' => [['09:58:00', '09:59:00', '18:29:50'], 0, 0],
            'exactly the minimum' => [['10:00:00', '18:30:00'], 0, 30],
            'no check-out' => [['10:02:00'], 0, 0],
            'capped' => [['10:00:00', '23:30:00'], 0, 240],
            'came in after the finish' => [['19:00:00', '20:00:00'], 530, 60],
        ];
    }

    #[DataProvider('days')]
    public function test_after_shift_overtime_and_lateness(array $punches, int $late, int $overtime): void
    {
        $att = $this->punch(...$punches);

        $this->assertSame($late, $att->late_minutes);
        $this->assertSame($overtime, $att->overtime_minutes);
        $this->assertSame($overtime > 0 ? 'pending' : null, $att->overtime_status);
        $this->assertNull($att->overtime_approved_minutes);
    }

    /** Punches, then the check-in, check-out and hours the day should show. */
    public static function repeatPunches(): array
    {
        return [
            'one punch' => [['10:00:00'], '10:00', null, null],
            'four fingers, seconds apart' => [['10:00:00', '10:00:02', '10:00:05', '10:00:09'], '10:00', null, null],
            'again after a few minutes' => [['10:00:00', '10:12:00'], '10:00', null, null],
            'a second short of an hour' => [['10:00:00', '10:59:59'], '10:00', null, null],
            'exactly an hour' => [['10:00:00', '11:00:00'], '10:00', '11:00', 1.0],
            'repeats on arriving and leaving' => [
                ['10:00:00', '10:00:03', '18:00:00', '18:00:04'], '10:00', '18:00', 8.0,
            ],
            'a break in the middle' => [['10:00:00', '13:00:00', '13:40:00', '18:00:00'], '10:00', '18:00', 8.0],
            'a second go shortly before leaving' => [['10:00:00', '17:30:00', '18:00:00'], '10:00', '18:00', 8.0],
        ];
    }

    #[DataProvider('repeatPunches')]
    public function test_a_punch_ends_the_day_only_an_hour_after_the_first(
        array $punches, string $in, ?string $out, ?float $hours,
    ): void {
        $att = $this->punch(...$punches);

        $this->assertStringStartsWith($in, (string) $att->check_in);
        $this->assertSame($out, $att->check_out === null ? null : substr($att->check_out, 0, 5));
        $this->assertSame($out === null, $att->checked_out_at === null);
        $this->assertSame($hours, $att->hours === null ? null : (float) $att->hours);
        $this->assertSame('present', $att->status);
        $this->assertEquals(1.0, (float) $att->paid_factor);
        $this->assertSame(count($punches), BiometricPunch::count(), 'every punch stays stored');
    }

    public function test_the_evening_punch_closes_a_day_that_began_with_repeats(): void
    {
        $this->assertNull($this->punch('10:00:00', '10:00:04')->check_out);

        $att = $this->punch('18:05:00');
        $this->assertStringStartsWith('10:00', (string) $att->check_in);
        $this->assertStringStartsWith('18:05', (string) $att->check_out);
    }

    public function test_daily_hours_overtime_counts_an_early_start(): void
    {
        $this->rules(['overtime_mode' => 'daily_hours', 'overtime_daily_hours' => 8]);

        $this->assertSame(75, $this->punch('09:00:00', '18:20:00')->overtime_minutes);
    }

    public function test_rounding_and_the_cap_can_be_turned_off(): void
    {
        $this->rules(['overtime_round_minutes' => 0, 'overtime_max_minutes' => null]);

        $this->assertSame(331, $this->punch('10:00:00', '23:31:00')->overtime_minutes);
    }

    public function test_overtime_is_off_until_chosen_and_riders_have_none(): void
    {
        $this->clerk->forceFill(['requires_office_checkin' => false])->save();
        $this->assertSame(0, $this->punch('10:00:00', '21:00:00')->overtime_minutes);

        $this->assertSame('off', Company::create([
            'name' => 'Another', 'base_currency_id' => $this->company->base_currency_id,
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ])->fresh()->overtime_mode);
    }

    public function test_late_action_decides_whether_the_day_is_halved(): void
    {
        $att = $this->punch('10:30:00', '18:00:00');
        $this->assertSame('present', $att->status);
        $this->assertEquals(1.0, (float) $att->paid_factor);
        $this->assertSame(20, $att->late_minutes);
        $this->assertStringContainsString('20 minutes late', $att->notes);

        $this->rules(['late_action' => 'half_day']);
        FingerprintAttendance::rebuild($this->clerk->id, self::DAY);
        $this->assertSame('half_day', $this->day()->status);
        $this->assertEquals(0.5, (float) $this->day()->paid_factor);
    }

    public function test_approval_and_a_later_punch_that_reopens_it(): void
    {
        $att = $this->punch('10:00:00', '19:00:00');
        $url = $this->url("/attendance/{$att->id}/overtime");

        $this->actingAs($this->admin)->postJson($url, ['action' => 'approve', 'minutes' => 90])->assertStatus(422);
        $this->actingAs($this->admin)->postJson($url, ['action' => 'approve', 'minutes' => 45])->assertOk();
        $this->assertSame('approved', $this->day()->overtime_status);
        $this->assertSame(45, $this->day()->overtime_approved_minutes);

        // The same punches again leave the decision alone.
        FingerprintAttendance::rebuild($this->clerk->id, self::DAY);
        $this->assertSame('approved', $this->day()->overtime_status);

        $summary = $this->actingAs($this->admin)
            ->getJson($this->url('/attendance/summary?month=2026-12'))->assertOk()->json('rows.0');
        $this->assertSame(45, $summary['overtime_approved_minutes']);
        $this->assertSame(0, $summary['overtime_pending_minutes']);

        $this->punch('20:00:00');
        $this->assertSame(120, $this->day()->overtime_minutes);
        $this->assertSame('pending', $this->day()->overtime_status);
        $this->assertNull($this->day()->overtime_approved_minutes);

        $this->actingAs($this->admin)->postJson($url, ['action' => 'reject'])->assertOk();
        $this->assertSame('rejected', $this->day()->overtime_status);
        $this->assertSame(0, $this->day()->overtime_approved_minutes);
    }

    public function test_a_day_without_overtime_cannot_be_approved(): void
    {
        $att = $this->punch('10:00:00', '18:00:00');

        $this->actingAs($this->admin)
            ->postJson($this->url("/attendance/{$att->id}/overtime"), ['action' => 'approve'])
            ->assertStatus(422);
    }

    private function saveSheet(array $entry): void
    {
        $this->actingAs($this->admin)->postJson($this->url('/attendance/bulk'), [
            'date' => self::DAY, 'entries' => [$entry + ['staff_id' => $this->clerk->id, 'status' => 'present']],
        ])->assertOk();
    }

    public function test_a_correction_survives_the_next_punch_and_is_recounted(): void
    {
        $this->punch('10:00:00', '18:00:00');
        $this->saveSheet(['check_in' => '10:00', 'check_out' => '19:30']);
        $this->assertSame(90, $this->day()->overtime_minutes);

        $this->punch('18:10:00');
        $this->assertStringStartsWith('19:30', $this->day()->check_out);
    }

    public function test_saving_the_sheet_unchanged_leaves_the_day_to_the_device(): void
    {
        $this->punch('10:00:00');
        $this->saveSheet(['check_in' => '10:00:00']);

        $this->assertStringStartsWith('18:05', $this->punch('18:05:00')->check_out);
    }

    public function test_punches_that_arrive_late_replace_an_assumed_absence(): void
    {
        $this->artisan('attendance:mark-missing', ['--date' => self::DAY])->assertSuccessful();
        $this->assertSame('absent', $this->day()->status);

        $att = $this->punch('10:00:00', '18:00:00');
        $this->assertSame('present', $att->status);
        $this->assertEquals(1.0, (float) $att->paid_factor);
    }

    public function test_an_absence_marked_by_hand_is_not_replaced(): void
    {
        $this->saveSheet(['status' => 'absent']);

        $this->assertSame('absent', $this->punch('10:00:00', '18:00:00')->status);
    }

    public function test_settings_are_saved_and_checked(): void
    {
        $url = $this->url('');

        $this->actingAs($this->admin)->putJson($url, [
            'late_action' => 'half_day', 'overtime_mode' => 'daily_hours', 'overtime_daily_hours' => 7.5,
            'overtime_min_minutes' => 60, 'overtime_round_minutes' => 30, 'overtime_max_minutes' => null,
            'overtime_all_on_off_days' => true,
        ])->assertOk();
        $fresh = $this->company->fresh();
        $this->assertSame('daily_hours', $fresh->overtime_mode);
        $this->assertNull($fresh->overtime_max_minutes);
        $this->assertTrue($fresh->overtime_all_on_off_days);

        $this->actingAs($this->admin)->putJson($url, ['overtime_mode' => 'sometimes'])->assertStatus(422);
    }

    public function test_a_persons_own_hours_decide_late_and_overtime(): void
    {
        $this->clerk->update(['check_in_time' => '11:00', 'check_out_time' => '19:00']);

        $att = $this->punch('11:24:06', '20:13:54');
        $this->assertSame(15, $att->late_minutes);   // 14m06s past 11:10
        $this->assertSame(60, $att->overtime_minutes); // 1h13m past 19:00
    }

    /** DAY is a Thursday, which is 4. */
    public function test_work_on_their_own_day_off_is_never_late_and_may_all_be_overtime(): void
    {
        $this->clerk->update(['weekly_off_days' => [4, 6]]);
        $this->rules(['late_action' => 'half_day']);

        $att = $this->punch('11:00:00', '14:00:00');
        $this->assertSame('present', $att->status);
        $this->assertSame(0, $att->late_minutes);
        $this->assertSame(0, $att->overtime_minutes, 'the normal rule, until the company says otherwise');

        $this->rules(['overtime_all_on_off_days' => true]);
        $this->assertSame(195, $this->punch('14:15:00')->overtime_minutes);
    }

    public function test_the_absence_sweep_keeps_to_each_persons_days(): void
    {
        $this->clerk->update(['weekly_off_days' => [4]]);
        $this->artisan('attendance:mark-missing', ['--date' => self::DAY])->assertSuccessful();
        $this->assertSame(0, Attendance::count());

        // Saturday: the office is shut, and this person works.
        $this->artisan('attendance:mark-missing', ['--date' => '2026-12-12'])->assertSuccessful();
        $this->assertSame('absent', $this->day()->status);
    }

    public function test_working_days_are_saved_on_the_staff_record(): void
    {
        $url = $this->url("/staff/{$this->clerk->id}");

        $this->actingAs($this->admin)->putJson($url, ['weekly_off_days' => [6, 7]])->assertOk();
        $this->assertSame([6, 7], $this->clerk->fresh()->weekly_off_days);

        $this->actingAs($this->admin)->putJson($url, ['weekly_off_days' => [1, 2, 3, 4, 5, 6, 7]])->assertStatus(422);

        $this->actingAs($this->admin)->putJson($url, ['weekly_off_days' => null])->assertOk();
        $this->assertNull($this->clerk->fresh()->weekly_off_days);
    }
}
