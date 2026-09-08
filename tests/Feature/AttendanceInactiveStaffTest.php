<?php

namespace Tests\Feature;

use App\Models\Attendance;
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
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Who may be marked on an attendance sheet.
 *
 * Deactivating a staff member takes them off it — the screen stops listing them
 * and the summary stops counting them. The endpoint did neither, so a stale
 * page, a queued request or a direct call still wrote rows for somebody who had
 * gone: recorded, and then hidden by the summary, which is the worst of both.
 *
 * And it accepted any staff id in the table, not only this company's.
 */
class AttendanceInactiveStaffTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $other;

    private User $admin;

    private Staff $active;

    private Staff $former;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'attendance-active@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->value('id');

        $this->company = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => $npr, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);

        $this->other = Company::create([
            'name' => 'Kumari Express', 'base_currency_id' => $npr, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['staff', 'attendance'], $this->admin,
        );

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);

        // The attendance routes live inside the payroll group.
        foreach (['payroll', 'hr', 'attendance', 'staff'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        $this->active = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Bahadur',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $this->former = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Rai',
            'position' => 'rider', 'is_active' => false, 'created_by' => $this->admin->id,
        ]);
    }

    private function mark(array $staffIds)
    {
        return $this->actingAs($this->admin)->postJson(
            "/api/companies/{$this->company->id}/attendance/bulk",
            [
                'date' => '2026-09-09',
                'entries' => array_map(
                    fn ($id) => ['staff_id' => (string) $id, 'status' => 'present'],
                    $staffIds,
                ),
            ],
        );
    }

    public function test_an_active_rider_can_be_marked(): void
    {
        $this->mark([$this->active->id])->assertOk();

        $this->assertSame(1, Attendance::where('company_id', $this->company->id)->count());
    }

    /** The whole point: off the sheet means off the sheet. */
    public function test_an_inactive_rider_cannot_be_marked(): void
    {
        $res = $this->mark([$this->former->id])->assertStatus(422);

        $this->assertStringContainsString('Sita Rai', $res->json('message'));
        $this->assertSame([$this->former->id], $res->json('inactive_staff_ids'));
        $this->assertSame(0, Attendance::where('company_id', $this->company->id)->count());
    }

    /** One inactive name in the batch stops the batch; nothing half-lands. */
    public function test_one_inactive_name_refuses_the_whole_batch(): void
    {
        $this->mark([$this->active->id, $this->former->id])->assertStatus(422);

        $this->assertSame(0, Attendance::where('company_id', $this->company->id)->count());
    }

    /** Reactivating puts them back on it. */
    public function test_reactivating_lets_them_be_marked_again(): void
    {
        $this->mark([$this->former->id])->assertStatus(422);

        $this->former->forceFill(['is_active' => true])->save();

        $this->mark([$this->former->id])->assertOk();
    }

    /**
     * Another company's employee is not this company's to mark. `exists:staff,id`
     * accepted any id in the table, and the row was then written with this
     * company_id and that staff_id — a record in one set of books pointing at
     * somebody else's employee, whose name the list would then display.
     */
    public function test_another_companys_staff_cannot_be_marked(): void
    {
        $theirs = Staff::create([
            'company_id' => $this->other->id, 'name' => 'Hari Thapa',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $this->mark([$theirs->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('entries.0.staff_id');

        $this->assertSame(0, Attendance::where('company_id', $this->company->id)->count());
    }
}
