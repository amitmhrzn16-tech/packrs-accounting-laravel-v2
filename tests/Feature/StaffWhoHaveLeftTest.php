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
 * Somebody who has left comes off the attendance sheet, from the day after.
 *
 * `is_active` already did the first half of this, and it is the wrong lever for
 * it in one specific way: it has no date. Deactivating somebody who left on the
 * 20th took them off every sheet at once, including the first nineteen days
 * they actually worked — days that may not be marked yet, and that nobody can
 * go back and mark once the name has gone from the sheet. So the choice was
 * between a sheet listing people who left months ago and a sheet that cannot be
 * completed for the month they left in.
 *
 * `left_on` is the last working day. They are on that day's sheet and every
 * earlier one, and on none after it.
 *
 * It stays separate from `is_active`, which keeps its own job — stopping a
 * login, hiding somebody from the staff list and from new pickers. Somebody
 * working out their notice is still active and has a leaving date; somebody
 * suspended is inactive and has none; somebody who left last month and is
 * still owed a final payment is both active and gone.
 */
class StaffWhoHaveLeftTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Staff $here;

    private Staff $leaver;

    /** The leaver's last working day. */
    private string $lastDay = '2026-09-20';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'staff-left@example.test',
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
            $this->company, 'logistics', ['staff', 'attendance'], $this->admin,
        );

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);

        foreach (['payroll', 'hr', 'attendance', 'staff'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        $this->here = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Bahadur',
            'position' => 'rider', 'salary' => 20000, 'join_date' => '2026-01-01',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        // Still active, because a final payment may be owed. Just gone.
        $this->leaver = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Rai',
            'position' => 'rider', 'salary' => 18000, 'join_date' => '2026-01-01',
            'left_on' => $this->lastDay,
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    private function base(): string
    {
        return "/api/companies/{$this->company->id}";
    }

    /** @return array<int, string> the names the staff picker offers */
    private function optionsOn(?string $asOf): array
    {
        $res = $this->actingAs($this->admin)
            ->getJson($this->base().'/staff/options'.($asOf ? "?as_of={$asOf}" : ''))
            ->assertOk();

        return array_column($res->json('data'), 'name');
    }

    // ── The sheet's own list ────────────────────────────────────────────────

    public function test_a_leaver_is_off_the_sheet_the_day_after_their_last(): void
    {
        $this->assertNotContains('Sita Rai', $this->optionsOn('2026-09-21'));
    }

    /** Their last working day is a day they worked. */
    public function test_a_leaver_is_on_their_own_last_day(): void
    {
        $this->assertContains('Sita Rai', $this->optionsOn($this->lastDay));
    }

    /**
     * And on every day before it.
     *
     * This is the half `is_active` could not do: the month somebody left in has
     * to stay completable, and it cannot be if the name disappears from it.
     */
    public function test_a_leaver_is_on_the_earlier_days_of_the_month_they_left(): void
    {
        $this->assertContains('Sita Rai', $this->optionsOn('2026-09-01'));
        $this->assertContains('Sita Rai', $this->optionsOn('2026-09-19'));
    }

    public function test_somebody_still_here_is_on_every_sheet(): void
    {
        foreach (['2026-09-01', $this->lastDay, '2026-12-31'] as $day) {
            $this->assertContains('Ram Bahadur', $this->optionsOn($day));
        }
    }

    /**
     * Asking no date gets the old answer.
     *
     * The picker is used by salary, advances, collections and more, and none of
     * those are about a day. A leaving date that quietly removed somebody from
     * all of them would stop a final salary payment being recorded against the
     * person it is owed to.
     */
    public function test_without_a_date_nothing_changes(): void
    {
        $names = $this->optionsOn(null);

        $this->assertContains('Ram Bahadur', $names);
        $this->assertContains('Sita Rai', $names);
    }

    /** Deactivating still works, and still wins on every date. */
    public function test_an_inactive_leaver_is_off_the_sheet_entirely(): void
    {
        $this->leaver->update(['is_active' => false]);

        $this->assertNotContains('Sita Rai', $this->optionsOn('2026-09-01'));
        $this->assertNotContains('Sita Rai', $this->optionsOn($this->lastDay));
    }

    /**
     * The picker says who, never why.
     *
     * It is readable by anyone holding Advances or Collections, deliberately
     * without the Staff module, and what it serves is pinned by
     * StaffPickerAccessTest — a leaving date is employment history those users
     * were not given. `as_of` is how the date reaches the answer: it decides
     * which rows come back, and discloses nothing about the ones that did not.
     */
    public function test_the_picker_does_not_disclose_the_leaving_date(): void
    {
        $row = collect($this->actingAs($this->admin)
            ->getJson($this->base().'/staff/options')
            ->assertOk()
            ->json('data'))
            ->firstWhere('name', 'Sita Rai');

        $this->assertArrayNotHasKey('left_on', $row);
    }

    /** The staff list does serve it, which is where the screen reads it from. */
    public function test_the_staff_list_serves_the_leaving_date(): void
    {
        $row = collect($this->actingAs($this->admin)
            ->getJson($this->base().'/staff?include_inactive=1&per_page=100')
            ->assertOk()
            ->json('data'))
            ->firstWhere('name', 'Sita Rai');

        $this->assertStringStartsWith($this->lastDay, (string) $row['left_on']);
    }

    // ── Marking ─────────────────────────────────────────────────────────────

    private function mark(string $date, Staff $staff)
    {
        return $this->actingAs($this->admin)->postJson($this->base().'/attendance/bulk', [
            'date' => $date,
            'entries' => [['staff_id' => (string) $staff->id, 'status' => 'present']],
        ]);
    }

    public function test_a_leaver_cannot_be_marked_after_their_last_day(): void
    {
        $res = $this->mark('2026-09-21', $this->leaver)->assertStatus(422);

        $this->assertStringContainsString('Sita Rai', $res->json('message'));
        $this->assertStringContainsString('2026-09-21', $res->json('message'));
        $this->assertSame([$this->leaver->id], $res->json('departed_staff_ids'));
        $this->assertSame(0, Attendance::where('company_id', $this->company->id)->count());
    }

    /**
     * The point of the date, not just of the flag.
     *
     * A stale page or a queued request must not be able to write a day that is
     * not theirs — and the day being marked is what decides it, never today.
     */
    public function test_a_leaver_can_still_be_marked_for_a_day_they_worked(): void
    {
        $this->mark($this->lastDay, $this->leaver)->assertOk();
        $this->mark('2026-09-19', $this->leaver)->assertOk();

        $this->assertSame(2, Attendance::where('staff_id', $this->leaver->id)->count());
    }

    /** One departed name stops the batch; nothing half-lands. */
    public function test_one_departed_name_refuses_the_whole_batch(): void
    {
        $this->actingAs($this->admin)->postJson($this->base().'/attendance/bulk', [
            'date' => '2026-09-21',
            'entries' => [
                ['staff_id' => (string) $this->here->id, 'status' => 'present'],
                ['staff_id' => (string) $this->leaver->id, 'status' => 'present'],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, Attendance::where('company_id', $this->company->id)->count());
    }

    // ── The record ──────────────────────────────────────────────────────────

    /** @return array<int, string> the names in a month's summary */
    private function summaryFor(string $month): array
    {
        return array_column(
            $this->actingAs($this->admin)
                ->getJson($this->base()."/attendance/summary?month={$month}")
                ->assertOk()
                ->json('rows'),
            'staff_name',
        );
    }

    /**
     * A leaver keeps the month they worked.
     *
     * Leaving cannot change what somebody did while they were here, and a
     * summary that quietly rewrites a past month is worse than one showing a
     * name nobody recognises.
     */
    public function test_a_leaver_still_appears_in_the_month_they_worked(): void
    {
        Attendance::create([
            'company_id' => $this->company->id,
            'staff_id' => $this->leaver->id,
            'date' => '2026-09-10',
            'status' => 'present',
        ]);

        $this->assertContains('Sita Rai', $this->summaryFor('2026-09'));
    }

    /**
     * And drops off the months after it.
     *
     * They were active, so the summary listed them for ever with a row of
     * zeros — a name on October's payroll report for somebody who left in
     * September.
     */
    public function test_a_leaver_is_gone_from_the_months_after_they_left(): void
    {
        $this->assertNotContains('Sita Rai', $this->summaryFor('2026-10'));
        $this->assertContains('Ram Bahadur', $this->summaryFor('2026-10'));
    }

    /**
     * Unless there are rows in it, which there should not be — but if a sheet
     * was filled in before the leaving date was recorded, the record keeps what
     * it has rather than hiding it.
     */
    public function test_rows_in_a_later_month_are_not_hidden(): void
    {
        Attendance::create([
            'company_id' => $this->company->id,
            'staff_id' => $this->leaver->id,
            'date' => '2026-10-02',
            'status' => 'present',
        ]);

        $this->assertContains('Sita Rai', $this->summaryFor('2026-10'));
    }

    // ── Setting it ──────────────────────────────────────────────────────────

    public function test_an_admin_can_record_and_clear_a_leaving_date(): void
    {
        $this->actingAs($this->admin)
            ->putJson($this->base()."/staff/{$this->here->id}", ['left_on' => '2026-11-30'])
            ->assertOk();

        $this->assertSame('2026-11-30', $this->here->fresh()->left_on->toDateString());

        // Cleared again, for somebody who was leaving and then stayed.
        $this->actingAs($this->admin)
            ->putJson($this->base()."/staff/{$this->here->id}", ['left_on' => null])
            ->assertOk();

        $this->assertNull($this->here->fresh()->left_on);
    }

    /** A leaving date before the joining date would hide somebody from every sheet. */
    public function test_a_new_staff_member_cannot_leave_before_they_joined(): void
    {
        $this->actingAs($this->admin)
            ->postJson($this->base().'/staff', [
                'name' => 'Hari Thapa',
                'position' => 'rider',
                'join_date' => '2026-05-01',
                'left_on' => '2026-04-30',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('left_on');
    }

    /** A notice period is not a departure: a future date changes nothing today. */
    public function test_a_leaving_date_still_to_come_keeps_somebody_on_the_sheet(): void
    {
        $this->here->update(['left_on' => '2026-12-31']);

        $this->assertContains('Ram Bahadur', $this->optionsOn('2026-10-06'));
        $this->mark('2026-10-06', $this->here)->assertOk();
    }

    // ── The rider's own app ─────────────────────────────────────────────────

    /**
     * The same rule from the other side.
     *
     * A leaver whose login has not been turned off yet would otherwise keep
     * opening days on their own — and a day the admin sheet cannot show is a
     * day nobody will ever correct.
     */
    private function asRider(Staff $staff): self
    {
        $staff->update(['can_login' => true, 'password' => 'RiderPass!234']);

        return $this->withHeader(
            'Authorization', 'Bearer '.$staff->fresh()->createToken('Packrs Mobile')->plainTextToken,
        );
    }

    public function test_a_rider_past_their_last_day_cannot_check_in(): void
    {
        $this->leaver->update(['left_on' => now()->subDay()->toDateString()]);

        $res = $this->asRider($this->leaver)
            ->postJson('/api/rider/attendance/check-in', ['lat' => 27.7, 'lng' => 85.3])
            ->assertStatus(422);

        $this->assertTrue($res->json('has_left'));
        $this->assertStringContainsString('last working day', $res->json('message'));
    }

    public function test_a_rider_can_still_check_in_on_their_last_day(): void
    {
        $this->leaver->update(['left_on' => now()->toDateString()]);

        $this->asRider($this->leaver)
            ->postJson('/api/rider/attendance/check-in', ['lat' => 27.7, 'lng' => 85.3])
            ->assertOk();
    }

    /** A location fix opens today's attendance by itself, so it is the same door. */
    public function test_a_departed_riders_location_fix_does_not_open_a_day(): void
    {
        $this->leaver->update(['left_on' => now()->subDay()->toDateString()]);

        $this->asRider($this->leaver)
            ->postJson('/api/rider/attendance/location', ['lat' => 27.7, 'lng' => 85.3])
            ->assertStatus(422);

        $this->assertSame(0, Attendance::where('staff_id', $this->leaver->id)->count());
    }

    public function test_a_rider_who_is_still_here_is_unaffected(): void
    {
        $this->asRider($this->here)
            ->postJson('/api/rider/attendance/check-in', ['lat' => 27.7, 'lng' => 85.3])
            ->assertOk();
    }
}
