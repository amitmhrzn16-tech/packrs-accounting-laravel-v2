<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DailyCollection;
use App\Models\DeliveryArea;
use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use App\Models\LeaveRequest;
use App\Models\McpConnection;
use App\Models\ParcelForecastSetting;
use App\Models\RiderLocationPing;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\Forecast\FestivalCalendar;
use App\Services\Dms\Forecast\ForecastReader;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\StatusReport\StatusReportPageException;
use App\Services\Dms\StatusReport\StatusReportReader;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Busy Days: what is read from the DMS, when, and what the page says. */
class ParcelForecastTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->clock('2026-12-24 11:00');

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'busy@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->admin->id,
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['dms_sync'], $this->admin);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => 'dms_sync'], ['enabled' => true]);
        DmsSyncConfig::create(['company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1']);
        $this->url = "/api/companies/{$this->company->id}/parcel-forecast";
        Sanctum::actingAs($this->admin);
    }

    private function clock(string $at): void
    {
        $this->travelTo(CarbonImmutable::parse($at, 'Asia/Kathmandu'));
    }

    private function rider(string $name): Staff
    {
        return Staff::create(['company_id' => $this->company->id, 'name' => $name, 'position' => 'Rider', 'is_active' => true, 'created_by' => $this->admin->id]);
    }

    /** Six months of a steady week, Sunday to Saturday. */
    private function steadyWeeks(): void
    {
        $rows = [];
        for ($d = '2026-06-20'; $d < '2026-12-24'; $d = FestivalCalendar::add($d, 1)) {
            $n = [800, 700, 700, 700, 700, 600, 150][FestivalCalendar::weekday($d)];
            $rows[] = ['company_id' => $this->company->id, 'day' => $d, 'booked' => $n, 'to_riders' => intdiv($n * 3, 5), 'read_at' => '2026-12-24 01:00:00'];
        }
        DB::table('dms_day_counts')->insert($rows);
    }

    public function test_it_is_off_until_an_admin_switches_it_on(): void
    {
        $this->mock(StatusReportReader::class)->shouldNotReceive('dayCounts');

        $this->artisan('dms:count-places')->assertSuccessful();

        $this->getJson($this->url)->assertOk()->assertJson(['enabled' => false, 'days_read' => 0, 'days' => [], 'trust' => null]);
        $this->getJson("{$this->url}/hours")->assertOk()->assertJson(['parcels' => 0, 'areas' => []]);
        $this->putJson($this->url, ['enabled' => 'maybe'])->assertStatus(422);
        $this->assertSame(0, ParcelForecastSetting::count());
    }

    public function test_days_are_counted_newest_first_at_night_and_only_today_by_day(): void
    {
        $asked = [];
        $down = false;
        $reader = $this->mock(StatusReportReader::class);
        $reader->shouldReceive('dayCounts')->andReturnUsing(function ($config, $day) use (&$asked, &$down) {
            if ($down) {
                throw new StatusReportPageException('The DMS did not answer in time.');
            }
            $asked[] = $day->format('Y-m-d');

            return ['booked' => 700, 'to_riders' => 480];
        });
        $reader->shouldReceive('bookedOn')->andReturn([]);
        $reader->shouldReceive('logs')->andReturn([]);
        $this->putJson($this->url, ['enabled' => true])->assertOk()->assertJson(['enabled' => true]);

        $this->artisan('dms:count-places');
        $this->assertSame(['2026-12-24', '2026-12-23'], $asked);

        // Not again within the hour. Then today again, and yesterday no more.
        $asked = [];
        $this->clock('2026-12-24 11:30');
        $this->artisan('dms:count-places');
        $this->assertSame([], $asked);
        $this->clock('2026-12-24 12:05');
        $this->artisan('dms:count-places');
        $this->assertSame(['2026-12-24'], $asked);

        $this->clock('2026-12-24 21:05');
        $down = true;
        $this->artisan('dms:count-places');
        $this->assertSame('The DMS did not answer in time.', $this->getJson($this->url)->json('note'));
        $down = false;
        $asked = [];
        $this->artisan('dms:count-places');
        $this->assertSame(['2026-12-24', '2026-12-22'], array_slice($asked, 0, 2));
        $this->assertCount(ForecastReader::DAYS, $asked);
        $this->assertNull(ParcelForecastSetting::sole()->note);
        $this->assertSame(['700', '480'], array_map('strval', [DB::table('dms_day_counts')->value('booked'), DB::table('dms_day_counts')->value('to_riders')]));

        // The day is read once more after it is over, for its last hours.
        $asked = [];
        $this->clock('2026-12-25 00:10');
        $this->artisan('dms:count-places');
        $this->assertSame(['2026-12-25', '2026-12-24'], $asked);
    }

    public function test_a_day_is_read_from_the_panels_own_dashboard(): void
    {
        Sleep::fake();
        $asked = [];
        Http::fake(function (Request $r) use (&$asked) {
            if (str_contains($r->url(), '/dashboard/stats')) {
                $asked[] = $r->url();

                return Http::response(str_contains($r->url(), '2026-12-22') ? '{"totalUser":3}'
                    : '{"totalUser":3,"totalPackages":730,"totalReadyToDeliver":"535","totalDelivered":1340}');
            }

            return Http::response('<html><form action="https://dms.example.test/dmsadmin/login"><input name="email"><input name="password" type="password"></form></html>');
        });
        $this->mockSession();
        $reader = app(StatusReportReader::class);
        $config = DmsSyncConfig::sole();

        $this->assertSame(['booked' => 730, 'to_riders' => 535], $reader->dayCounts($config, new CarbonImmutable('2026-12-23')));
        $this->assertSame(['https://dms.example.test/dmsadmin/dashboard/stats?date=2026-12-23'], $asked);

        $this->expectException(StatusReportPageException::class);
        $reader->dayCounts($config, new CarbonImmutable('2026-12-22'));
    }

    private function mockSession(): void
    {
        $this->partialMock(ScrapingDmsClient::class, fn ($m) => $m->shouldReceive('openSession')->andReturnUsing(fn () => Http::timeout(5)));
    }

    public function test_the_page_sets_the_riders_who_come_beside_the_parcels_to_expect(): void
    {
        $this->steadyWeeks();
        $riders = array_map(fn ($i) => $this->rider("Rider {$i}"), range(1, 15));
        foreach (['2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22'] as $tuesday) {
            foreach ($riders as $i => $r) {
                // Two never hand in, and the DMS shows one of them delivering. One had a single parcel.
                if ($i < 13) {
                    DailyCollection::create(['company_id' => $this->company->id, 'staff_id' => $r->id, 'date' => $tuesday,
                        'total_parcels' => $i === 12 ? 1 : 20, 'delivery_count' => 20, 'cash_in' => 0, 'fonepay_in' => 0, 'status' => 'approved']);
                }
            }
            foreach (range(1, 6) as $n) {
                DmsRiderAssignment::create(['company_id' => $this->company->id, 'package_number' => "{$tuesday}-{$n}", 'rider_name' => 'Rider 14',
                    'rider_key' => 'rider 14', 'staff_id' => $riders[13]->id, 'cod_group' => 'cash', 'is_delivered' => true, 'cod_amount' => 1,
                    'delivery_date' => $tuesday, 'first_seen_at' => now(), 'last_seen_at' => now()]);
            }
        }
        LeaveRequest::create(['company_id' => $this->company->id, 'staff_id' => $riders[0]->id, 'start_date' => '2027-01-04', 'end_date' => '2027-01-06',
            'days_count' => 3, 'leave_type' => 'personal', 'status' => 'approved']);

        $page = $this->getJson($this->url)->assertOk()->json();

        $days = array_column($page['days'], null, 'day');
        $this->assertCount(56, $days);
        // An ordinary Tuesday: 700 booked, 420 for riders at 30 each is 14, and 13 come.
        $tuesday = $days['2027-01-05'];
        $this->assertEqualsWithDelta(700, $tuesday['expected'], 15);
        $this->assertEqualsWithDelta(420, $tuesday['to_riders'], 10);
        $this->assertSame([12, 1], [$tuesday['riders'], $tuesday['on_leave']]);
        $this->assertSame($tuesday['needed'] - 12, $tuesday['short']);
        $this->assertSame(13, $days['2027-01-12']['riders']);
        // Nobody is known to work Sundays, so nothing is said of them.
        $this->assertNull($days['2027-01-10']['riders']);
        $this->assertSame([['name' => 'Maghe Sankranti', 'nepali' => 'Magh 1, 2083']], $days['2027-01-15']['on']);
        $this->assertLessThanOrEqual($tuesday['expected'], $tuesday['low']);
        $this->assertGreaterThanOrEqual($tuesday['expected'], $tuesday['high']);

        $this->assertCount(28, $page['past']);
        $this->assertLessThan(0.05, $page['trust']['week']['miss']);
        $this->assertSame([30, '2027-04-13'], [$page['per_rider'], $page['calendar_until']]);
    }

    public function test_hr_says_who_is_away_and_who_came_without_cash(): void
    {
        $this->steadyWeeks();
        $riders = array_map(fn ($i) => $this->rider("Rider {$i}"), range(1, 6));
        $office = Staff::create(['company_id' => $this->company->id, 'name' => 'Desk', 'position' => 'Office', 'is_active' => true, 'created_by' => $this->admin->id]);
        // Fridays, on the device or in the app. The office is not a rider.
        foreach (['2026-12-04', '2026-12-11', '2026-12-18'] as $friday) {
            foreach ([...$riders, $office] as $r) {
                Attendance::create(['company_id' => $this->company->id, 'staff_id' => $r->id, 'date' => $friday, 'status' => 'present']);
            }
        }
        // One takes Fridays off from now on, one is marked away tomorrow, a Friday.
        $riders[0]->update(['weekly_off_days' => [5]]);
        Attendance::create(['company_id' => $this->company->id, 'staff_id' => $riders[1]->id, 'date' => '2026-12-25', 'status' => 'leave']);
        // Only half of yesterday's cash is in: it says nothing yet.
        DailyCollection::create(['company_id' => $this->company->id, 'staff_id' => $riders[2]->id, 'date' => '2026-12-23',
            'total_parcels' => 20, 'delivery_count' => 20, 'cash_in' => 0, 'fonepay_in' => 0, 'status' => 'pending']);

        $page = $this->getJson($this->url)->assertOk()->json();
        $days = array_column($page['days'], null, 'day');

        $this->assertSame([4, 1, 1], [$days['2026-12-25']['riders'], $days['2026-12-25']['on_leave'], $days['2026-12-25']['day_off']]);
        $this->assertSame([5, 0, 1], [$days['2027-01-01']['riders'], $days['2027-01-01']['on_leave'], $days['2027-01-01']['day_off']]);
        $this->assertNull($days['2026-12-30']['riders']);
        // 360 parcels for riders on a Friday, among six.
        $this->assertSame(60, $page['each']);
        $this->assertArrayNotHasKey('to_riders', $page);
    }

    public function test_the_morning_message_is_answered_through_the_connector(): void
    {
        $token = McpConnection::issue($this->company->id, $this->admin->id, 'laptop')['token'];
        $ask = fn () => json_decode($this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'dms_and_ncm', 'arguments' => ['view' => 'busy_days']],
        ])->assertOk()->json('result.content.0.text'), true);

        $this->assertSame([false, 'Nobody has pressed Start reading the DMS on Busy Days.'], [$ask()['ready'], $ask()['why']]);

        $this->steadyWeeks();
        $asha = $this->rider('Asha');
        foreach (['2026-12-03', '2026-12-10', '2026-12-17', '2026-12-24'] as $thursday) {
            Attendance::create(['company_id' => $this->company->id, 'staff_id' => $asha->id, 'date' => $thursday, 'status' => 'present']);
        }
        DB::table('dms_day_counts')->where('day', '2026-12-23')->update(['booked' => 760]);
        DB::table('dispatch_hour_counts')->insert(array_map(fn ($h) => ['company_id' => $this->company->id, 'day' => '2026-12-20', 'step' => 'given',
            'hour' => $h, 'place' => '', 'parcels' => $h === 14 ? 8 : 1], [13, 14, 15]));

        $day = $ask();

        $this->assertTrue($day['ready']);
        $this->assertTrue($day['yesterday_read_whole']);
        $this->assertSame(['2026-12-24', 'Thursday', 1, 1], [$day['today']['date'], $day['today']['weekday'], $day['today']['riders_expected'], $day['today']['riders_checked_in']]);
        $this->assertSame($day['today']['parcels'], $day['today']['valley'] + $day['today']['outside']);
        $this->assertSame('2026-12-25', $day['tomorrow']['date']);
        // One rider on Thursdays is never enough, so the next Thursday is the busy one.
        $this->assertSame('2026-12-31', $day['next_busy_day']['date']);
        $this->assertEqualsWithDelta(700, $day['yesterday']['parcels'], 15);
        $this->assertSame(760, $day['yesterday']['came']);
        $this->assertSame(['from' => '13:00', 'to' => '15:00', 'share' => 0.9], $day['busiest_hours']['given']);
        $this->assertCount(14, $day['next_two_weeks']);
        $this->assertStringNotContainsString('Asha', json_encode($day));
    }

    public function test_the_hours_of_a_nights_sample_and_where_riders_were(): void
    {
        $this->steadyWeeks();
        $this->clock('2026-12-24 22:00');
        $reader = $this->mock(StatusReportReader::class);
        $reader->shouldReceive('dayCounts')->andReturn(['booked' => 0, 'to_riders' => 0]);
        $packages = array_map(fn ($i) => new StatusReportPackage(tracking: "P{$i}", status: 'Delivered', address: $i < 3 ? 'Balkot, blue gate' : 'somewhere'), range(1, 4));
        $reader->shouldReceive('bookedOn')->once()->withArgs(fn ($c, $day) => $day->format('Y-m-d') === '2026-12-21')->andReturn($packages);
        $log = fn (string $at) => [
            ['by' => 'a rider', 'status' => 'Delivered', 'remark' => '', 'at' => $at],
            ['by' => 'the office', 'status' => 'Ready to Deliver', 'remark' => '', 'at' => 'December 21, 2026 02:05 PM'],
            ['by' => 'the office', 'status' => 'Receive', 'remark' => '', 'at' => 'December 21, 2026 11:40 AM'],
        ];
        $reader->shouldReceive('logs')->once()->andReturn(['P1' => $log('December 21, 2026 04:10 PM'), 'P2' => $log('December 21, 2026 05:50 PM'), 'P3' => $log('December 21, 2026 07:00 PM')]);
        $this->postJson("/api/companies/{$this->company->id}/delivery-areas", ['name' => 'Suryabinayak', 'places' => ['Balkot']]);
        DeliveryArea::firstOrCreate(['company_id' => $this->company->id, 'name' => 'Suryabinayak'], ['places' => ['Balkot']]);
        $this->putJson($this->url, ['enabled' => true])->assertOk();

        // The counts first, then the sample, once.
        $this->artisan('dms:count-places');
        $this->artisan('dms:count-places');
        $this->artisan('dms:count-places');

        $rider = $this->rider('Asha');
        $att = Attendance::create(['company_id' => $this->company->id, 'staff_id' => $rider->id, 'date' => '2026-12-24', 'status' => 'present']);
        foreach ([['2026-12-24 08:20:00', 27.7049, 85.3311, 20], ['2026-12-24 08:40:00', 27.7031, 85.3298, 20], ['2026-12-24 08:41:00', 27.60, 85.40, 900]] as [$at, $lat, $lng, $accuracy]) {
            RiderLocationPing::create(['company_id' => $this->company->id, 'staff_id' => $rider->id, 'attendance_id' => $att->id,
                'lat' => $lat, 'lng' => $lng, 'accuracy' => $accuracy, 'segment_km' => 0, 'recorded_at' => $at]);
        }

        $hours = $this->getJson("{$this->url}/hours")->assertOk()->json();

        $this->assertSame([3, 1], [$hours['parcels'], $hours['days']]);
        $this->assertSame([3, 3, 1, 1, 1], [$hours['steps']['received'][11], $hours['steps']['given'][14],
            $hours['steps']['delivered'][16], $hours['steps']['delivered'][17], $hours['steps']['delivered'][19]]);
        $this->assertSame(['Suryabinayak', 2, 16], [$hours['areas'][0]['area'], $hours['areas'][0]['parcels'], $hours['areas'][0]['hour']]);
        // 8:20 and 8:40 UTC are 2:05 and 2:25 PM here. The wild fix is left out.
        $this->assertTrue($hours['locations']['named']);
        $this->assertEquals([14 => [['lat' => 27.7, 'lng' => 85.33, 'riders' => 1, 'who' => [['name' => 'Asha', 'days' => 1, 'usual' => true]]]]], $hours['locations']['hours']);
    }

    public function test_a_rider_is_named_where_they_usually_are_and_only_to_who_may_see_live_locations(): void
    {
        [$asha, $bina] = [$this->rider('Asha'), $this->rider('Bina')];
        $balkot = [27.67, 85.36];
        $thamel = [27.72, 85.31];
        foreach ([[$asha, '2026-12-21', $balkot], [$asha, '2026-12-22', $balkot], [$asha, '2026-12-23', $thamel], [$bina, '2026-12-23', $thamel]] as [$who, $day, [$lat, $lng]]) {
            $att = Attendance::create(['company_id' => $this->company->id, 'staff_id' => $who->id, 'date' => $day, 'status' => 'present']);
            RiderLocationPing::create(['company_id' => $this->company->id, 'staff_id' => $who->id, 'attendance_id' => $att->id,
                'lat' => $lat, 'lng' => $lng, 'accuracy' => 20, 'segment_km' => 0, 'recorded_at' => "{$day} 08:20:00"]);
        }

        $spots = collect($this->getJson("{$this->url}/hours")->assertOk()->json('locations.hours.14'))->keyBy(fn ($s) => (string) $s['lat']);
        $this->assertEquals([['name' => 'Asha', 'days' => 2, 'usual' => true]], $spots['27.67']['who']);
        $this->assertEquals([['name' => 'Asha', 'days' => 1, 'usual' => false], ['name' => 'Bina', 'days' => 1, 'usual' => true]], $spots['27.72']['who']);
        $this->assertEquals(0.7, $spots['27.67']['riders']);

        // Someone who sees Busy Days but not Live Locations gets the circles without names.
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'password_hash' => Hash::make('StrongPass!234'), 'role' => 'viewer', 'password_changed_at' => now()]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $viewer->id, 'module_key' => 'busy_days', 'action' => 'view']);
        Sanctum::actingAs($viewer);
        $hours = $this->getJson("{$this->url}/hours")->assertOk()->json();
        $this->assertFalse($hours['locations']['named']);
        $this->assertCount(2, $hours['locations']['hours'][14]);
        $this->assertStringNotContainsString('Asha', json_encode($hours));
    }
}
