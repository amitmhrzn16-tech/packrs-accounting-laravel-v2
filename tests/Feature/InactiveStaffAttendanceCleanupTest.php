<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BiometricPunch;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\EntryLog;
use App\Models\RiderLocationPing;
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
 * Settings → "Clear attendance and punches for inactive staff and riders".
 *
 * Off by default. When on, inactive people drop out of the attendance and
 * punch lists, their punches stop making attendance, and attendance after
 * their last working day is removed when they are made inactive — into
 * Deleted Entries, from where it can be restored.
 */
class InactiveStaffAttendanceCleanupTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Staff $rider;

    private Staff $office;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-21 06:00:00', 'UTC')); // 11:45 in Kathmandu
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'inactive-cleanup@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
            'timezone' => 'Asia/Kathmandu',
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['staff', 'attendance'], $this->admin,
        );
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        foreach (['payroll', 'hr', 'attendance', 'staff'] as $module) {
            CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $module], ['enabled' => true]);
        }

        $this->rider = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Hari Rider',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
        $this->office = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Office',
            'position' => 'office', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    private function turnOn(bool $on = true): void
    {
        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$this->company->id}", ['clear_inactive_staff_attendance' => $on])
            ->assertOk();
        $this->assertSame($on, (bool) $this->company->fresh()->clear_inactive_staff_attendance);
    }

    private function mark(Staff $staff, string $date, string $source = 'manual'): Attendance
    {
        $att = new Attendance([
            'staff_id' => $staff->id, 'date' => $date, 'status' => 'present', 'paid_factor' => 1,
        ]);
        $att->company_id = $this->company->id;
        $att->source = $source;
        $att->save();

        return $att;
    }

    private function deactivate(Staff $staff, array $extra = []): void
    {
        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$this->company->id}/staff/{$staff->id}", ['is_active' => false] + $extra)
            ->assertOk();
    }

    private function datesFor(Staff $staff): array
    {
        return Attendance::where('staff_id', $staff->id)->get()
            ->map(fn ($a) => $a->date->toDateString())->sort()->values()->all();
    }

    private function listedStaff(string $query = ''): array
    {
        return collect($this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->company->id}/attendance?all=1{$query}")
            ->assertOk()->json('data'))->pluck('staff_id')->unique()->sort()->values()->all();
    }

    public function test_the_setting_is_off_by_default_and_changes_nothing(): void
    {
        $this->assertFalse((bool) $this->company->fresh()->clear_inactive_staff_attendance);

        foreach (['2026-12-18', '2026-12-19', '2026-12-20'] as $d) {
            $this->mark($this->rider, $d);
        }
        $this->deactivate($this->rider, ['left_on' => '2026-12-18']);

        $this->assertSame(['2026-12-18', '2026-12-19', '2026-12-20'], $this->datesFor($this->rider));
        $this->assertContains($this->rider->id, $this->listedStaff());
    }

    public function test_deactivating_removes_only_attendance_after_the_leaving_date(): void
    {
        $this->turnOn();
        foreach (['2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20'] as $d) {
            $this->mark($this->rider, $d);
        }
        $this->mark($this->office, '2026-12-20');

        $this->deactivate($this->rider, ['left_on' => '2026-12-18']);

        $this->assertSame(['2026-12-17', '2026-12-18'], $this->datesFor($this->rider), 'up to the last working day is kept');
        $this->assertSame(['2026-12-20'], $this->datesFor($this->office), 'nobody else is touched');

        $logs = EntryLog::where('module', 'attendance')->where('action', 'deleted')->get();
        $this->assertCount(2, $logs);
        $this->assertStringContainsString('Hari Rider was set to inactive', $logs->first()->notes);
        $this->assertStringContainsString('2026-12-18', $logs->first()->notes);
    }

    public function test_without_a_leaving_date_the_day_they_were_made_inactive_is_the_last_day(): void
    {
        $this->turnOn();
        // A future day can exist from an earlier sync or a mistaken entry.
        foreach (['2026-12-20', '2026-12-21', '2026-12-22'] as $d) {
            $this->mark($this->rider, $d, 'biometric');
        }

        $this->deactivate($this->rider);

        $this->assertSame(['2026-12-20', '2026-12-21'], $this->datesFor($this->rider));
    }

    public function test_removed_attendance_can_be_restored_from_deleted_entries(): void
    {
        $this->turnOn();
        $this->mark($this->rider, '2026-12-18');
        $this->mark($this->rider, '2026-12-19');
        $this->deactivate($this->rider, ['left_on' => '2026-12-18']);
        $this->assertSame(['2026-12-18'], $this->datesFor($this->rider));

        $log = EntryLog::where('module', 'attendance')->where('action', 'deleted')->firstOrFail();
        $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->company->id}/deleted-entries/{$log->id}/restore")
            ->assertOk();

        $this->assertSame(['2026-12-18', '2026-12-19'], $this->datesFor($this->rider));
    }

    public function test_a_day_with_rider_location_history_is_kept(): void
    {
        $this->turnOn();
        $att = $this->mark($this->rider, '2026-12-20');
        RiderLocationPing::create([
            'company_id' => $this->company->id, 'staff_id' => $this->rider->id, 'attendance_id' => $att->id,
            'lat' => 27.7, 'lng' => 85.3, 'recorded_at' => now(),
        ]);

        $this->deactivate($this->rider, ['left_on' => '2026-12-18']);

        $this->assertSame(['2026-12-20'], $this->datesFor($this->rider));
        $this->assertSame(1, RiderLocationPing::count());
    }

    public function test_the_attendance_list_leaves_inactive_people_out_but_one_persons_history_still_shows(): void
    {
        $this->mark($this->rider, '2026-12-18');
        $this->mark($this->office, '2026-12-18');
        $this->deactivate($this->rider);

        $this->assertSame(collect([$this->rider->id, $this->office->id])->sort()->values()->all(), $this->listedStaff());

        $this->turnOn();
        $this->assertSame([$this->office->id], $this->listedStaff());
        $this->assertSame([$this->rider->id], $this->listedStaff("&staff_id={$this->rider->id}"));
        $this->assertCount(2, $this->listedStaff('&include_inactive=1'));

        // Reactivating brings them straight back.
        $this->rider->fresh()->update(['is_active' => true]);
        $this->assertCount(2, $this->listedStaff());
    }

    public function test_the_punch_list_leaves_inactive_people_out_and_keeps_unlinked_punches(): void
    {
        $token = $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->company->id}/biometric/devices", ['name' => 'Front door'])
            ->assertCreated()->json('token');
        $deviceId = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->company->id}/biometric/devices")->json('data.0.id');

        foreach ([[$this->rider, '7'], [$this->office, '8'], [null, '9']] as [$staff, $userId]) {
            $punch = new BiometricPunch([
                'company_id' => $this->company->id, 'device_id' => $deviceId, 'device_user_id' => $userId,
                'punched_at' => '2026-12-20 09:58:00', 'staff_id' => $staff?->id,
            ]);
            $punch->save();
        }
        $this->assertNotEmpty($token);

        $this->rider->update(['is_active' => false]);
        $list = fn (string $q = '') => collect($this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->company->id}/biometric/punches?per_page=50{$q}")
            ->assertOk()->json('data'))->pluck('device_user_id')->sort()->values()->all();

        $this->assertSame(['7', '8', '9'], $list());

        $this->turnOn();
        $this->assertSame(['8', '9'], $list());
        $this->assertSame(['7'], $list("&staff_id={$this->rider->id}"));
        $this->assertSame(['7', '8', '9'], $list('&include_inactive=1'));
        $this->assertSame(3, BiometricPunch::count(), 'punches are never deleted');
    }

    public function test_punches_from_an_inactive_person_make_no_attendance_when_on(): void
    {
        $token = $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->company->id}/biometric/devices", ['name' => 'Front door'])
            ->assertCreated()->json('token');
        $sync = function (string $time) use ($token) {
            $this->app['auth']->forgetGuards();
            $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
                ->postJson('/api/biometric/sync', [
                    'users' => [['user_id' => '7', 'name' => 'HARI']],
                    'punches' => [['user_id' => '7', 'time' => $time]],
                ])->assertOk();
        };

        $sync('2026-12-19 09:58:00');
        $userId = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->company->id}/biometric/users")->json('data.0.id');
        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$this->company->id}/biometric/users/{$userId}", ['staff_id' => $this->rider->id])
            ->assertOk();
        $this->assertSame(['2026-12-19'], $this->datesFor($this->rider));

        $this->rider->update(['is_active' => false]);

        // Off: the device still writes for them, as before.
        $sync('2026-12-20 09:58:00');
        $this->assertSame(['2026-12-19', '2026-12-20'], $this->datesFor($this->rider));

        // On: the punch is stored, but no attendance comes of it.
        $this->turnOn();
        $sync('2026-12-21 09:58:00');
        $this->assertSame(['2026-12-19', '2026-12-20'], $this->datesFor($this->rider));
        $this->assertSame(3, BiometricPunch::where('staff_id', $this->rider->id)->count());
    }
}
