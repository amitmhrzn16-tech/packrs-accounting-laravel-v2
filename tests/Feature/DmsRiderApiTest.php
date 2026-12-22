<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\DmsRiderLink;
use App\Models\DmsSyncConfig;
use App\Models\Staff;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What the Rider COD check page reads: each rider's day, and the parcels
 * behind it. Reads come from stored rows and never touch the DMS.
 */
class DmsRiderApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $date = '2026-12-15';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = $admin = User::create([
            'name' => 'Admin', 'email' => 'rider-api@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Rider API Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $admin->id,
        ]);

        DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master',
            'dms_password' => 'secret',
            'branch_id' => '1',
            'sync_enabled' => true,
        ]);

        Sanctum::actingAs($admin);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
    }

    private function url(string $path): string
    {
        return "/api/companies/{$this->company->id}/dms-sync/{$path}";
    }

    private function settlement(string $rider, float $cod, float $handed, string $status, ?string $date = null): void
    {
        DmsRiderSettlement::create([
            'company_id' => $this->company->id,
            'date' => $date ?? $this->date,
            'rider_name' => $rider,
            'rider_key' => mb_strtolower($rider),
            'delivered_count' => 2,
            'delivered_cod' => $cod,
            'handed_cash' => $handed,
            'handed_total' => $handed,
            'difference' => $handed - $cod,
            'status' => $status,
        ]);
    }

    private function parcel(string $number, string $riderName, string $riderKey, string $date): void
    {
        DmsRiderAssignment::create([
            'company_id' => $this->company->id,
            'package_number' => $number,
            'rider_name' => $riderName,
            'rider_key' => $riderKey,
            'vendor_name' => 'Girliyapa',
            'cod_amount' => 500,
            'assigned_date' => $date,
            'delivery_date' => $date,
            'is_delivered' => true,
        ]);
    }

    public function test_a_days_riders_come_back_with_totals(): void
    {
        Http::fake();
        $this->settlement('Ravi', 1500, 1200, DmsRiderSettlement::STATUS_SHORT);
        $this->settlement('Hari', 250, 250, DmsRiderSettlement::STATUS_MATCHED);
        $this->settlement('Sita', 400, 400, DmsRiderSettlement::STATUS_MATCHED, '2026-12-14');

        $res = $this->getJson($this->url('rider-settlements').'?from='.$this->date.'&to='.$this->date)->assertOk();

        $res->assertJsonCount(2, 'data');
        $this->assertSame(2, $res->json('totals.riders'));
        $this->assertEquals(1750, $res->json('totals.delivered_cod'));
        $this->assertEquals(1450, $res->json('totals.handed_total'));
        $this->assertEquals(-300, $res->json('totals.difference'));
        $this->assertSame(1, $res->json('totals.short'));
        Http::assertNothingSent();
    }

    public function test_a_riders_parcels_are_found_by_their_key_whatever_the_spelling(): void
    {
        $this->parcel('P-1', 'Ravi  Shrestha', 'ravi shrestha', $this->date);
        $this->parcel('P-2', 'RAVI SHRESTHA', 'ravi shrestha', $this->date);
        $this->parcel('P-3', 'Hari', 'hari', $this->date);
        $this->parcel('P-4', 'Ravi Shrestha', 'ravi shrestha', '2026-12-14');

        $res = $this->getJson($this->url('rider-assignments').'?date='.$this->date.'&rider_key=ravi%20shrestha')->assertOk();

        $this->assertEqualsCanonicalizing(['P-1', 'P-2'], collect($res->json('data'))->pluck('package_number')->all());
    }

    private function grouped(string $number, string $rider, string $group, float $cod, ?string $date, ?string $takenBackOn = null): void
    {
        DmsRiderAssignment::create([
            'company_id' => $this->company->id,
            'package_number' => $number,
            'rider_name' => $rider,
            'rider_key' => mb_strtolower($rider),
            'vendor_name' => 'Girliyapa',
            'status' => $group,
            'cod_amount' => $cod,
            'assigned_date' => $date,
            'is_delivered' => false,
            'cod_group' => $group,
            'taken_back_on' => $takenBackOn,
        ]);
    }

    public function test_a_days_riders_come_back_with_their_parcels_shown_apart(): void
    {
        $this->settlement('Ravi', 1500, 1500, DmsRiderSettlement::STATUS_MATCHED);
        $this->grouped('C-1', 'Ravi', 'cancelled', 700, $this->date);
        $this->grouped('C-OLD', 'Ravi', 'cancelled', 999, '2026-12-01');      // another day
        $this->grouped('P-1', 'Ravi', 'postponed', 1200, '2026-12-01');       // postponed on another day
        $this->grouped('P-2', 'Ravi', 'postponed', 300, $this->date, $this->date); // delivered, then moved back
        $this->grouped('M-1', 'Ravi', 'moved_on', 5000, '2026-12-01');        // status changed: gone
        $this->grouped('O-1', 'Hari', 'online_pay', 450, $this->date);        // no cash that day

        $res = $this->getJson($this->url('rider-settlements').'?from='.$this->date.'&to='.$this->date)->assertOk();

        $ravi = collect($res->json('data'))->firstWhere('rider_name', 'Ravi');
        $this->assertSame(1, $ravi['groups']['cancelled']['count'], 'The other day\'s cancelled parcel is not this day\'s');
        $this->assertEquals(700, $ravi['groups']['cancelled']['amount']);
        $this->assertSame(1, $ravi['groups']['postponed']['count'], 'Only the parcel put in that status on this day');
        $this->assertEquals(300, $ravi['groups']['postponed']['amount']);
        $this->assertSame(['P-2'], collect($ravi['taken_back'])->pluck('package_number')->all());

        $this->assertSame(['Hari'], collect($res->json('others'))->pluck('rider_name')->all());
        $this->assertEquals(450, $res->json('others.0.groups.online_pay.amount'));
        $this->assertEquals(700, $res->json('totals.groups.cancelled.amount'));
        $this->assertSame(0, $res->json('totals.groups.ready_to_deliver.count'));

        // The drop-down: that day's parcels only. Not one postponed on
        // another day, and not one whose status has since changed.
        $list = $this->getJson($this->url('rider-assignments').'?date='.$this->date.'&rider_key=ravi')->assertOk();
        $this->assertEqualsCanonicalizing(['C-1', 'P-2'], collect($list->json('data'))->pluck('package_number')->all());

        $earlier = $this->getJson($this->url('rider-settlements').'?from=2026-12-01&to=2026-12-01')->assertOk();
        $this->assertEquals(1200, $earlier->json('totals.groups.postponed.amount'), 'It shows on its own day');
        $this->assertSame('Cancelled', collect($list->json('data'))->firstWhere('package_number', 'C-1')['group_label']);
    }

    public function test_fetching_from_the_dms_refuses_a_long_range_or_live_sync_off(): void
    {
        Http::fake();

        config(['services.dms.live_sync' => false]);
        $this->postJson($this->url('riders/run'), ['from' => $this->date, 'to' => $this->date])->assertStatus(422);

        config(['services.dms.live_sync' => true]);
        $this->postJson($this->url('riders/run'), ['from' => '2026-12-01', 'to' => '2026-12-15'])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Pick a range of up to 7 days, with the start on or before the end. For more, run `php artisan dms:sync-riders --days=N` on the server.']);

        Http::assertNothingSent();
    }

    public function test_fetching_from_the_dms_is_asked_for_and_left_to_the_server(): void
    {
        Http::fake();
        config(['services.dms.live_sync' => true]);

        $this->postJson($this->url('riders/run'), ['from' => '2026-12-14', 'to' => $this->date])
            ->assertStatus(202)
            ->assertJsonFragment(['queued' => true]);

        $config = DmsSyncConfig::where('company_id', $this->company->id)->first();
        $this->assertSame('2026-12-14', $config->riders_requested_from->toDateString());
        $this->assertSame($this->date, $config->riders_requested_to->toDateString());
        $this->assertNotNull($config->riders_requested_at);
        Http::assertNothingSent();
    }

    private function staffRider(string $name, string $position = 'rider', bool $active = true): Staff
    {
        return Staff::create([
            'company_id' => $this->company->id, 'name' => $name,
            'position' => $position, 'is_active' => $active, 'created_by' => $this->admin->id,
        ]);
    }

    public function test_a_day_lists_every_active_rider_even_with_nothing_on_it(): void
    {
        Http::fake();
        $ravi = $this->staffRider('Ravi');
        $this->staffRider('Hari');
        $this->staffRider('Gone', 'rider', false);
        $this->staffRider('Office Person', 'office');
        $this->settlement('Ravi', 500, 500, DmsRiderSettlement::STATUS_MATCHED);
        DmsRiderSettlement::where('rider_key', 'ravi')->update(['staff_id' => $ravi->id]);

        $res = $this->getJson($this->url('rider-settlements').'?from='.$this->date.'&to='.$this->date)->assertOk();

        $this->assertSame(['Hari'], collect($res->json('riders_without_row'))->pluck('name')->all());
        $this->assertSame('Ravi', $res->json('data.0.staff_name'));
        $this->assertSame(['Hari', 'Ravi', 'Office Person'], collect($res->json('staff_choices'))->pluck('name')->all());
    }

    public function test_a_name_nobody_fits_comes_with_the_people_it_might_be(): void
    {
        $this->staffRider('dipak rai');
        $this->staffRider('Dipak Rai');
        $this->settlement('dipak rai', 500, 0, DmsRiderSettlement::STATUS_UNKNOWN_RIDER);

        $res = $this->getJson($this->url('rider-settlements').'?from='.$this->date.'&to='.$this->date)->assertOk();

        $this->assertCount(2, $res->json('data.0.candidates'));
    }

    public function test_linking_a_dms_name_to_a_rider_reworks_their_days(): void
    {
        $roshan = $this->staffRider('roshan magarati');
        $this->parcel('P-1', 'Mangranti Roshan', 'mangranti roshan', $this->date);

        $this->postJson($this->url('rider-links'), ['rider_name' => 'Mangranti Roshan', 'staff_id' => $roshan->id])
            ->assertOk()
            ->assertJsonPath('days_rebuilt', 1);

        $this->assertSame($roshan->id, DmsRiderLink::where('rider_key', 'mangranti roshan')->value('staff_id'));
        $this->assertSame($roshan->id, DmsRiderSettlement::where('rider_key', 'mangranti roshan')->value('staff_id'));

        $this->postJson($this->url('rider-links'), ['rider_name' => 'Mangranti Roshan', 'staff_id' => null])->assertOk();
        $this->assertSame(0, DmsRiderLink::count());
        $this->assertNull(DmsRiderSettlement::where('rider_key', 'mangranti roshan')->value('staff_id'));
    }

    public function test_a_link_to_another_companys_staff_is_refused(): void
    {
        $other = Company::create([
            'name' => 'Other', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
        $stranger = Staff::create([
            'company_id' => $other->id, 'name' => 'Stranger', 'position' => 'rider',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $this->postJson($this->url('rider-links'), ['rider_name' => 'Someone', 'staff_id' => $stranger->id])
            ->assertStatus(422);
        $this->assertSame(0, DmsRiderLink::count());
    }
}
