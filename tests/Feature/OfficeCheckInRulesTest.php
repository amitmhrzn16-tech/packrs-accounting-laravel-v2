<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Office check-in: at the pin, on time, every working day.
 *
 * Every rule here costs somebody money — a late check-in halves the day through
 * paid_factor, which is what the payroll screen sums — so each one is pinned
 * against the clock and the map rather than trusted to read correctly.
 *
 * The office is at the company pin; the staff member is due in at 10:00 and out
 * at 18:00, with 20 minutes' grace either side.
 */
class OfficeCheckInRulesTest extends TestCase
{
    use RefreshDatabase;

    /** The pin, and a point ~90m away — inside the default 200m radius. */
    private const OFFICE_LAT = 27.7172;

    private const OFFICE_LNG = 85.3240;

    private const NEARBY_LAT = 27.7180;

    private const NEARBY_LNG = 85.3240;

    /**
     * ~400m north: outside the 200m radius on its own, but well inside the
     * circle a wifi-and-cell fix draws around itself.
     */
    private const DOWN_THE_ROAD_LAT = 27.7208;

    private const DOWN_THE_ROAD_LNG = 85.3240;

    /** Roughly 5km away: unambiguously not the office. */
    private const ACROSS_TOWN_LAT = 27.7600;

    private const ACROSS_TOWN_LNG = 85.3240;

    private Company $company;

    private Staff $clerk;

    private Staff $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $owner = User::create([
            'name' => 'Owner', 'email' => 'shift-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $owner->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['payroll', 'staff'], $owner,
        );

        $this->company->forceFill([
            'office_lat' => self::OFFICE_LAT,
            'office_lng' => self::OFFICE_LNG,
            'office_radius_m' => 200,
            'attendance_grace_minutes' => 20,
            'default_check_in_time' => '10:00',
            'default_check_out_time' => '18:00',
            'weekly_off_days' => [6],
            'timezone' => self::TZ,
        ])->save();

        $this->clerk = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Office Clerk', 'position' => 'accountant',
            'is_active' => true, 'requires_office_checkin' => true,
            'created_by' => $owner->id,
        ]);

        $this->rider = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Ram Bahadur', 'position' => 'rider',
            'is_active' => true, 'requires_office_checkin' => false,
            'created_by' => $owner->id,
        ]);
    }

    /** Office-local wall clock — Kathmandu is UTC+05:45, so this matters. */
    private const TZ = 'Asia/Kathmandu';

    private function checkIn(Staff $staff, string $at, ?float $lat, ?float $lng, ?float $accuracy = null)
    {
        Carbon::setTestNow(Carbon::parse($at, self::TZ));
        Sanctum::actingAs($staff, ['*'], 'staff');

        return $this->postJson('/api/rider/attendance/check-in', array_filter([
            'lat' => $lat, 'lng' => $lng, 'accuracy' => $accuracy,
        ], fn ($v) => $v !== null));
    }

    private function checkOut(Staff $staff, string $at)
    {
        Carbon::setTestNow(Carbon::parse($at, self::TZ));
        Sanctum::actingAs($staff, ['*'], 'staff');

        return $this->postJson('/api/rider/attendance/check-out', []);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ===================== The geofence =====================

    public function test_office_staff_check_in_at_the_office(): void
    {
        $this->checkIn($this->clerk, '2026-09-29 09:50', self::NEARBY_LAT, self::NEARBY_LNG)
            ->assertOk();

        $att = Attendance::where('staff_id', $this->clerk->id)->sole();
        $this->assertSame('present', $att->status);
        $this->assertEqualsWithDelta(1.0, (float) $att->paid_factor, 0.001);
    }

    public function test_office_staff_cannot_check_in_from_across_town(): void
    {
        $res = $this->checkIn($this->clerk, '2026-09-29 09:50', self::ACROSS_TOWN_LAT, self::ACROSS_TOWN_LNG)
            ->assertStatus(422);

        // The message says how far off they are, so somebody standing in the
        // wrong place can tell that from a GPS glitch.
        $this->assertGreaterThan(200, $res->json('metres_from_office'));
        $this->assertSame(200, $res->json('allowed_radius_m'));
        $this->assertSame(0, Attendance::where('staff_id', $this->clerk->id)->count());
    }

    /** No location, no check-in — otherwise the rule is opt-out by airplane mode. */
    public function test_office_staff_must_send_a_location(): void
    {
        $this->checkIn($this->clerk, '2026-09-29 09:50', null, null)
            ->assertStatus(422)
            ->assertJson(['requires_location' => true]);

        $this->assertSame(0, Attendance::where('staff_id', $this->clerk->id)->count());
    }

    /**
     * A phone reports a circle, not a point, and indoors that circle is often
     * wider than the geofence. Somebody at their own desk whose handset can
     * only place them within 400m is at the office, and turning them away
     * costs them a day's work over their building's walls.
     */
    public function test_a_vague_fix_is_accepted_when_its_circle_reaches_the_office(): void
    {
        $this->checkIn(
            $this->clerk, '2026-09-29 09:50',
            self::DOWN_THE_ROAD_LAT, self::DOWN_THE_ROAD_LNG, 400,
        )->assertOk();

        $this->assertSame('present', Attendance::where('staff_id', $this->clerk->id)->sole()->status);
    }

    /** The same fix, with nothing said about its precision, is still refused. */
    public function test_the_same_spot_without_an_accuracy_is_still_too_far(): void
    {
        $this->checkIn(
            $this->clerk, '2026-09-29 09:50',
            self::DOWN_THE_ROAD_LAT, self::DOWN_THE_ROAD_LNG,
        )->assertStatus(422);

        $this->assertSame(0, Attendance::where('staff_id', $this->clerk->id)->count());
    }

    /**
     * Tolerance, not exemption. A fix claiming to be accurate to 5km covers
     * half the city, and checking in from home must not become a matter of
     * having a bad signal.
     */
    public function test_a_useless_fix_does_not_buy_its_way_across_town(): void
    {
        $res = $this->checkIn(
            $this->clerk, '2026-09-29 09:50',
            self::ACROSS_TOWN_LAT, self::ACROSS_TOWN_LNG, 5000,
        )->assertStatus(422);

        // Capped, so the refusal stands and says how much was allowed.
        $this->assertSame(1000, $res->json('accuracy_allowance_m'));
        $this->assertSame(5000, $res->json('accuracy_m'));
        $this->assertSame(0, Attendance::where('staff_id', $this->clerk->id)->count());
    }

    /** Riders work wherever the parcels are. */
    public function test_a_rider_checks_in_from_anywhere(): void
    {
        $this->checkIn($this->rider, '2026-09-29 11:30', self::ACROSS_TOWN_LAT, self::ACROSS_TOWN_LNG)
            ->assertOk();

        $att = Attendance::where('staff_id', $this->rider->id)->sole();
        $this->assertSame('present', $att->status);
        $this->assertEqualsWithDelta(1.0, (float) $att->paid_factor, 0.001);
    }

    /** And may still use the office pin, which is offered rather than demanded. */
    public function test_a_rider_may_check_in_at_the_office_too(): void
    {
        $this->checkIn($this->rider, '2026-09-29 09:55', self::NEARBY_LAT, self::NEARBY_LNG)
            ->assertOk();

        $att = Attendance::where('staff_id', $this->rider->id)->sole();
        $this->assertEqualsWithDelta(self::NEARBY_LAT, (float) $att->check_in_lat, 0.0001);
    }

    /** A company that has set no pin geofences nobody: the rule is simply off. */
    public function test_no_pin_means_no_geofence(): void
    {
        $this->company->forceFill(['office_lat' => null, 'office_lng' => null])->save();

        $this->checkIn($this->clerk, '2026-09-29 09:50', self::ACROSS_TOWN_LAT, self::ACROSS_TOWN_LNG)
            ->assertOk();
    }

    // ===================== The clock =====================

    /** Exactly on the grace boundary is not late: 10:20 on a 10:00 start. */
    public function test_arriving_inside_the_grace_is_a_full_day(): void
    {
        $this->checkIn($this->clerk, '2026-09-29 10:20', self::NEARBY_LAT, self::NEARBY_LNG)
            ->assertOk();

        $att = Attendance::where('staff_id', $this->clerk->id)->sole();
        $this->assertSame('present', $att->status);
        $this->assertEqualsWithDelta(1.0, (float) $att->paid_factor, 0.001);
    }

    public function test_arriving_past_the_grace_halves_the_day(): void
    {
        $res = $this->checkIn($this->clerk, '2026-09-29 10:21', self::NEARBY_LAT, self::NEARBY_LNG)
            ->assertOk();

        $this->assertSame(1, $res->json('late_minutes'));

        $att = Attendance::where('staff_id', $this->clerk->id)->sole();
        $this->assertSame('half_day', $att->status);
        $this->assertEqualsWithDelta(0.5, (float) $att->paid_factor, 0.001);
        $this->assertStringContainsString('late', $att->notes);
    }

    /** Their own hours beat the company's when they have them. */
    public function test_a_staff_members_own_shift_time_wins(): void
    {
        $this->clerk->forceFill(['check_in_time' => '07:00'])->save();

        $this->checkIn($this->clerk, '2026-09-29 09:50', self::NEARBY_LAT, self::NEARBY_LNG)
            ->assertOk();

        $att = Attendance::where('staff_id', $this->clerk->id)->sole();
        $this->assertSame('half_day', $att->status);
    }

    /** Nobody is late against a shift nobody set. */
    public function test_without_any_shift_time_nothing_is_late(): void
    {
        $this->company->forceFill([
            'default_check_in_time' => null,
            'default_check_out_time' => null,
        ])->save();

        $this->checkIn($this->clerk, '2026-09-29 16:30', self::NEARBY_LAT, self::NEARBY_LNG)
            ->assertOk();

        $this->assertSame('present', Attendance::where('staff_id', $this->clerk->id)->sole()->status);
    }

    public function test_leaving_early_halves_the_day(): void
    {
        $this->checkIn($this->clerk, '2026-09-29 09:55', self::NEARBY_LAT, self::NEARBY_LNG)->assertOk();

        $res = $this->checkOut($this->clerk, '2026-09-29 17:39')->assertOk();

        $this->assertSame(1, $res->json('early_minutes'));
        $att = Attendance::where('staff_id', $this->clerk->id)->sole();
        $this->assertSame('half_day', $att->status);
        $this->assertEqualsWithDelta(0.5, (float) $att->paid_factor, 0.001);
    }

    /** 17:40 on an 18:00 finish is inside the grace, so the day stands. */
    public function test_leaving_inside_the_grace_keeps_the_full_day(): void
    {
        $this->checkIn($this->clerk, '2026-09-29 09:55', self::NEARBY_LAT, self::NEARBY_LNG)->assertOk();

        $this->checkOut($this->clerk, '2026-09-29 17:40')->assertOk();

        $this->assertSame('present', Attendance::where('staff_id', $this->clerk->id)->sole()->status);
    }

    /** Late in AND early out is still half a day, not a whole one lost. */
    public function test_breaking_both_ends_still_costs_only_half_a_day(): void
    {
        $this->checkIn($this->clerk, '2026-09-29 10:45', self::NEARBY_LAT, self::NEARBY_LNG)->assertOk();
        $this->checkOut($this->clerk, '2026-09-29 16:00')->assertOk();

        $att = Attendance::where('staff_id', $this->clerk->id)->sole();
        $this->assertSame('half_day', $att->status);
        $this->assertEqualsWithDelta(0.5, (float) $att->paid_factor, 0.001);
    }

    /** A rider's hours are their own business; no timing penalty applies. */
    public function test_a_rider_is_never_late_or_early(): void
    {
        $this->checkIn($this->rider, '2026-09-29 13:00', self::ACROSS_TOWN_LAT, self::ACROSS_TOWN_LNG)->assertOk();
        $this->checkOut($this->rider, '2026-09-29 14:00')->assertOk();

        $this->assertSame('present', Attendance::where('staff_id', $this->rider->id)->sole()->status);
    }

    /** Check-out records where the day ended, for riders and office staff alike. */
    public function test_check_out_keeps_its_location(): void
    {
        $this->checkIn($this->rider, '2026-09-29 09:00', self::NEARBY_LAT, self::NEARBY_LNG)->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-09-29 18:00', self::TZ));
        Sanctum::actingAs($this->rider, ['*'], 'staff');
        $this->postJson('/api/rider/attendance/check-out', [
            'lat' => self::ACROSS_TOWN_LAT, 'lng' => self::ACROSS_TOWN_LNG,
        ])->assertOk();

        $att = Attendance::where('staff_id', $this->rider->id)->sole();
        $this->assertEqualsWithDelta(self::ACROSS_TOWN_LAT, (float) $att->check_out_lat, 0.0001);
    }

    // ===================== The nightly sweep =====================

    public function test_the_sweep_marks_a_missing_check_in_absent(): void
    {
        // Tuesday, a working day.
        $this->artisan('attendance:mark-missing', ['--date' => '2026-09-29'])->assertSuccessful();

        $att = Attendance::where('staff_id', $this->clerk->id)->sole();
        $this->assertSame('absent', $att->status);
        $this->assertEqualsWithDelta(0.0, (float) $att->paid_factor, 0.001);

        // Riders are not office staff and are not swept.
        $this->assertSame(0, Attendance::where('staff_id', $this->rider->id)->count());
    }

    public function test_the_sweep_leaves_a_day_that_is_already_marked_alone(): void
    {
        $this->checkIn($this->clerk, '2026-09-29 10:45', self::NEARBY_LAT, self::NEARBY_LNG)->assertOk();

        $this->artisan('attendance:mark-missing', ['--date' => '2026-09-29'])->assertSuccessful();

        // Still the half day they earned, not overwritten with absent.
        $this->assertSame('half_day', Attendance::where('staff_id', $this->clerk->id)->sole()->status);
    }

    /** Nobody is absent on a day the office was shut. */
    public function test_the_sweep_skips_the_weekly_day_off(): void
    {
        // 2026-10-03 is a Saturday, the configured day off.
        $this->artisan('attendance:mark-missing', ['--date' => '2026-10-03'])->assertSuccessful();

        $this->assertSame(0, Attendance::where('staff_id', $this->clerk->id)->count());
    }

    public function test_the_sweep_ignores_staff_who_have_left(): void
    {
        $this->clerk->forceFill(['is_active' => false])->save();

        $this->artisan('attendance:mark-missing', ['--date' => '2026-09-29'])->assertSuccessful();

        $this->assertSame(0, Attendance::where('staff_id', $this->clerk->id)->count());
    }

    /** A dry run reports and writes nothing. */
    public function test_the_sweep_can_be_rehearsed(): void
    {
        $this->artisan('attendance:mark-missing', ['--date' => '2026-09-29', '--dry-run' => true])
            ->assertSuccessful();

        $this->assertSame(0, Attendance::where('staff_id', $this->clerk->id)->count());
    }

    // ===================== The clock people actually read =====================

    /**
     * The defect this suite missed the first time.
     *
     * The app keeps UTC. Somebody walking in at ten in the morning in Kathmandu
     * does so at 04:15 UTC, and a check-in stamped from UTC read 04:15 — a time
     * matching nothing anybody experienced. Worse, measured against a 10:00 due
     * time built in UTC, nobody was late until the middle of the afternoon.
     */
    public function test_the_stamped_time_is_the_clock_on_the_wall(): void
    {
        $this->checkIn($this->clerk, '2026-09-29 09:55', self::NEARBY_LAT, self::NEARBY_LNG)
            ->assertOk();

        $att = Attendance::where('staff_id', $this->clerk->id)->sole();
        $this->assertSame('09:55', substr((string) $att->check_in, 0, 5));
        // The instant behind it is still UTC, which is what a timestamp is for.
        $this->assertSame('04:10', Carbon::parse($att->checked_in_at)->utc()->format('H:i'));
    }

    public function test_the_stamped_check_out_time_is_local_too(): void
    {
        $this->checkIn($this->clerk, '2026-09-29 09:55', self::NEARBY_LAT, self::NEARBY_LNG)->assertOk();
        $this->checkOut($this->clerk, '2026-09-29 18:05')->assertOk();

        $att = Attendance::where('staff_id', $this->clerk->id)->sole();
        $this->assertSame('18:05', substr((string) $att->check_out, 0, 5));
    }

    /** An evening shift belongs to the local day, not to tomorrow in UTC. */
    public function test_an_evening_check_in_lands_on_the_local_day(): void
    {
        // 21:00 in Kathmandu is 15:15 UTC — same day either way — but 05:30 the
        // next morning local is 23:45 UTC the day before, which is the case
        // that used to file a row under yesterday.
        $this->checkIn($this->rider, '2026-09-30 05:30', self::NEARBY_LAT, self::NEARBY_LNG)
            ->assertOk();

        $att = Attendance::where('staff_id', $this->rider->id)->sole();
        $this->assertSame('2026-09-30', Carbon::parse($att->date)->toDateString());
    }

    /** A company on another clock is measured against its own. */
    public function test_another_timezone_is_honoured(): void
    {
        $this->company->forceFill(['timezone' => 'UTC'])->save();

        // 10:21 UTC is past the 10:00 UTC start; the same instant is 16:06 in
        // Kathmandu and would have been late there too, so the discriminating
        // case is one that is late in Kathmandu and punctual in UTC.
        Carbon::setTestNow(Carbon::parse('2026-09-29 09:50', 'UTC'));
        Sanctum::actingAs($this->clerk, ['*'], 'staff');
        $this->postJson('/api/rider/attendance/check-in', [
            'lat' => self::NEARBY_LAT, 'lng' => self::NEARBY_LNG,
        ])->assertOk();

        $this->assertSame('present', Attendance::where('staff_id', $this->clerk->id)->sole()->status);
    }
}
