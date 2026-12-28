<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\NcmOrder;
use App\Models\ParcelTrackingLink;
use App\Models\TrackedParcel;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\Tracking\DelayReason;
use App\Services\Dms\Tracking\ParcelStep;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Tracking by mobile number for the website: what is read, and how little is said. */
class ParcelTrackingTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $path;

    /** day => rows of [package, status, shop, name, mobile, address, amount, created] */
    private array $changed = [];

    /** row on the list => entries of [status, time, remark] */
    private array $logs = [];

    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Sleep::fake();
        config(['services.dms.live_sync' => true]);
        // 4:45 PM in Kathmandu.
        $this->travelTo(Carbon::parse('2026-12-25 11:00:00', 'UTC'));

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'tracking@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'timezone' => 'Asia/Kathmandu',
            'created_by_id' => $this->admin->id,
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['banking'], $this->admin);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => 'dms_sync'], ['enabled' => true]);
        DmsSyncConfig::create([
            'company_id' => $this->company->id, 'sync_enabled' => true,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1',
        ]);
        $this->path = "/api/companies/{$this->company->id}/dms-sync/tracking-link";

        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => match (true) {
            (bool) preg_match('#/package/view/(\d+)#', $r->url(), $m) => $this->logPage((int) $m[1]),
            str_contains($r->url(), '/dmsadmin/package') => Http::response($this->list($r->data())),
            $r->method() === 'POST' => Http::response('<a href="/dmsadmin/logout">Logout</a>'),
            default => Http::response('<form><input name="_token" value="t"><input name="username"><input name="password"></form>'),
        });
    }

    private function list(array $q): string
    {
        $rows = ($q['match_with'] ?? '') === 'modified' && ! isset($q['package_type']) && (int) ($q['page'] ?? 1) === 1
            ? ($this->changed[$q['from_date']] ?? []) : [];
        $html = '<table class="table packages-list"><tr>';
        foreach (['Package ID', 'Status', 'Vendor Name', 'Customer Name', 'Customer Mobile', 'Customer Address', 'Package Amount', 'Created Date', 'Package Type'] as $h) {
            $html .= "<th>$h</th>";
        }
        foreach ($rows as $i => $row) {
            $html .= "</tr><tr data-href=\"https://dms.example.test/dmsadmin/package/view/$i\">";
            foreach ([...$row, 'Outside Valley'] as $cell) {
                $html .= "<td>$cell</td>";
            }
        }

        return $html.'</tr></table>';
    }

    /** The parcel's own page, newest entry first. The list numbers its rows 0, 1, 2. */
    private function logPage(int $row)
    {
        $this->opened[] = $row;
        $html = '<table><tr><th>User Name</th><th>Package Status</th><th>Remarks</th><th>Date &amp; Time</th></tr>';
        foreach ($this->logs[$row] ?? [] as [$status, $at, $remark]) {
            $html .= "<tr><td>Ram Rider</td><td>$status</td><td>$remark</td><td>$at</td></tr>";
        }

        return Http::response($html.'</table>');
    }

    private function parcel(string $id, string $status, string $mobile = '9812345678'): array
    {
        return [$id, $status, 'Girliyapa (Head Office)', 'Sita Secret', $mobile, 'Hidden Tole 5', '4321', '2026/12/23'];
    }

    private function makeLink(): string
    {
        Sanctum::actingAs($this->admin);
        $url = $this->postJson($this->path)->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);

        return $q['key'];
    }

    private function ask(string $key, string $phone)
    {
        return $this->withToken($key)->postJson('/api/parcel-tracking', ['phone' => $phone]);
    }

    public function test_nothing_is_read_until_a_link_is_made(): void
    {
        $this->artisan('dms:track-parcels')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_a_customer_finds_the_parcel_and_nothing_personal(): void
    {
        $key = $this->makeLink();
        $this->changed['2026-12-25'] = [$this->parcel('AAA1', 'Ready to Deliver', '9812345678 / 984-1111111'), $this->parcel('BBB1', 'In Transit', '9800000000')];
        $this->changed['2026-12-24'] = [$this->parcel('OLD1', 'Invoiced # 27215')];
        $this->artisan('dms:track-parcels')->assertSuccessful();

        $answer = $this->ask($key, '+977 9812345678')->assertOk();
        $booked = ['step' => 'booked', 'status' => null, 'at' => '2026-12-23', 'why' => null, 'until' => null];
        $answer->assertJsonPath('parcels', [
            ['shop' => 'Girliyapa', 'step' => 'with_rider', 'status' => 'Ready to Deliver', 'partner' => null, 'since' => '2026-12-25', 'booked_on' => '2026-12-23', 'why' => null, 'until' => null,
                'journey' => [$booked, ['step' => 'with_rider', 'status' => 'Ready to Deliver', 'at' => '2026-12-25', 'why' => null, 'until' => null]],
                'ncm_id' => null, 'ncm_branch' => null, 'ncm_status' => null, 'ncm_on' => null],
            ['shop' => 'Girliyapa', 'step' => 'delivered', 'status' => 'Invoiced', 'partner' => null, 'since' => null, 'booked_on' => '2026-12-23', 'why' => null, 'until' => null,
                'journey' => [$booked, ['step' => 'delivered', 'status' => 'Invoiced', 'at' => null, 'why' => null, 'until' => null]],
                'ncm_id' => null, 'ncm_branch' => null, 'ncm_status' => null, 'ncm_on' => null],
        ]);
        foreach (['Sita', 'Hidden', '4321', '9812345678', 'AAA1', '27215'] as $private) {
            $this->assertStringNotContainsString($private, $answer->getContent());
        }
        $this->ask($key, '9841111111')->assertJsonCount(1, 'parcels');
        $this->ask($key, '9855555555')->assertOk()->assertJsonCount(0, 'parcels');
        $this->ask($key, '12345')->assertUnprocessable();
        $this->withToken($key)->postJson('/api/parcel-tracking', ['phone' => ['x']])->assertUnprocessable();
    }

    public function test_paperwork_shows_but_the_parcel_still_goes_two_weeks_after_its_delivery_and_older_days_never_win(): void
    {
        $key = $this->makeLink();
        $this->changed['2026-12-25'] = [$this->parcel('AAA1', 'Delivered')];
        $this->changed['2026-12-23'] = [$this->parcel('AAA1', 'Ready to Deliver')];
        $this->artisan('dms:track-parcels')->assertSuccessful();
        $this->ask($key, '9812345678')->assertJsonPath('parcels.0.step', 'delivered');

        $this->travel(1)->days();
        $this->changed = ['2026-12-26' => [$this->parcel('AAA1', 'Verified', '9822222222')]];
        $this->artisan('dms:track-parcels')->assertSuccessful();

        // The phone was corrected in the DMS, so the old one finds nothing.
        $this->ask($key, '9812345678')->assertJsonCount(0, 'parcels');
        $this->ask($key, '9822222222')->assertJsonPath('parcels.0.status', 'Verified')->assertJsonPath('parcels.0.since', '2026-12-26')
            ->assertJsonPath('parcels.0.journey.1.status', 'Delivered')->assertJsonPath('parcels.0.journey.2.status', 'Verified');
        $this->travel(14)->days();
        $this->ask($key, '9822222222')->assertJsonCount(0, 'parcels');
    }

    public function test_the_days_before_fill_in_and_then_stop(): void
    {
        $this->makeLink();
        for ($i = 0; $i < 9; $i++) {
            $this->artisan('dms:track-parcels')->assertSuccessful();
        }
        $this->assertSame('2026-12-04', ParcelTrackingLink::first()->read_back_to->format('Y-m-d'));
    }

    public function test_a_wrong_replaced_or_switched_off_key_finds_nothing(): void
    {
        $old = $this->makeLink();
        $new = $this->makeLink();
        $this->ask($old, '9812345678')->assertNotFound();
        $this->ask('', '9812345678')->assertNotFound();
        $this->ask($new, '9812345678')->assertOk();

        Sanctum::actingAs($this->admin);
        $this->putJson($this->path, ['enabled' => false])->assertOk()->assertJsonMissingPath('link.secret_hash');
        $this->ask($new, '9812345678')->assertNotFound();
    }

    public function test_a_failed_reading_keeps_what_was_known_and_says_why(): void
    {
        $this->makeLink();
        $this->changed['2026-12-25'] = [$this->parcel('AAA1', 'In Transit')];
        $this->artisan('dms:track-parcels')->assertSuccessful();
        DmsSyncConfig::query()->update(['sync_enabled' => false]);
        $this->artisan('dms:track-parcels')->assertFailed();

        $this->assertSame(1, TrackedParcel::count());
        $this->assertStringContainsString('DMS Sync', ParcelTrackingLink::first()->problem);
    }

    public function test_the_first_reading_does_not_wait_and_is_not_repeated(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 17:40:00', 'UTC')); // 11:25 PM in Kathmandu
        $this->changed['2026-12-25'] = [$this->parcel('AAA1', 'In Transit')];
        $this->artisan('dms:track-parcels --new')->assertSuccessful();
        Http::assertNothingSent();

        $key = $this->makeLink();
        $this->artisan('dms:track-parcels --new')->assertSuccessful();
        $this->ask($key, '9812345678')->assertJsonCount(1, 'parcels');

        $sent = count(Http::recorded());
        $this->artisan('dms:track-parcels --new')->assertSuccessful();
        $this->assertCount($sent, Http::recorded());

        ParcelTrackingLink::query()->update(['read_at' => null, 'problem' => 'The DMS did not answer.']);
        $this->artisan('dms:track-parcels --new')->assertSuccessful();
        $this->assertCount($sent, Http::recorded());
    }

    public function test_the_whole_way_with_times_and_why_it_is_late(): void
    {
        $key = $this->makeLink();
        $this->changed['2026-12-25'] = [$this->parcel('AAA1', 'Postponed')];
        $this->logs[0] = [
            ['Postponed', 'December 25, 2026 01:10 PM', 'dec 27 receive, ask Hari 9800000009'],
            ['Call Not Received', 'December 24, 2026 04:00 PM', 'switched off'],
            ['Call Not Received', 'December 24, 2026 02:00 PM', 'call not received'],
            ['Ready to Deliver', 'December 24, 2026 11:00 AM', ''],
            ['Warehouse', 'December 23, 2026 07:15 PM', ''],
            ['Receive', 'December 23, 2026 06:30 PM', ''],
            ['Ready to Pick', 'December 23, 2026 10:00 AM', ''],
        ];
        $this->artisan('dms:track-parcels')->assertSuccessful();

        $answer = $this->ask($key, '9812345678')->assertOk();
        $answer->assertJsonPath('parcels.0.step', 'postponed')->assertJsonPath('parcels.0.until', '2026-12-27')
            ->assertJsonPath('parcels.0.journey', [
                ['step' => 'booked', 'status' => 'Ready to Pick', 'at' => '2026-12-23T10:00', 'why' => null, 'until' => null],
                ['step' => 'at_office', 'status' => 'Receive', 'at' => '2026-12-23T18:30', 'why' => null, 'until' => null],
                ['step' => 'at_office', 'status' => 'Warehouse', 'at' => '2026-12-23T19:15', 'why' => null, 'until' => null],
                ['step' => 'with_rider', 'status' => 'Ready to Deliver', 'at' => '2026-12-24T11:00', 'why' => null, 'until' => null],
                ['step' => 'no_answer', 'status' => 'Call Not Received', 'at' => '2026-12-24T14:00', 'why' => 'phone_off', 'until' => null],
                ['step' => 'postponed', 'status' => 'Postponed', 'at' => '2026-12-25T13:10', 'why' => null, 'until' => '2026-12-27'],
            ]);
        foreach (['Hari', '9800000009', 'Ram', 'ask'] as $private) {
            $this->assertStringNotContainsString($private, $answer->getContent());
            $this->assertStringNotContainsString($private, TrackedParcel::all()->toJson().json_encode(TrackedParcel::pluck('journey')));
        }

        // Nothing new the same day opens nothing; a late parcel touched the next day is opened again.
        $this->assertSame([0], $this->opened);
        $this->artisan('dms:track-parcels')->assertSuccessful();
        $this->assertSame([0], $this->opened);
        $this->travel(1)->days();
        $this->changed = ['2026-12-26' => [$this->parcel('AAA1', 'Postponed')]];
        $this->artisan('dms:track-parcels')->assertSuccessful();
        $this->assertSame([0, 0], $this->opened);
    }

    public function test_a_page_that_fails_costs_only_its_own_times(): void
    {
        $key = $this->makeLink();
        $this->changed['2026-12-25'] = [$this->parcel('AAA1', 'In Transit')];
        $this->artisan('dms:track-parcels')->assertSuccessful();
        $this->ask($key, '9812345678')->assertJsonPath('parcels.0.journey.1', ['step' => 'on_the_way', 'status' => 'In Transit', 'at' => '2026-12-25', 'why' => null, 'until' => null]);
    }

    public function test_nepal_can_move_is_asked_when_the_dms_stops_knowing(): void
    {
        $key = $this->makeLink();
        $this->changed['2026-12-25'] = [$this->parcel('AAA1', 'In Transit')];
        $this->artisan('dms:track-parcels')->assertSuccessful();
        $order = NcmOrder::create(['company_id' => $this->company->id, 'ncm_order_id' => '77', 'vendor_order_ref' => 'AAA1',
            'destination_branch' => 'BHAIRAHAWA', 'ncm_status' => 'Arrived', 'payment_bucket' => 'in_transit', 'match_status' => 'unmatched']);
        NcmOrder::create(['company_id' => $this->company->id, 'ncm_order_id' => '78', 'vendor_order_ref' => 'AAA1',
            'destination_branch' => 'DAMAK', 'ncm_status' => 'Cancelled', 'payment_bucket' => 'cancelled', 'match_status' => 'unmatched']);
        // The status stays what the DMS says.
        $this->ask($key, '9812345678')->assertJsonPath('parcels.0.status', 'In Transit')->assertJsonPath('parcels.0.partner', 'at_branch')
            ->assertJsonPath('parcels.0.ncm_id', '77')->assertJsonPath('parcels.0.ncm_branch', 'BHAIRAHAWA')
            ->assertJsonPath('parcels.0.ncm_status', 'Arrived')->assertJsonPath('parcels.0.ncm_on', null)
            ->assertJsonCount(2, 'parcels.0.journey');
        $order->update(['ncm_status' => 'Delivered 25/12/2026', 'payment_bucket' => 'cod_pending']);
        $this->ask($key, '9812345678')->assertJsonPath('parcels.0.status', 'In Transit')->assertJsonPath('parcels.0.partner', 'delivered')
            ->assertJsonPath('parcels.0.ncm_status', 'Delivered')->assertJsonPath('parcels.0.ncm_on', '2026-12-25');

        // On its way back: NCM gives it a second order, whose status is the one that counts.
        $order->update(['ncm_status' => 'Moved to return number', 'payment_bucket' => 'cancelled']);
        $this->ask($key, '9812345678')->assertJsonPath('parcels.0.ncm_id', '77')->assertJsonPath('parcels.0.ncm_status', null);
        $back = NcmOrder::create(['company_id' => $this->company->id, 'ncm_order_id' => '77-RTV', 'vendor_order_ref' => 'AAA1',
            'destination_branch' => 'BHAIRAHAWA', 'ncm_status' => 'Dispatched', 'payment_bucket' => 'in_transit', 'match_status' => 'unmatched']);
        $this->ask($key, '9812345678')->assertJsonPath('parcels.0.ncm_id', '77')->assertJsonPath('parcels.0.ncm_status', 'Return: Dispatched')
            ->assertJsonPath('parcels.0.partner', 'returning');
        $back->update(['ncm_status' => 'Return stopped', 'payment_bucket' => 'cancelled']);
        $order->update(['ncm_status' => 'Sent for Delivery', 'payment_bucket' => 'in_transit']);
        $this->ask($key, '9812345678')->assertJsonPath('parcels.0.ncm_status', 'Sent for Delivery')->assertJsonPath('parcels.0.partner', 'out');
        // Somebody's note is not a status.
        $order->update(['ncm_status' => 'Call Sita 9812345678']);
        $this->ask($key, '9812345678')->assertJsonPath('parcels.0.ncm_status', null);
    }

    public function test_steps_kept_before_the_words_are_read_again(): void
    {
        $key = $this->makeLink();
        $this->changed['2026-12-25'] = [$this->parcel('AAA1', 'Warehouse')];
        $this->logs[0] = [['Warehouse', 'December 25, 2026 01:10 PM', ''], ['Receive', 'December 25, 2026 01:00 PM', ''], ['Picked', 'December 24, 2026 01:00 PM', '']];
        $this->artisan('dms:track-parcels')->assertSuccessful();
        $old = fn (string $step, string $at) => ['step' => $step, 'at' => $at, 'why' => null, 'until' => null];
        TrackedParcel::query()->update(['journey' => json_encode([$old('picked_up', '2026-12-24T13:00'), $old('at_office', '2026-12-25T13:00')])]);
        $this->ask($key, '9812345678')->assertJsonPath('parcels.0.status', 'Warehouse')
            ->assertJsonPath('parcels.0.journey.1.status', null)->assertJsonPath('parcels.0.journey.2.status', 'Warehouse');

        (require database_path('migrations/2026_12_26_000010_read_tracked_parcels_again_for_the_dms_words.php'))->up();
        $this->artisan('dms:track-parcels --new')->assertSuccessful();
        $words = array_column($this->ask($key, '9812345678')->json('parcels.0.journey'), 'status');
        $this->assertSame([null, 'Picked', 'Receive', 'Warehouse'], $words);
    }

    public function test_notes_become_one_of_our_own_reasons(): void
    {
        foreach (['call not received after reaching at a location' => 'no_answer', 'switched off' => 'phone_off',
            'location change to chitwan' => 'address', 'hold by vendor' => 'shop_hold', 'Coustmor not in location' => 'away',
            'Bato banda voli re' => 'road', 'Hold for 1 week' => 'on_hold', 'Ma nam 98123' => null, '' => null] as $note => $why) {
            $this->assertSame($why, DelayReason::of($note, 'postponed'), $note);
        }
        $this->assertSame('by_shop', DelayReason::of('cancel by vendor', 'cancelled'));
        $this->assertSame('by_customer', DelayReason::of('Cancelled by costumer Location ma', 'cancelled'));
        $this->assertNull(DelayReason::of('call not received', 'with_rider'));

        $written = CarbonImmutable::parse('2026-12-24 18:00', 'Asia/Kathmandu');
        foreach (['dec 25 receive' => '2026-12-25', 'dec 26/27 receive' => '2026-12-26', 'dec 25 or 27 receive' => '2026-12-25',
            '2 jan receive' => '2027-01-02', '18 nov receive' => null, 'dec 45' => null, 'marg 5' => null, 'call not received' => null] as $note => $day) {
            $this->assertSame($day, DelayReason::until($note, $written), $note);
        }
        $this->assertTrue(DelayReason::isPassedOn('forward to next customer 9700000000'));
    }

    public function test_every_status_has_a_step_a_customer_understands(): void
    {
        foreach (['Ready_To-Pick ' => 'booked', 'Invoiced # 5' => 'delivered', 'Online Pay (Vendor)' => 'delivered',
            'Call Not Received' => 'no_answer', 'Returned to Warehouse' => 'returning', 'Delivery Return Receive' => 'returning',
            'Something New' => 'with_us'] as $status => $step) {
            $this->assertSame($step, ParcelStep::of($status), $status);
        }
        foreach (['Ready to Deliver ' => 'Ready to Deliver', 'Invoiced # 27215' => 'Invoiced', "Call  Not\nReceived" => 'Call Not Received',
            'Something New' => 'Something New', 'Call 9800000000' => null, ' ' => null] as $status => $words) {
            $this->assertSame($words, ParcelStep::words($status), $status);
        }
    }
}
