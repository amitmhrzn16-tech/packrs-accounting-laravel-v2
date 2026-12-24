<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DeliveryArea;
use App\Models\DmsRiderAssignment;
use App\Models\DmsStatusReport;
use App\Models\DmsSyncConfig;
use App\Models\LabelClient;
use App\Models\LabelEntrySetting;
use App\Models\LeaveRequest;
use App\Models\NcmDispatch;
use App\Models\ParcelSortingSetting;
use App\Models\RiderAreaPeriod;
use App\Models\RiderDispatch;
use App\Models\SortedParcel;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\StatusReport\StatusReportReader;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * New parcels reach the right rider, a leave moves them to a cover, and what
 * nobody can take waits a day. The DMS is only ever read.
 */
class ParcelSortingTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    /** @var array<string, Staff> */
    private array $riders = [];

    /** @var array<string, DeliveryArea> */
    private array $areas = [];

    /** @var StatusReportPackage[] what the DMS shows with no rider yet */
    private array $waiting = [];

    private array $slack = [];

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 11:00', 'Asia/Kathmandu'));

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'sorting@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->admin->id,
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['staff', 'attendance'], $this->admin);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        // The staff and leave routes live inside the payroll group.
        foreach (['payroll', 'hr', 'attendance', 'staff'] as $module) {
            CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $module], ['enabled' => true]);
        }
        DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1',
        ]);

        foreach (['Asha' => 'Suryabinayak', 'Bina' => 'Imadol', 'Chandra' => 'Swoyambhu'] as $rider => $place) {
            $this->areas[$place] = DeliveryArea::create(['company_id' => $this->company->id, 'name' => $place]);
            $this->riders[$rider] = Staff::create([
                'company_id' => $this->company->id, 'name' => $rider, 'position' => 'Rider', 'is_active' => true, 'created_by' => $this->admin->id,
                'phone' => '98'.random_int(10000000, 99999999),
            ]);
            RiderAreaPeriod::change($this->riders[$rider], [$this->areas[$place]->id], '2026-12-22');
            $this->delivered($rider, $place, 90);
        }
        // Asha and Bina meet at Balkot, so either can cover for the other.
        $this->delivered('Asha', 'Balkot', 6);
        $this->delivered('Bina', 'Balkot', 6);

        ParcelSortingSetting::create(['company_id' => $this->company->id, 'enabled' => true, 'max_per_rider' => 5]);

        $this->mock(StatusReportReader::class)->shouldReceive('notYetSorted')->andReturnUsing(fn () => $this->waiting);
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $this->slack[] = $r->data();

            return Http::response(['ok' => true]);
        });
        Sanctum::actingAs($this->admin);
    }

    private function delivered(string $rider, string $address, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            DmsRiderAssignment::create([
                'company_id' => $this->company->id,
                'package_number' => 'OLD'.++$this->made,
                'rider_name' => $rider, 'rider_key' => mb_strtolower($rider), 'staff_id' => $this->riders[$rider]->id,
                'customer_address' => $address, 'cod_group' => 'cash', 'is_delivered' => true, 'cod_amount' => 100,
                'assigned_date' => '2026-12-'.(10 + $i % 10), 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
        }
    }

    private function newParcel(string $tracking, string $address): void
    {
        $this->waiting[] = new StatusReportPackage(
            tracking: $tracking, status: 'Warehouse', createdAt: new \DateTimeImmutable('2026-12-21'),
            vendor: 'Shop', customer: 'Receiver', phone: '9800000001', address: $address, amount: 'Rs. 1,250.00',
        );
    }

    private function sortNow(): void
    {
        ParcelSortingSetting::query()->update(['run_requested_at' => now()]);
        $this->artisan('dms:sort-parcels')->assertSuccessful();
    }

    private function leave(string $rider, string $from = '2026-12-22', string $to = '2026-12-22', string $status = 'approved'): LeaveRequest
    {
        return LeaveRequest::create([
            'company_id' => $this->company->id, 'staff_id' => $this->riders[$rider]->id,
            'start_date' => $from, 'end_date' => $to, 'days_count' => 1, 'leave_type' => 'personal', 'status' => $status,
        ]);
    }

    private function parcel(string $tracking): SortedParcel
    {
        return SortedParcel::with('staff')->where('tracking', $tracking)->sole();
    }

    public function test_a_parcel_goes_to_the_rider_of_its_area_with_the_reason(): void
    {
        $this->newParcel('P1', 'suryabinayak, bhaktapur');
        $this->newParcel('P2', 'somewhere unknown');
        $this->sortNow();

        $p = $this->parcel('P1');
        $this->assertSame(['Asha', 'home'], [$p->staff->name, $p->result]);
        $this->assertMatchesRegularExpression('/^Suryabinayak: \d+ of \d+ recent parcels went to this area\.$/', $p->reason);
        $this->assertSame('1250.00', $p->amount);
        $this->assertSame('2026-12-22', $p->sorted_for->toDateString());

        $this->assertSame([null, 'person'], [$this->parcel('P2')->staff_id, $this->parcel('P2')->result]);
    }

    public function test_an_approved_leave_moves_the_parcels_to_a_cover_and_the_rest_wait(): void
    {
        foreach (range(1, 7) as $i) {
            $this->newParcel("S{$i}", 'suryabinayak');
        }
        $this->sortNow();
        $this->assertSame(7, SortedParcel::where('staff_id', $this->riders['Asha']->id)->count());

        $this->leave('Asha');
        $this->sortNow();

        $covered = SortedParcel::where('result', 'cover')->get();
        // Bina, whose area borders it, up to her five. Not Chandra, across the city.
        $this->assertSame([$this->riders['Bina']->id], $covered->pluck('staff_id')->unique()->values()->all());
        $this->assertCount(5, $covered);
        $this->assertStringStartsWith('Asha is away. Bina covers.', $covered->first()->reason);
        $this->assertSame(2, SortedParcel::where('result', 'wait')->count());
    }

    public function test_a_relief_rider_takes_the_area_before_the_neighbours(): void
    {
        $url = "/api/companies/{$this->company->id}/staff/{$this->riders['Chandra']->id}";
        $this->putJson($url, ['area_ids' => [], 'is_relief_rider' => true])->assertOk();
        $this->newParcel('P1', 'suryabinayak');
        $this->leave('Asha');
        $this->sortNow();

        $this->assertSame(['Chandra', 'cover'], [$this->parcel('P1')->staff->name, $this->parcel('P1')->result]);
    }

    public function test_a_parcel_that_waited_goes_the_next_day_even_past_the_limit(): void
    {
        foreach (range(1, 6) as $i) {
            $this->newParcel("S{$i}", 'suryabinayak');
        }
        $this->leave('Asha', '2026-12-22', '2026-12-23');
        $this->sortNow();
        $waited = SortedParcel::where('result', 'wait')->sole()->tracking;

        $this->travelTo(CarbonImmutable::parse('2026-12-23 11:00', 'Asia/Kathmandu'));
        $this->sortNow();

        $this->assertSame(['cover', 1], [$this->parcel($waited)->result, $this->parcel($waited)->days_waited]);
    }

    public function test_after_the_office_has_handed_out_it_sorts_for_tomorrow(): void
    {
        $this->leave('Asha', '2026-12-23', '2026-12-23');
        $this->travelTo(CarbonImmutable::parse('2026-12-22 16:00', 'Asia/Kathmandu'));
        $this->newParcel('P1', 'suryabinayak');
        $this->sortNow();

        $this->assertSame('2026-12-23', $this->parcel('P1')->sorted_for->toDateString());
        $this->assertSame('Bina', $this->parcel('P1')->staff->name);
    }

    public function test_a_rider_picked_by_hand_stays_and_parcels_that_left_the_list_close(): void
    {
        $this->newParcel('P1', 'suryabinayak');
        $this->newParcel('P2', 'imadol');
        $this->sortNow();

        $this->putJson("/api/companies/{$this->company->id}/parcel-sorting/parcels/{$this->parcel('P1')->id}",
            ['staff_id' => $this->riders['Chandra']->id])->assertOk()->assertJsonPath('rider', 'Chandra');

        array_pop($this->waiting);
        $this->sortNow();

        $this->assertSame('Chandra', $this->parcel('P1')->staff->name);
        $this->assertFalse($this->parcel('P2')->is_open);
    }

    public function test_it_is_off_until_switched_on_and_needs_an_area_first(): void
    {
        ParcelSortingSetting::query()->update(['enabled' => false]);
        $this->newParcel('P1', 'suryabinayak');
        $this->sortNow();
        $this->assertSame(0, SortedParcel::count());

        RiderAreaPeriod::query()->delete();
        $this->putJson("/api/companies/{$this->company->id}/parcel-sorting/settings", ['enabled' => true])->assertStatus(422);
        // Slack needs a token and a channel before it can be switched on.
        $this->putJson("/api/companies/{$this->company->id}/parcel-sorting/settings", ['slack_enabled' => true])->assertStatus(422);
        $this->assertFalse(ParcelSortingSetting::sole()->enabled);
    }

    public function test_the_slack_post_goes_once_and_names_no_receiver(): void
    {
        DmsStatusReport::create(['company_id' => $this->company->id, 'slack_bot_token' => 'xoxb-test', 'slack_channel_id' => 'C0OTHER01']);
        ParcelSortingSetting::sole()->update(['slack_enabled' => true, 'slack_channel_id' => 'C0SORT001']);
        $this->newParcel('P1', 'suryabinayak');
        $this->newParcel('P2', 'nowhere known');
        $this->leave('Chandra');

        $this->artisan('dms:sort-parcels');
        $this->assertSame([], $this->slack);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 13:30', 'Asia/Kathmandu'));
        $this->artisan('dms:sort-parcels');
        $this->artisan('dms:sort-parcels');

        $this->assertCount(1, $this->slack);
        $this->assertSame('C0SORT001', $this->slack[0]['channel']);
        $text = json_encode($this->slack[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('*Asha*: 1 parcel', $text);
        $this->assertStringContainsString('*Away:* Chandra', $text);
        $this->assertStringContainsString('P2', $text);
        $this->assertStringNotContainsString('9800000001', $text);
        $this->assertStringNotContainsString('Receiver', $text);
    }

    public function test_whoever_decides_a_leave_sees_who_covers(): void
    {
        ParcelSortingSetting::query()->update(['max_per_rider' => 30]);
        $leave = $this->leave('Asha', '2026-12-24', '2026-12-25', 'pending');
        $this->leave('Bina', '2026-12-25', '2026-12-25');

        $res = $this->getJson("/api/companies/{$this->company->id}/leave-requests/{$leave->id}/cover")->assertOk();

        $res->assertJsonPath('has_area', true)->assertJsonPath('area', 'Suryabinayak')->assertJsonCount(2, 'days');
        $this->assertSame('Bina', $res->json('days.0.covers.0.name'));
        // Her only cover is away on the second day.
        $this->assertSame(['none', ['Bina']], [$res->json('days.1.verdict'), $res->json('days.1.away')]);
        $this->assertSame('pending', $leave->fresh()->status);
    }

    public function test_an_area_is_set_on_the_staff_page_and_its_history_kept(): void
    {
        $url = "/api/companies/{$this->company->id}";
        $new = $this->postJson("{$url}/delivery-areas", ['name' => 'Kapan'])->assertCreated()->json('id');
        $this->travelTo(CarbonImmutable::parse('2026-12-24 11:00', 'Asia/Kathmandu'));
        $this->putJson("{$url}/staff/{$this->riders['Asha']->id}", ['area_ids' => [$new]])->assertOk()->assertJsonPath('areas.0.name', 'Kapan');

        $periods = RiderAreaPeriod::where('staff_id', $this->riders['Asha']->id)->orderBy('created_at')->get();
        $this->assertSame([[null, '2026-12-23'], ['2026-12-24', null]],
            $periods->map(fn ($p) => [$p->from_date?->toDateString(), $p->to_date?->toDateString()])->all());

        // Nobody holds Suryabinayak now, and what Asha delivered there still says so.
        $this->newParcel('P1', 'suryabinayak');
        $this->sortNow();
        $this->assertStringStartsWith('No rider holds Suryabinayak.', $this->parcel('P1')->reason);

        $this->getJson("{$url}/delivery-areas/suggestions")->assertOk()
            ->assertJsonPath("data.{$this->riders['Chandra']->id}.places.0.place", 'swoyambhu');
    }

    public function test_the_area_list_fills_in_once_with_the_riders_it_is_sure_of(): void
    {
        $url = "/api/companies/{$this->company->id}/delivery-areas/starter";
        $this->postJson($url)->assertStatus(422);

        DeliveryArea::query()->delete();
        DmsRiderAssignment::query()->delete();
        $this->riders = [];
        foreach (['Prem' => ['suryabinayak' => 70, 'pepsicola' => 5], 'Nobody Knows' => ['imadol' => 10],
            'Rohit' => ['imadol' => 30, 'thamel' => 30, 'kapan' => 30, 'kirtipur' => 30, 'naxal' => 30]] as $name => $went) {
            $this->riders[$name] = Staff::create(['company_id' => $this->company->id, 'name' => $name,
                'position' => 'Rider', 'is_active' => true, 'created_by' => $this->admin->id]);
            foreach ($went as $place => $n) {
                $this->delivered($name, $place, $n);
            }
        }

        $done = $this->postJson($url)->assertCreated()->json();

        // By where they deliver: one in one place, one all over the city.
        $this->assertSame(20, $done['areas']);
        $this->assertSame(['Prem', 'Rohit (relief)'], $done['riders']);
        $this->assertContains('Nobody Knows', $done['not_set']);
        $prem = $this->riders['Prem'];
        $this->assertSame(['Suryabinayak'], $prem->areas()->pluck('name')->all());
        $this->assertSame(DeliveryArea::where('name', 'Bhaktapur city')->value('id'),
            DeliveryArea::where('name', 'Suryabinayak')->sole()->cover_area_ids[0]);

        // Places alone are enough to sort by, before any history is read.
        $this->newParcel('P1', 'katunje, near the school');
        $this->sortNow();
        $this->assertSame($prem->id, $this->parcel('P1')->staff_id);
        $this->assertSame("Katunje is on this area's list of places.", $this->parcel('P1')->reason);

        $this->postJson($url)->assertStatus(422);
    }

    public function test_a_rider_sees_only_their_own_receivers_and_notes_the_answer(): void
    {
        $this->newParcel('P1', 'suryabinayak');
        $this->newParcel('P2', 'imadol');
        $this->newParcel('P3', 'imadol gwarko');
        $this->sortNow();
        // The office gave P3 to Asha in the DMS, whatever the sorter said.
        DmsRiderAssignment::create([
            'company_id' => $this->company->id, 'package_number' => 'P3', 'rider_name' => 'Asha', 'rider_key' => 'asha',
            'staff_id' => $this->riders['Asha']->id, 'cod_group' => 'ready_to_deliver', 'is_delivered' => false,
            'cod_amount' => 0, 'assigned_date' => '2026-12-22', 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        $this->actingAs($this->riders['Asha'], 'staff');
        $list = $this->getJson('/api/rider/call-list')->assertOk()->json('parcels');
        $this->assertSame(['P1', 'P3'], array_column($list, 'tracking'));

        $this->postJson("/api/rider/call-list/{$list[0]['id']}", ['call_result' => 'call_later', 'call_note' => 'home after 5'])->assertOk();
        $this->assertSame('home after 5', $this->parcel('P1')->call_note);

        $this->postJson("/api/rider/call-list/{$this->parcel('P2')->id}", ['call_result' => 'refused'])->assertNotFound();
    }

    public function test_practice_picks_the_surest_and_scores_them_against_the_team(): void
    {
        $url = "/api/companies/{$this->company->id}/parcel-sorting";
        foreach (['P1' => 'suryabinayak', 'P2' => 'imadol', 'P3' => 'balkot', 'P4' => 'a place nobody knows', 'P5' => 'swoyambhu'] as $t => $at) {
            $this->newParcel($t, $at);
        }
        $this->sortNow();
        $this->putJson("{$url}/parcels/".$this->parcel('P5')->id, ['staff_id' => $this->riders['Asha']->id])->assertOk();
        $this->assertSame(0, RiderDispatch::count(), 'off until somebody switches it on');

        $this->putJson("{$url}/settings", ['dispatch_mode' => 'live'])->assertStatus(422);
        $this->putJson("{$url}/settings", ['dispatch_mode' => 'practice', 'dispatch_daily_limit' => 1])->assertOk();
        $this->sortNow();
        $this->sortNow();
        $this->assertSame(1, RiderDispatch::count(), 'the daily limit holds over every run');

        $this->putJson("{$url}/settings", ['dispatch_daily_limit' => 20])->assertOk();
        $this->sortNow();
        $this->assertEqualsCanonicalizing(['P1', 'P2'], RiderDispatch::pluck('tracking')->all(), 'not the unsure, nor the one a person placed');
        $this->assertSame([], $this->slack, 'nothing was sent anywhere');

        // The team gave one to the same rider and the other to somebody else.
        foreach (['P1' => 'Asha', 'P2' => 'Chandra'] as $tracking => $rider) {
            DmsRiderAssignment::create([
                'company_id' => $this->company->id, 'package_number' => $tracking, 'rider_name' => $rider,
                'rider_key' => mb_strtolower($rider), 'staff_id' => $this->riders[$rider]->id, 'cod_group' => 'ready_to_deliver',
                'assigned_date' => '2026-12-22', 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
        }
        $this->getJson($url)->assertOk()->assertJsonPath('dispatch.checked', 2)->assertJsonPath('dispatch.same', 1)
            ->assertJsonPath('dispatch.different.0.tracking', 'P2')->assertJsonPath('dispatch.different.0.ours', 'Bina')
            ->assertJsonPath('dispatch.different.0.theirs', 'Chandra');
    }

    public function test_ncm_practice_follows_the_clients_way_and_scores_itself(): void
    {
        LabelEntrySetting::create(['company_id' => $this->company->id, 'form_lists' => ['towns' => ['11' => 'POKHARA', '12' => 'BIRATNAGAR']]]);
        LabelClient::create(['company_id' => $this->company->id, 'chat_key' => 'a', 'chat_name' => 'A', 'dms_vendor_id' => '1', 'dms_vendor_name' => 'Other Way (Chabahil)', 'outside_by_ncm' => false]);
        LabelClient::create(['company_id' => $this->company->id, 'chat_key' => 'b', 'chat_name' => 'B', 'dms_vendor_id' => '2', 'dms_vendor_name' => 'By Hand', 'by_hand' => true]);
        $out = fn (string $t, string $at, string $shop = 'Shop') => new StatusReportPackage(
            tracking: $t, status: 'Receive', createdAt: new \DateTimeImmutable('2026-12-21'), vendor: $shop, address: $at,
        );
        $outside = [
            $out('N1', 'Lakeside Pokhara'), $out('N2', 'Biratnagar'), $out('N3', 'Pokhara', 'OTHER WAY'),
            $out('N4', 'Pokhara', 'By Hand'), $out('N5', 'somewhere far'),
        ];
        $reader = app(StatusReportReader::class);
        $reader->shouldReceive('outsideNotYetSent')->andReturnUsing(function () use (&$outside) {
            return $outside;
        });
        $reader->shouldReceive('sentWith')->with(Mockery::any(), 'NCM', Mockery::any(), Mockery::any())
            ->andReturnUsing(fn () => [$out('N1', 'Lakeside Pokhara')]);
        $url = "/api/companies/{$this->company->id}/parcel-sorting";

        $this->sortNow();
        $this->assertSame(0, NcmDispatch::count(), 'off until somebody switches it on');

        $this->putJson("{$url}/settings", ['ncm_mode' => 'live'])->assertStatus(422);
        $this->putJson("{$url}/settings", ['ncm_mode' => 'practice'])->assertOk();
        $this->sortNow();
        $this->sortNow();
        $this->assertSame(['N1' => 'POKHARA', 'N2' => 'BIRATNAGAR'], NcmDispatch::orderBy('tracking')->pluck('town', 'tracking')->all());
        $this->getJson($url)->assertJsonPath('ncm.picked', 2)->assertJsonPath('ncm.checked', 0);

        // Both have left: one the DMS shows with NCM, one it does not.
        $outside = [];
        $this->sortNow();
        $this->getJson($url)->assertJsonPath('ncm.checked', 2)->assertJsonPath('ncm.same', 1)
            ->assertJsonPath('ncm.different.0.tracking', 'N2');
        $this->assertSame([], $this->slack, 'nothing was sent anywhere');
    }

    public function test_a_failed_ncm_read_leaves_the_sort_as_it_was(): void
    {
        $this->newParcel('P1', 'suryabinayak');
        ParcelSortingSetting::query()->update(['ncm_mode' => 'practice']);
        app(StatusReportReader::class)->shouldReceive('outsideNotYetSent')->andThrow(new \RuntimeException('The DMS did not answer in time.'));
        $this->sortNow();
        $this->assertSame('Asha', $this->parcel('P1')->staff->name);
        $this->assertSame('Stopped: The DMS did not answer in time.', ParcelSortingSetting::sole()->ncm_note);
    }
}
