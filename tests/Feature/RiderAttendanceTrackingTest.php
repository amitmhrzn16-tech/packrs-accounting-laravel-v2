<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use App\Services\Hr\OfficeAttendanceRules;
use App\Support\GeoDistance;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Rider auto location tracking (no manual check-in/out): the first GPS fix of
 * the day opens attendance, distance accumulates on the shared row, and the
 * admin realtime feed surfaces every active rider/staff.
 */
class RiderAttendanceTrackingTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Staff $staff;

    private User $admin;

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
            'name' => 'Rider Co',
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

        $this->staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Ravi Rider',
            'email' => 'ravi@example.test',
            'phone' => '9812345678',
            'position' => 'rider',
            'is_active' => true,
            'can_login' => true,
            'password' => 'RiderPass!234',
            'created_by' => $this->admin->id,
        ]);
    }

    private function asRider(): self
    {
        $token = $this->staff->createToken('Packrs Mobile')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    public function test_first_ping_auto_opens_attendance_and_accumulates_distance(): void
    {
        $route = [
            ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8, 'recorded_at' => now()->toIso8601String()],
            ['lat' => 27.7180, 'lng' => 85.3250, 'accuracy' => 10, 'recorded_at' => now()->addMinutes(1)->toIso8601String()],
            ['lat' => 27.7205, 'lng' => 85.3280, 'accuracy' => 10, 'recorded_at' => now()->addMinutes(2)->toIso8601String()],
        ];

        $expected =
            GeoDistance::haversineKm(27.7172, 85.3240, 27.7180, 85.3250) +
            GeoDistance::haversineKm(27.7180, 85.3250, 27.7205, 85.3280);

        $resp = $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => $route]);
        $resp->assertOk()->assertJsonPath('accepted', 3);
        $this->assertEqualsWithDelta($expected, (float) $resp->json('distance_km'), 0.001);

        // Attendance was auto-opened for the rider as present.
        $this->assertDatabaseHas('attendances', [
            'staff_id' => $this->staff->id,
            'company_id' => $this->company->id,
            'status' => 'present',
        ]);
        $this->assertDatabaseCount('rider_location_pings', 3);
    }

    public function test_poor_accuracy_and_teleport_fixes_do_not_credit_distance(): void
    {
        $resp = $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => [
            ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8],
            // Poor accuracy fix — dropped entirely (not recorded, no credit).
            ['lat' => 27.7180, 'lng' => 85.3250, 'accuracy' => 500],
            // Teleport (~hundreds of km) — glitch, no distance credit.
            ['lat' => 28.5000, 'lng' => 84.0000, 'accuracy' => 5],
        ]]);

        $resp->assertOk();
        $this->assertEqualsWithDelta(0.0, (float) $resp->json('distance_km'), 0.001);
    }

    public function test_low_accuracy_fix_is_dropped_and_does_not_move_marker(): void
    {
        $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => [
            ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8],   // good fix
            ['lat' => 27.9000, 'lng' => 85.5000, 'accuracy' => 800], // noisy fix, far away — must be dropped
        ]])->assertOk();

        // Only the accurate fix is stored; the live marker stays on it, not the
        // noisy one.
        $this->assertDatabaseCount('rider_location_pings', 1);
        $att = Attendance::where('staff_id', $this->staff->id)->firstOrFail();
        $this->assertEqualsWithDelta(27.7172, (float) $att->last_lat, 0.0001);
        $this->assertEqualsWithDelta(85.3240, (float) $att->last_lng, 0.0001);
    }

    public function test_check_in_opens_shift_and_check_out_closes_it(): void
    {
        // Check in — shift opens, tracking active.
        $this->asRider()->postJson('/api/rider/attendance/check-in', [
            'lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8,
        ])->assertOk()
            ->assertJsonPath('checked_in', true)
            ->assertJsonPath('checked_out', false)
            ->assertJsonPath('tracking', true);

        // Fixes accumulate while on shift.
        $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => [
            ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8],
            ['lat' => 27.7205, 'lng' => 85.3280, 'accuracy' => 10],
        ]])->assertOk()->assertJsonPath('accepted', 2);

        // Check out — shift closes, tracking stops.
        $this->asRider()->postJson('/api/rider/attendance/check-out')
            ->assertOk()
            ->assertJsonPath('checked_out', true)
            ->assertJsonPath('tracking', false);

        $this->assertDatabaseHas('attendances', [
            'staff_id' => $this->staff->id,
            'status' => 'present',
        ]);
        $att = Attendance::where('staff_id', $this->staff->id)->firstOrFail();
        $this->assertNotNull($att->checked_out_at);
        $this->assertNotNull($att->check_out);

        // A late fix after check-out is ignored (marker/distance frozen).
        $kmBefore = (float) $att->distance_km;
        $this->asRider()->postJson('/api/rider/attendance/location', [
            'lat' => 27.9000, 'lng' => 85.5000, 'accuracy' => 8,
        ])->assertOk()->assertJsonPath('accepted', 0);
        $this->assertEqualsWithDelta($kmBefore, (float) $att->fresh()->distance_km, 0.001);
    }

    public function test_admin_live_locations_feed_lists_active_riders(): void
    {
        // Rider streams a couple of fixes.
        $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => [
            ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8],
            ['lat' => 27.7205, 'lng' => 85.3280, 'accuracy' => 10],
        ]])->assertOk();

        $adminToken = $this->admin->createToken('web')->plainTextToken;
        $resp = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/companies/{$this->company->id}/live-locations");

        $resp->assertOk();
        $row = collect($resp->json('data'))->firstWhere('staff_id', $this->staff->id);
        $this->assertNotNull($row, 'Rider should appear in the live feed');
        $this->assertSame('Ravi Rider', $row['name']);
        $this->assertTrue($row['is_live']);
        $this->assertGreaterThan(0, (float) $row['distance_km']);
        $this->assertEqualsWithDelta(27.7205, (float) $row['lat'], 0.0001);
    }

    public function test_live_feed_tells_a_stopped_background_phone_from_a_moving_open_app(): void
    {
        // Midday in Kathmandu, so the six minutes below stay on one day.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-25 06:00:00', 'UTC'));

        // App 1.5+: a fix every 30 seconds from the same spot for 6 minutes.
        $start = now()->subMinutes(6);
        $still = [];
        for ($i = 0; $i < 12; $i++) {
            $still[] = ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8,
                'recorded_at' => $start->copy()->addSeconds($i * 30)->toIso8601String()];
        }
        $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => $still])->assertOk();

        $row = $this->liveRow();
        $this->assertSame('stopped', $row['motion']);
        $this->assertSame('background', $row['tracker']);
        $this->assertNotNull($row['stopped_since']);

        // Older app: a fix every second while it drives along a road.
        $t = now()->subSeconds(20);
        $drive = [];
        for ($i = 0; $i < 12; $i++) {
            $drive[] = ['lat' => 27.7180 + $i * 0.00008, 'lng' => 85.3250, 'accuracy' => 8,
                'recorded_at' => $t->copy()->addSeconds($i)->toIso8601String()];
        }
        $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => $drive])->assertOk();

        $row = $this->liveRow();
        $this->assertSame('moving', $row['motion']);
        $this->assertSame('app_open', $row['tracker']);
        $this->assertNull($row['stopped_since']);
    }

    private function liveRow(): array
    {
        $adminToken = $this->admin->createToken('web')->plainTextToken;
        $resp = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/companies/{$this->company->id}/live-locations");
        $resp->assertOk();
        $row = collect($resp->json('data'))->firstWhere('staff_id', $this->staff->id);
        $this->assertNotNull($row);

        return $row;
    }

    public function test_tracked_day_syncs_to_hr_attendance_list(): void
    {
        $this->asRider()->postJson('/api/rider/attendance/location', [
            'lat' => 27.7205, 'lng' => 85.3300, 'accuracy' => 10,
        ])->assertOk();

        $adminToken = $this->admin->createToken('web')->plainTextToken;
        $hr = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/companies/{$this->company->id}/attendance");
        $hr->assertOk();

        $row = collect($hr->json('data'))->firstWhere('staff_id', $this->staff->id);
        $this->assertNotNull($row);
        $this->assertSame('present', $row['status']);
        $this->assertNotNull($row['last_lat']);
    }

    public function test_admin_can_fetch_a_riders_location_trail(): void
    {
        $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => [
            ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8],
            ['lat' => 27.7205, 'lng' => 85.3280, 'accuracy' => 10],
            ['lat' => 27.7250, 'lng' => 85.3300, 'accuracy' => 9],
        ]])->assertOk();

        $adminToken = $this->admin->createToken('web')->plainTextToken;
        $resp = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/companies/{$this->company->id}/live-locations/{$this->staff->id}/trail");

        $resp->assertOk()
            ->assertJsonPath('staff.name', 'Ravi Rider')
            ->assertJsonPath('staff.position', 'rider')
            ->assertJsonPath('is_live', true);
        $this->assertCount(3, $resp->json('points'));
        $this->assertGreaterThan(0, (float) $resp->json('distance_km'));
    }

    public function test_trail_returns_404_when_person_has_no_tracking_today(): void
    {
        $other = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Office Otto',
            'position' => 'office',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $adminToken = $this->admin->createToken('web')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/companies/{$this->company->id}/live-locations/{$other->id}/trail")
            ->assertStatus(404);
    }

    public function test_opening_the_app_starts_a_riders_shift_so_tracking_begins(): void
    {
        // The app asks this on every open; "checked in" is what starts streaming.
        $this->asRider()->getJson('/api/rider/attendance/today')
            ->assertOk()
            ->assertJsonPath('checked_in', true)
            ->assertJsonPath('checked_out', false)
            ->assertJsonPath('tracking', true);

        $att = Attendance::where('staff_id', $this->staff->id)->firstOrFail();
        $this->assertSame('present', $att->status);
        $this->assertNotNull($att->checked_in_at);
        $this->assertNotNull($att->check_in);

        // Opening it again the same day does not open a second day.
        $this->asRider()->getJson('/api/rider/attendance/today')->assertOk()
            ->assertJsonPath('attendance_id', $att->id);
        $this->assertSame(1, Attendance::where('staff_id', $this->staff->id)->count());

        // And the fixes that follow put the rider on the admin map.
        $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => [
            ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8],
        ]])->assertOk()->assertJsonPath('accepted', 1);

        $adminToken = $this->admin->createToken('web')->plainTextToken;
        $row = collect($this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/companies/{$this->company->id}/live-locations")
            ->assertOk()->json('data'))->firstWhere('staff_id', $this->staff->id);
        $this->assertNotNull($row);
        $this->assertTrue($row['is_live']);
    }

    public function test_opening_the_app_after_check_out_does_not_restart_tracking(): void
    {
        $this->asRider()->postJson('/api/rider/attendance/check-in', [
            'lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8,
        ])->assertOk();
        $this->asRider()->postJson('/api/rider/attendance/check-out')->assertOk();

        $this->asRider()->getJson('/api/rider/attendance/today')
            ->assertOk()
            ->assertJsonPath('checked_out', true)
            ->assertJsonPath('tracking', false);
    }

    public function test_opening_the_app_leaves_a_day_the_office_already_marked(): void
    {
        // Today on the company's own clock, as the app reads it: the company's
        // timezone comes from the database default, so read it back from there.
        $today = OfficeAttendanceRules::for($this->company->fresh())->now()->toDateString();
        Attendance::create([
            'company_id' => $this->company->id,
            'staff_id' => $this->staff->id,
            'date' => $today,
            'status' => 'leave',
        ]);

        $this->asRider()->getJson('/api/rider/attendance/today')
            ->assertOk()
            ->assertJsonPath('checked_in', false)
            ->assertJsonPath('tracking', false);

        $this->assertSame('leave', Attendance::where('staff_id', $this->staff->id)->firstOrFail()->status);
    }

    public function test_office_staff_are_not_checked_in_by_opening_the_app(): void
    {
        $this->staff->update(['position' => 'accountant', 'requires_office_checkin' => true]);

        $this->asRider()->getJson('/api/rider/attendance/today')
            ->assertOk()
            ->assertJsonPath('checked_in', false)
            ->assertJsonPath('tracking', false);

        $this->assertSame(0, Attendance::where('staff_id', $this->staff->id)->count());
    }

    public function test_a_rider_who_has_left_is_not_checked_in_by_opening_the_app(): void
    {
        $this->staff->update(['left_on' => now()->subDays(3)->toDateString()]);

        $this->asRider()->getJson('/api/rider/attendance/today')
            ->assertOk()
            ->assertJsonPath('checked_in', false);

        $this->assertSame(0, Attendance::where('staff_id', $this->staff->id)->count());
    }

    public function test_fixes_sent_late_from_an_earlier_day_are_not_put_on_today(): void
    {
        // The phone held these through a dead zone and sent them after
        // midnight: the old one is yesterday's route, not today's.
        $resp = $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => [
            ['lat' => 27.7000, 'lng' => 85.3000, 'accuracy' => 8, 'recorded_at' => now()->subDays(2)->toIso8601String()],
            ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8, 'recorded_at' => now()->toIso8601String()],
        ]]);

        $resp->assertOk()->assertJsonPath('accepted', 1);
        $att = Attendance::where('staff_id', $this->staff->id)->firstOrFail();
        $this->assertEqualsWithDelta(27.7172, (float) $att->last_lat, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $att->distance_km, 0.001);
    }

    public function test_a_batch_held_through_a_dead_zone_builds_the_route_in_order(): void
    {
        // Sent together once signal returned, out of order on purpose.
        $t = now()->startOfMinute();
        $this->asRider()->postJson('/api/rider/attendance/location', ['pings' => [
            ['lat' => 27.7205, 'lng' => 85.3280, 'accuracy' => 10, 'recorded_at' => $t->copy()->subMinutes(1)->toIso8601String()],
            ['lat' => 27.7172, 'lng' => 85.3240, 'accuracy' => 8, 'recorded_at' => $t->copy()->subMinutes(3)->toIso8601String()],
            ['lat' => 27.7180, 'lng' => 85.3250, 'accuracy' => 9, 'recorded_at' => $t->copy()->subMinutes(2)->toIso8601String()],
        ]])->assertOk()->assertJsonPath('accepted', 3);

        $att = Attendance::where('staff_id', $this->staff->id)->firstOrFail();
        // The marker sits on the newest fix, not the last one in the request.
        $this->assertEqualsWithDelta(27.7205, (float) $att->last_lat, 0.0001);
        $expected = GeoDistance::haversineKm(27.7172, 85.3240, 27.7180, 85.3250)
            + GeoDistance::haversineKm(27.7180, 85.3250, 27.7205, 85.3280);
        $this->assertEqualsWithDelta($expected, (float) $att->distance_km, 0.001);
    }
}
