<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Staff;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The two data migrations: the office pin, and the historical clock.
 *
 * Both reach into live rows, so what matters as much as what they change is
 * what they leave alone — a vendor's company must not inherit the courier's
 * office, and a time somebody typed by hand must not be rewritten.
 */
class OfficePinAndRestampTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 27.718339;

    private const LNG = 85.337424;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = User::create([
            'name' => 'Owner', 'email' => 'pin-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
    }

    private function company(string $name, array $attributes = []): Company
    {
        return Company::create($attributes + [
            'name' => $name,
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->owner->id,
        ]);
    }

    private function officeStaff(Company $company, string $name = 'Clerk'): Staff
    {
        return Staff::create([
            'company_id' => $company->id, 'name' => $name,
            'position' => 'accountant', 'is_active' => true,
            'requires_office_checkin' => true, 'created_by' => $this->owner->id,
        ]);
    }

    /** Re-run the two data migrations over whatever the test has set up. */
    private function runDataMigrations(): void
    {
        foreach ([
            '2026_09_29_000005_set_the_office_pin',
            '2026_09_29_000006_restamp_check_times_in_local_time',
        ] as $name) {
            (require database_path("migrations/{$name}.php"))->up();
        }
    }

    // ===================== The pin =====================

    public function test_a_company_with_office_staff_gets_the_pin(): void
    {
        $company = $this->company('Packrs Courier');
        $this->officeStaff($company);

        $this->runDataMigrations();

        $fresh = $company->fresh();
        $this->assertEqualsWithDelta(self::LAT, (float) $fresh->office_lat, 0.000001);
        $this->assertEqualsWithDelta(self::LNG, (float) $fresh->office_lng, 0.000001);
    }

    /** A vendor's own books are not the courier's office. */
    public function test_a_vendor_portal_company_is_left_without_a_pin(): void
    {
        $courier = $this->company('Packrs Courier');
        $portal = $this->company('ABC Traders Portal');
        $this->officeStaff($portal, 'Their Clerk');

        Vendor::create([
            'company_id' => $courier->id,
            'name' => 'ABC Traders',
            'portal_company_id' => $portal->id,
            'is_active' => true,
            'created_by' => $this->owner->id,
        ]);

        $this->runDataMigrations();

        $this->assertNull($portal->fresh()->office_lat);
    }

    /** No office staff, no need for an office. */
    public function test_a_company_of_only_riders_is_left_alone(): void
    {
        $company = $this->company('Riders Only');
        Staff::create([
            'company_id' => $company->id, 'name' => 'Ram', 'position' => 'rider',
            'is_active' => true, 'requires_office_checkin' => false,
            'created_by' => $this->owner->id,
        ]);

        $this->runDataMigrations();

        $this->assertNull($company->fresh()->office_lat);
    }

    /** A pin somebody already set is theirs, not ours to replace. */
    public function test_an_existing_pin_is_never_overwritten(): void
    {
        $company = $this->company('Already Pinned');
        $this->officeStaff($company);
        $company->forceFill(['office_lat' => 27.5, 'office_lng' => 85.1])->save();

        $this->runDataMigrations();

        $this->assertEqualsWithDelta(27.5, (float) $company->fresh()->office_lat, 0.000001);
    }

    // ===================== The historical clock =====================

    public function test_a_utc_stamped_time_is_put_back_on_the_local_clock(): void
    {
        $company = $this->company('Packrs Courier');
        $staff = $this->officeStaff($company);

        // What the old code wrote: the instant is right, the clock time is UTC.
        $att = Attendance::create([
            'company_id' => $company->id, 'staff_id' => $staff->id,
            'date' => '2026-09-20', 'status' => 'present', 'paid_factor' => 1,
        ]);
        DB::table('attendances')->where('id', $att->id)->update([
            'checked_in_at' => '2026-09-20 04:15:00',
            'check_in' => '04:15:00',
            'checked_out_at' => '2026-09-20 12:15:00',
            'check_out' => '12:15:00',
        ]);

        $this->runDataMigrations();

        $fixed = Attendance::find($att->id);
        // 04:15 UTC is 10:00 in Kathmandu, which is when they actually arrived.
        $this->assertSame('10:00', substr((string) $fixed->check_in, 0, 5));
        $this->assertSame('18:00', substr((string) $fixed->check_out, 0, 5));
    }

    /** Running it twice must not move anything a second time. */
    public function test_the_restamp_is_safe_to_repeat(): void
    {
        $company = $this->company('Packrs Courier');
        $staff = $this->officeStaff($company);

        $att = Attendance::create([
            'company_id' => $company->id, 'staff_id' => $staff->id,
            'date' => '2026-09-20', 'status' => 'present', 'paid_factor' => 1,
        ]);
        DB::table('attendances')->where('id', $att->id)->update([
            'checked_in_at' => '2026-09-20 04:15:00',
            'check_in' => '04:15:00',
        ]);

        $this->runDataMigrations();
        $once = Attendance::find($att->id)->check_in;
        $this->runDataMigrations();

        $this->assertSame($once, Attendance::find($att->id)->check_in);
    }

    /** A time an admin typed has no instant behind it, and is left as typed. */
    public function test_a_hand_entered_time_is_not_rewritten(): void
    {
        $company = $this->company('Packrs Courier');
        $staff = $this->officeStaff($company);

        $att = Attendance::create([
            'company_id' => $company->id, 'staff_id' => $staff->id,
            'date' => '2026-09-20', 'status' => 'present', 'paid_factor' => 1,
        ]);
        DB::table('attendances')->where('id', $att->id)->update([
            'checked_in_at' => null,
            'check_in' => '09:30:00',
        ]);

        $this->runDataMigrations();

        $this->assertSame('09:30', substr((string) Attendance::find($att->id)->check_in, 0, 5));
    }

    /** A company on another clock is restamped against its own. */
    public function test_each_company_is_restamped_on_its_own_clock(): void
    {
        $company = $this->company('London Books', ['timezone' => 'Europe/London']);
        $staff = $this->officeStaff($company);

        $att = Attendance::create([
            'company_id' => $company->id, 'staff_id' => $staff->id,
            'date' => '2026-09-20', 'status' => 'present', 'paid_factor' => 1,
        ]);
        DB::table('attendances')->where('id', $att->id)->update([
            'checked_in_at' => '2026-09-20 08:00:00',
            'check_in' => '08:00:00',
        ]);

        $this->runDataMigrations();

        // September in London is BST, so 08:00 UTC is 09:00 locally.
        $this->assertSame('09:00', substr((string) Attendance::find($att->id)->check_in, 0, 5));
    }

    /** The day a row belongs to is deliberately not moved. */
    public function test_the_date_column_is_left_untouched(): void
    {
        $company = $this->company('Packrs Courier');
        $staff = $this->officeStaff($company);

        $att = Attendance::create([
            'company_id' => $company->id, 'staff_id' => $staff->id,
            'date' => '2026-09-20', 'status' => 'present', 'paid_factor' => 1,
        ]);
        DB::table('attendances')->where('id', $att->id)->update([
            'checked_in_at' => '2026-09-20 23:00:00',
            'check_in' => '23:00:00',
        ]);

        $this->runDataMigrations();

        $this->assertSame('2026-09-20', Carbon::parse(Attendance::find($att->id)->date)->toDateString());
    }
}
