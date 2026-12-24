<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DeliveryArea;
use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use App\Models\ParcelSortingSetting;
use App\Models\RiderAreaPeriod;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\Sorting\AreaHistory;
use App\Services\Dms\Sorting\PlaceCounter;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\StatusReport\StatusReportReader;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A year of parcels by area, areas made of places, and riders who hold several. */
class DeliveryAreasTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $url;

    private Staff $asha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->travelTo(CarbonImmutable::parse('2026-12-24 11:00', 'Asia/Kathmandu'));

        $admin = User::create([
            'name' => 'Admin', 'email' => 'areas@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $admin->id,
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['staff'], $admin);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $admin->id, 'role' => 'company_admin']);
        foreach (['payroll', 'staff'] as $module) {
            CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $module], ['enabled' => true]);
        }
        $this->asha = Staff::create(['company_id' => $this->company->id, 'name' => 'Asha', 'position' => 'Rider',
            'is_active' => true, 'created_by' => $admin->id]);
        $this->url = "/api/companies/{$this->company->id}";
        Sanctum::actingAs($admin);
    }

    private function area(string $name, array $places = []): string
    {
        return $this->postJson("{$this->url}/delivery-areas", ['name' => $name] + ($places ? ['places' => $places] : []))
            ->assertCreated()->json('id');
    }

    private function counted(string $day, array $places): void
    {
        foreach ($places + ['' => 0] as $place => $n) {
            DB::table('delivery_place_days')->insert(['company_id' => $this->company->id, 'day' => $day,
                'place' => (string) $place, 'parcels' => $n, 'amount' => $n * 1000]);
        }
    }

    public function test_the_year_adds_up_by_area_and_follows_a_place_that_moves(): void
    {
        $bhaktapur = $this->area('Bhaktapur', ['Balkot', 'Naya Thimi']);
        $imadol = $this->area('Imadol');
        $this->counted('2026-12-01', ['balkot' => 10, 'naya thimi' => 5, 'imadol' => 4, 'tokha' => 3, 'lalitpur' => 2, '' => 1]);
        $this->counted('2026-08-01', ['balkot' => 10]);
        // Before the year began.
        $this->counted('2025-11-01', ['balkot' => 99]);

        $year = $this->getJson("{$this->url}/delivery-areas/year")->assertOk()->json();

        $this->assertSame([2, 35, 2, 1, '2026-08-01'], [$year['days'], $year['parcels'], $year['only_the_city'], $year['unknown'], $year['from']]);
        $this->assertSame([['place' => 'Tokha', 'parcels' => 3]], $year['loose']);
        $this->assertSame(['Bhaktapur', 25, 15.0, 0.5, 1000.0], [$year['areas'][0]['name'], $year['areas'][0]['parcels'],
            (float) $year['areas'][0]['per_day'], $year['areas'][0]['change'], (float) $year['areas'][0]['average_amount']]);
        $this->assertSame(['place' => 'Balkot', 'parcels' => 20], $year['areas'][0]['places'][0]);

        // Balkot goes to Imadol, with its year, and leaves Bhaktapur.
        $this->putJson("{$this->url}/delivery-areas/{$imadol}", ['places' => ['Imadol', 'balkot']])->assertOk();
        $this->assertSame(['Naya Thimi'], DeliveryArea::find($bhaktapur)->places);
        $this->assertSame('Imadol', $this->getJson("{$this->url}/delivery-areas/year")->json('areas.0.name'));
    }

    public function test_a_rider_gains_and_loses_areas_one_at_a_time(): void
    {
        [$a, $b, $c] = [$this->area('Balkot'), $this->area('Imadol'), $this->area('Kapan')];
        $staff = "{$this->url}/staff/{$this->asha->id}";
        $this->putJson($staff, ['area_ids' => [$a, $b]])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 11:00', 'Asia/Kathmandu'));
        $this->putJson($staff, ['area_ids' => [$b, $c]])->assertOk()->assertJsonCount(2, 'areas');

        $held = RiderAreaPeriod::where('staff_id', $this->asha->id)->get()->keyBy('area_id')
            ->map(fn ($p) => [$p->from_date?->toDateString(), $p->to_date?->toDateString()]);
        $this->assertEquals([$a => [null, '2026-12-25'], $b => [null, null], $c => ['2026-12-26', null]], $held->all());
        $this->assertSame(['Imadol', 'Kapan'], collect($this->getJson("{$this->url}/staff")->json('data.0.areas'))->pluck('name')->all());

        // Changing anything else about the rider leaves the areas alone.
        $this->putJson($staff, ['name' => 'Asha Rai'])->assertOk()->assertJsonCount(2, 'areas');
        $this->putJson($staff, ['area_ids' => []])->assertOk()->assertJsonCount(0, 'areas');
        $this->putJson($staff, ['area_ids' => ['nope']])->assertStatus(422);
    }

    public function test_an_area_can_be_removed_and_is_no_longer_a_cover(): void
    {
        [$a, $b] = [$this->area('Balkot'), $this->area('Imadol')];
        $this->putJson("{$this->url}/delivery-areas/{$b}", ['cover_area_ids' => [$a]])->assertOk();
        $this->putJson("{$this->url}/staff/{$this->asha->id}", ['area_ids' => [$a, $b]])->assertOk();

        $this->deleteJson("{$this->url}/delivery-areas/{$a}")->assertNoContent();

        $this->assertSame([], DeliveryArea::sole()->cover_area_ids);
        $this->assertSame(['Imadol'], $this->asha->areas()->pluck('name')->all());
    }

    public function test_parcels_of_a_rider_with_two_areas_teach_the_one_they_went_to(): void
    {
        [$a, $b] = [$this->area('Balkot'), $this->area('Imadol')];
        $this->putJson("{$this->url}/staff/{$this->asha->id}", ['area_ids' => [$a, $b]])->assertOk();
        foreach (['balkot sirutar' => 6, 'imadol kist' => 4, 'who knows' => 5] as $address => $n) {
            for ($i = 0; $i < $n; $i++) {
                DmsRiderAssignment::create(['company_id' => $this->company->id, 'package_number' => $address.$i,
                    'rider_name' => 'Asha', 'rider_key' => 'asha', 'staff_id' => $this->asha->id, 'customer_address' => $address,
                    'cod_group' => 'cash', 'is_delivered' => true, 'cod_amount' => 1, 'assigned_date' => '2026-12-20',
                    'first_seen_at' => now(), 'last_seen_at' => now()]);
            }
        }

        $history = AreaHistory::forCompany($this->company->id, '2026-12-24');

        $this->assertSame([$a, $b], [$history->matcher->match('sirutar')->area, $history->matcher->match('kist')->area]);
        $this->assertEquals([$a => 6, $b => 4], $history->perDay);
    }

    public function test_past_parcels_are_read_by_rider_at_night_and_teach_the_areas(): void
    {
        DmsSyncConfig::create(['company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1']);
        [$a, $b] = [$this->area('Suryabinayak'), $this->area('Imadol')];
        $bina = Staff::create(['company_id' => $this->company->id, 'name' => 'Bina', 'position' => 'Rider', 'is_active' => true, 'phone' => '9811111111', 'created_by' => $this->asha->created_by]);
        $this->putJson("{$this->url}/staff/{$this->asha->id}", ['area_ids' => [$a]])->assertOk();
        $this->putJson("{$this->url}/staff/{$bina->id}", ['area_ids' => [$b]])->assertOk();

        $asked = [];
        $down = false;
        $reader = $this->mock(StatusReportReader::class);
        $reader->shouldReceive('riders')->andReturn(['7' => 'asha', '8' => 'Bina', '9' => 'Packrs Warehouse']);
        $reader->shouldReceive('takenBy')->andReturnUsing(function ($config, $rider, $from, $to) use (&$asked, &$down) {
            if ($down) {
                throw new \RuntimeException('The DMS did not answer in time.');
            }
            $asked[] = [$rider, $from->format('m-d'), $to->format('m-d')];
            $parcel = fn (int $i, string $status, string $address) => new StatusReportPackage(tracking: "P{$rider}{$from->format('md')}{$i}",
                status: $status, createdAt: $from, address: $address);

            return [
                ...array_map(fn ($i) => $parcel($i, 'Invoiced # 27215', $rider === '7' ? 'chundevi gate' : 'kist hospital'), range(1, 5)),
                $parcel(6, 'Cancelled', 'thamel'), $parcel(7, 'Delivered', ''),
            ];
        });

        $this->getJson("{$this->url}/parcel-sorting")->assertOk()->assertJsonPath('settings.learn_months', 'November and December');
        $this->putJson("{$this->url}/parcel-sorting/learn", ['learning' => true])->assertOk()
            ->assertJsonPath('learn_from', '2026-11-01')->assertJsonPath('learn_to', '2026-12-23');
        $this->artisan('dms:count-places');
        $this->assertSame([], $asked);

        $this->travelTo(CarbonImmutable::parse('2026-12-24 22:00', 'Asia/Kathmandu'));
        $down = true;
        $this->artisan('dms:count-places');
        $this->assertStringContainsString('did not answer', ParcelSortingSetting::sole()->learn_note);
        $down = false;
        $this->artisan('dms:count-places');
        // The newest days first, and only riders on the staff list.
        $this->assertSame([['7', '12-16', '12-23'], ['8', '12-16', '12-23'], ['7', '12-01', '12-15'], ['8', '12-01', '12-15'],
            ['7', '11-16', '11-30'], ['8', '11-16', '11-30'], ['7', '11-01', '11-15'], ['8', '11-01', '11-15']], $asked);

        // Delivered ones with an address only. The rider sync's word on a parcel beats a lesson.
        DmsRiderAssignment::create(['company_id' => $this->company->id, 'package_number' => 'P712161', 'rider_name' => 'Bina',
            'rider_key' => 'bina', 'staff_id' => $bina->id, 'customer_address' => 'kist hospital', 'cod_group' => 'cash',
            'is_delivered' => true, 'cod_amount' => 1, 'assigned_date' => '2026-12-20', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $page = $this->getJson("{$this->url}/parcel-sorting")->assertOk()->json();
        $this->assertSame(['parcels' => 40, 'riders' => 2, 'from' => '2026-11-01', 'to' => '2026-12-16'], $page['lessons']);
        $history = AreaHistory::forCompany($this->company->id, '2026-12-24');
        $this->assertSame([$a, $b, 40], [$history->matcher->match('chundevi')->area, $history->matcher->match('kist')->area, $history->parcels]);

        // Read once. Asked again a week later, only the new days are.
        $asked = [];
        $this->artisan('dms:count-places');
        $this->assertSame([], $asked);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 22:00', 'Asia/Kathmandu'));
        $this->putJson("{$this->url}/parcel-sorting/learn", ['learning' => true])->assertOk();
        $this->artisan('dms:count-places');
        $this->assertSame([['7', '12-16', '12-30'], ['8', '12-16', '12-30']], $asked);

        // Past the days it learns from, an address is not kept.
        $this->travelTo(CarbonImmutable::parse('2027-01-20 22:00', 'Asia/Kathmandu'));
        $this->artisan('dms:count-places');
        $this->assertSame('2026-11-16', substr((string) DB::table('rider_lessons')->min('day'), 0, 10));
        $this->putJson("{$this->url}/parcel-sorting/learn", ['learning' => false])->assertOk()->assertJsonPath('learn_from', null);
    }

    public function test_the_year_is_counted_at_night_only_once_and_keeps_no_address(): void
    {
        DmsSyncConfig::create(['company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1']);
        $asked = [];
        $this->mock(StatusReportReader::class)->shouldReceive('bookedOn')->andReturnUsing(function ($config, $day) use (&$asked) {
            $asked[] = $day->format('Y-m-d');
            if (count($asked) === 4) {
                throw new \RuntimeException('The DMS did not answer in time.');
            }

            return array_map(fn ($address) => new StatusReportPackage(tracking: 'T', status: 'Invoiced', address: $address, amount: 'Rs. 1,500'),
                ['Balkot, blue gate', 'nayathimi', 'somewhere else']);
        });

        $this->artisan('dms:count-places');
        $this->putJson("{$this->url}/delivery-areas/year", ['counting' => true])->assertOk();
        // Switched on, and still the office's day.
        $this->artisan('dms:count-places');
        $this->assertSame([], $asked);

        $this->travelTo(CarbonImmutable::parse('2026-12-24 22:00', 'Asia/Kathmandu'));
        $this->artisan('dms:count-places');
        // Newest first, stopping where the DMS did.
        $this->assertSame(['2026-12-23', '2026-12-22', '2026-12-21', '2026-12-20'], $asked);
        $this->assertSame('The DMS did not answer in time.', ParcelSortingSetting::sole()->count_note);
        $this->assertEquals([['', 1, 1500], ['balkot', 1, 1500], ['naya thimi', 1, 1500]],
            DB::table('delivery_place_days')->where('day', '2026-12-23')->orderBy('place')->get()
                ->map(fn ($r) => [$r->place, (int) $r->parcels, (int) $r->amount])->all());

        $this->artisan('dms:count-places');
        $this->assertSame(PlaceCounter::DAYS, count(array_unique($asked)));
        $this->assertNull(ParcelSortingSetting::sole()->count_note);
        $asked = [];
        $this->artisan('dms:count-places');
        $this->assertSame([], $asked);
    }
}
