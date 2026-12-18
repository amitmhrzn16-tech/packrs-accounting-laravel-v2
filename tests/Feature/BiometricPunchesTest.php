<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BiometricPunch;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The office punch collector (punch-collector/collector.py) end to end: add a
 * device, sync punches with its token, link a fingerprint user to staff, and
 * attendance is filled in from the punches. Requests are shaped exactly as the
 * collector sends them.
 */
class BiometricPunchesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Staff $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-18 06:00:00', 'UTC')); // 11:45 in Kathmandu
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'biometric@example.test',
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
            $this->company, 'logistics', ['staff', 'attendance'], $this->admin,
        );
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        foreach (['payroll', 'hr', 'attendance', 'staff'] as $module) {
            CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $module], ['enabled' => true]);
        }

        $this->staff = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Shrestha',
            'position' => 'office', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    private function addDevice(): string
    {
        $res = $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->company->id}/biometric/devices", ['name' => 'Front door'])
            ->assertCreated();

        return $res->json('token');
    }

    private function collector(string $token)
    {
        // The collector is a separate program: no session, no cookies.
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    public function test_check_call_with_an_empty_body_accepts_the_token(): void
    {
        $token = $this->addDevice();

        $this->collector($token)->postJson('/api/biometric/sync', [])
            ->assertOk()->assertExactJson(['punches' => []]);
    }

    public function test_a_wrong_or_revoked_token_is_refused_with_401(): void
    {
        $this->collector('bio_nope')->postJson('/api/biometric/sync', [])->assertStatus(401);

        $token = $this->addDevice();
        $id = $this->actingAs($this->admin)->getJson("/api/companies/{$this->company->id}/biometric/devices")->json('data.0.id');
        $this->actingAs($this->admin)->deleteJson("/api/companies/{$this->company->id}/biometric/devices/{$id}")->assertOk();

        $this->collector($token)->postJson('/api/biometric/sync', [])->assertStatus(401);
    }

    public function test_punches_are_stored_old_ones_refused_and_linking_fills_attendance(): void
    {
        $token = $this->addDevice();

        $answer = $this->collector($token)->postJson('/api/biometric/sync', [
            'clock_drift_seconds' => 3,
            'users' => [['user_id' => '7', 'name' => 'SITA'], ['user_id' => '8', 'name' => 'HARI']],
            'punches' => [
                ['user_id' => '7', 'time' => '2026-12-17 09:58:10'],
                ['user_id' => '7', 'time' => '2026-12-17 09:58:40'],   // second press at the reader
                ['user_id' => '7', 'time' => '2026-12-17 18:02:00'],
                ['user_id' => '7', 'time' => '2024-01-05 10:00:00'],   // years-old history
                ['user_id' => '8', 'time' => '2026-12-18 10:05:00'],
            ],
        ])->assertOk()->json('punches');

        $this->assertCount(5, $answer);
        $this->assertNull($answer[3]['id']);
        $this->assertSame(['7', '2026-12-17 09:58:10'], [$answer[0]['user_id'], $answer[0]['time']]);
        $this->assertSame(4, BiometricPunch::count());
        $this->assertSame(0, Attendance::count(), 'nothing is marked before the user is linked');

        // Sending the same punches again changes nothing and returns the same ids.
        $again = $this->collector($token)->postJson('/api/biometric/sync', [
            'punches' => [['user_id' => '7', 'time' => '2026-12-17 09:58:10']],
        ])->json('punches');
        $this->assertSame($answer[0]['id'], $again[0]['id']);
        $this->assertSame(4, BiometricPunch::count());

        // HR links fingerprint user 7 to Sita.
        $users = $this->actingAs($this->admin)->getJson("/api/companies/{$this->company->id}/biometric/users")->assertOk()->json('data');
        $sita = collect($users)->firstWhere('device_user_id', '7');
        $this->assertSame('SITA', $sita['name']);
        $this->assertSame(3, $sita['punches']);

        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$this->company->id}/biometric/users/{$sita['id']}", ['staff_id' => $this->staff->id])
            ->assertOk();

        $att = Attendance::where('staff_id', $this->staff->id)->firstOrFail();
        $this->assertSame('2026-12-17', $att->date->toDateString());
        $this->assertSame('present', $att->status);
        $this->assertSame('biometric', $att->source);
        $this->assertStringStartsWith('09:58', (string) $att->check_in);
        $this->assertStringStartsWith('18:02', (string) $att->check_out);
        $this->assertEquals(8.06, (float) $att->hours);

        // A later punch from a linked user goes straight to attendance.
        $this->collector($token)->postJson('/api/biometric/sync', [
            'punches' => [['user_id' => '7', 'time' => '2026-12-18 10:01:00']],
        ])->assertOk();
        $this->assertSame(2, Attendance::where('staff_id', $this->staff->id)->count());

        // Unlinking takes back what the device marked.
        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$this->company->id}/biometric/users/{$sita['id']}", ['staff_id' => null])
            ->assertOk();
        $this->assertSame(0, Attendance::where('staff_id', $this->staff->id)->count());
    }

    public function test_a_day_hr_marked_by_hand_is_never_overwritten(): void
    {
        Attendance::create([
            'company_id' => $this->company->id, 'staff_id' => $this->staff->id, 'date' => '2026-12-17',
            'status' => 'leave', 'paid_factor' => 1, 'notes' => 'Approved leave',
        ]);
        $token = $this->addDevice();
        $this->collector($token)->postJson('/api/biometric/sync', [
            'users' => [['user_id' => '7', 'name' => 'SITA']],
        ])->assertOk();
        $userId = $this->actingAs($this->admin)->getJson("/api/companies/{$this->company->id}/biometric/users")->json('data.0.id');
        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$this->company->id}/biometric/users/{$userId}", ['staff_id' => $this->staff->id]);

        $this->collector($token)->postJson('/api/biometric/sync', [
            'punches' => [['user_id' => '7', 'time' => '2026-12-17 10:00:00']],
        ])->assertOk();

        $att = Attendance::where('staff_id', $this->staff->id)->sole();
        $this->assertSame('leave', $att->status);
        $this->assertNull($att->source);
    }

    public function test_footage_is_stored_privately_and_served_to_hr(): void
    {
        Storage::fake('local');
        $token = $this->addDevice();
        $id = $this->collector($token)->postJson('/api/biometric/sync', [
            'punches' => [['user_id' => '7', 'time' => '2026-12-18 10:00:00'], ['user_id' => '8', 'time' => '2026-12-18 10:02:00']],
        ])->json('punches');

        $this->collector($token)->post("/api/biometric/punches/{$id[0]['id']}/media", [
            'photo' => UploadedFile::fake()->image('photo.jpg'),
            'clip' => UploadedFile::fake()->create('clip.mp4', 200, 'video/mp4'),
        ])->assertOk();
        $this->collector($token)->post("/api/biometric/punches/{$id[1]['id']}/media", [
            'missing_reason' => 'No camera is set up.',
        ])->assertOk();

        $list = $this->actingAs($this->admin)->getJson("/api/companies/{$this->company->id}/biometric/punches")->assertOk()->json('data');
        $withPhoto = collect($list)->firstWhere('id', $id[0]['id']);
        $this->assertTrue($withPhoto['has_photo']);
        $this->assertTrue($withPhoto['has_clip']);
        $this->assertArrayNotHasKey('photo_path', $withPhoto);
        $this->assertSame('No camera is set up.', collect($list)->firstWhere('id', $id[1]['id'])['media_missing_reason']);

        $this->actingAs($this->admin)->get("/api/companies/{$this->company->id}/biometric/punches/{$id[0]['id']}/photo")->assertOk();
        $this->actingAs($this->admin)->get("/api/companies/{$this->company->id}/biometric/punches/{$id[1]['id']}/photo")->assertNotFound();
    }
}
