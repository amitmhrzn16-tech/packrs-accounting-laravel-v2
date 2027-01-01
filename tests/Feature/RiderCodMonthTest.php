<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DailyCollection;
use App\Models\DmsPackage;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncLog;
use App\Models\DmsVendorAccount;
use App\Models\JournalEntry;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\FiscalPeriodService;
use App\Services\Dms\DmsClient;
use App\Services\Dms\DmsPackageRecord;
use App\Services\Dms\DmsRiderAssignmentClient;
use App\Services\Dms\DmsRiderAssignmentSyncService;
use App\Services\Dms\DmsRiderOpenParcelsClient;
use App\Services\Dms\DmsVendorClient;
use App\Services\Dms\PrepaidRiderParcels;
use App\Services\Dms\RiderHandIn;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Rider COD Check for a whole month, parcels submitted against the DMS, and
 * amounts the DMS lowers after the rider handed in.
 *
 * What must never slip: reading old days changes only what the office sees,
 * and a day that matches because an amount went away is marked.
 */
class RiderCodMonthTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private DmsSyncConfig $config;

    private Staff $ravi;

    /** @var DmsPackageRecord[] what the DMS has, whatever the day */
    public array $rows = [];

    /** @var list<string> each day read */
    public array $asked = [];

    public int $openReads = 0;

    /** @var list<string> days the DMS does not answer for */
    public array $broken = [];

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2027-01-01 08:00:00');
        Carbon::setTestNow('2027-01-01 08:00:00');
        config(['services.dms.live_sync' => true]);
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'month@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Month', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $admin->id,
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['banking'], $admin);
        $periods = app(FiscalPeriodService::class);
        $periods->createPeriodsForYear($periods->ensureYearForDate($this->company, CarbonImmutable::parse('2026-12-15')));

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1', 'sync_enabled' => true,
        ]);
        $this->ravi = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ravi', 'position' => 'Rider',
            'is_active' => true, 'created_by' => $admin->id,
        ]);

        $this->app->instance(DmsClient::class, new class($this) implements DmsClient, DmsRiderAssignmentClient, DmsRiderOpenParcelsClient, DmsVendorClient
        {
            public function __construct(private RiderCodMonthTest $test) {}

            public function fetchRiderAssignments(DmsSyncConfig $config, string $from, string $to): array
            {
                $this->test->asked[] = $from === $to ? $from : "{$from}..{$to}";
                if (in_array($from, $this->test->broken, true)) {
                    throw new RuntimeException('The panel did not answer.');
                }

                return array_values(array_filter($this->test->rows, fn ($r) => $r->deliveryDate >= $from && $r->deliveryDate <= $to));
            }

            public function fetchRiderOpenParcels(DmsSyncConfig $config): array
            {
                $this->test->openReads++;

                return [];
            }

            public function fetchDeliveries(DmsSyncConfig $config, string $date): array
            {
                return [];
            }

            public function fetchPackages(DmsSyncConfig $config, string $from, string $to, ?DmsVendorAccount $vendor = null): array
            {
                return [];
            }

            public function fetchVendors(DmsSyncConfig $config): array
            {
                return [];
            }
        });
        Sanctum::actingAs($admin);
    }

    private function row(string $number, string $date, float $cod, string $status = 'Delivered'): DmsPackageRecord
    {
        return new DmsPackageRecord(
            packageNumber: $number, vendorName: 'Test Shop', status: $status, codAmount: $cod,
            riderName: 'Ravi', createdDate: $date, deliveryDate: $date,
        );
    }

    private function read(string $date): void
    {
        app(DmsRiderAssignmentSyncService::class)->sync($this->config->fresh(), $date, $date, null, false);
    }

    private function handedIn(string $date, float $cash, int $parcels = 0): DailyCollection
    {
        return DailyCollection::create([
            'company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => $date,
            'cash_in' => $cash, 'fonepay_in' => 0, 'total_parcels' => $parcels, 'delivery_count' => $parcels, 'status' => 'approved',
        ]);
    }

    private function url(string $path): string
    {
        return "/api/companies/{$this->company->id}/dms-sync/{$path}";
    }

    private function day(string $date): array
    {
        return $this->getJson($this->url("rider-settlements?from={$date}&to={$date}"))->assertOk()->json('data.0');
    }

    private function requested(): void
    {
        $this->artisan('dms:sync-riders', ['--requested' => true]);
    }

    // ── A whole month ───────────────────────────────────────────────────────

    public function test_a_month_is_read_one_day_a_run_and_says_where_it_is(): void
    {
        $this->rows = [$this->row('P-1', '2026-12-01', 1000), $this->row('P-31', '2026-12-31', 500)];

        $this->postJson($this->url('riders/run-month'), ['month' => '2026-12'])->assertStatus(202)
            ->assertJson(['queued' => true, 'from' => '2026-12-01', 'to' => '2026-12-31']);
        $this->assertSame([], $this->asked, 'The page never reads the DMS itself');
        $this->postJson($this->url('riders/run-month'), ['month' => '2026-11'])->assertStatus(422);

        $this->requested();
        $this->requested();
        $this->assertSame(['2026-12-01', '2026-12-02'], $this->asked);
        $this->assertSame(0, $this->openReads, 'Parcels still out are left to the hourly run');
        $this->getJson($this->url('rider-settlements/month?month=2026-12'))->assertOk()
            ->assertJsonPath('reading.next', '2026-12-03')->assertJsonPath('days_read', 1);

        for ($i = 0; $i < 32; $i++) {
            $this->requested();
        }
        $this->assertCount(31, $this->asked);
        $done = $this->getJson($this->url('rider-settlements/month?month=2026-12'))->assertOk()->json();
        $this->assertNull($done['reading']);
        $this->assertSame('Ravi', $done['riders'][0]['name']);
        $this->assertEquals(1500, $done['riders'][0]['delivered_cod']);
        $this->assertEquals(-1500, $done['totals']['difference']);
        $this->assertCount(2, $done['riders'][0]['days']);
    }

    public function test_a_day_that_fails_is_tried_three_times_and_does_not_stop_the_month(): void
    {
        $this->config->update(['riders_history_next' => '2026-12-30', 'riders_history_to' => '2026-12-31']);
        $this->broken = ['2026-12-30'];

        for ($i = 0; $i < 5; $i++) {
            $this->requested();
        }

        $this->assertSame(['2026-12-30', '2026-12-30', '2026-12-30', '2026-12-31'], $this->asked);
        $this->assertNull($this->config->fresh()->riders_history_next);
        $this->assertSame(3, DmsSyncLog::where('status', 'failed')->count());
    }

    public function test_a_day_asked_for_goes_before_the_rest_of_the_month(): void
    {
        $this->config->update(['riders_history_next' => '2026-12-05', 'riders_history_to' => '2026-12-31']);
        $this->postJson($this->url('riders/run'), ['from' => '2026-12-20', 'to' => '2026-12-20'])->assertStatus(202);

        $this->requested();
        $this->requested();

        $this->assertSame(['2026-12-20', '2026-12-05'], $this->asked);
    }

    public function test_only_a_month_of_the_last_year_can_be_asked_for(): void
    {
        foreach (['2027-02', '2025-12'] as $month) {
            $this->postJson($this->url('riders/run-month'), ['month' => $month])->assertStatus(422);
        }
        config(['services.dms.live_sync' => false]);
        $this->postJson($this->url('riders/run-month'), ['month' => '2026-12'])->assertStatus(422);
        $this->assertNull($this->config->fresh()->riders_history_next);
    }

    /** Old days are for the office to look at. Riders and the books are left as they were. */
    public function test_reading_old_days_asks_nothing_of_riders_and_drafts_nothing(): void
    {
        $this->config->update(['post_rider_settlements' => true]);
        $this->rows = [$this->row('OLD', '2026-12-02', 700), $this->row('NEW', '2026-12-21', 900)];
        $this->read('2026-12-21');
        $this->assertSame(1, JournalEntry::withoutGlobalScope('company')->count());
        $this->assertSame('2026-12-21', (new RiderHandIn($this->ravi->fresh()))->countedFrom());

        $this->postJson($this->url('riders/run-month'), ['month' => '2026-12'])->assertStatus(202);
        $this->requested();
        $this->requested();

        $this->assertDatabaseHas('dms_rider_settlements', ['delivered_cod' => 700, 'posting_status' => 'off']);
        $this->assertSame(1, JournalEntry::withoutGlobalScope('company')->count(), 'No entry for a day only looked at');
        $mine = new RiderHandIn($this->ravi->fresh());
        $this->assertSame('2026-12-21', $mine->countedFrom());
        $this->assertNotContains('2026-12-02', array_column($mine->days(), 'date'));
        $this->assertEquals(900, $mine->totals('2026-12-01', '2026-12-31')['dms_collection']);

        // Asked for by its own date, it counts like any other day again.
        $this->postJson($this->url('riders/run'), ['from' => '2026-12-02', 'to' => '2026-12-02'])->assertStatus(202);
        $this->requested();
        $this->assertSame('2026-12-02', (new RiderHandIn($this->ravi->fresh()))->countedFrom());
        $this->assertSame(2, JournalEntry::withoutGlobalScope('company')->count());
    }

    public function test_the_week_before_yesterday_is_read_again_but_never_a_day_before_the_first(): void
    {
        $this->artisan('dms:sync-riders', ['--recheck' => true]);
        $this->assertSame([], $this->asked, 'Nothing read yet, so nothing to read again');

        $this->rows = [$this->row('P-1', '2026-12-28', 100)];
        $this->read('2026-12-28');
        $this->asked = [];
        $this->artisan('dms:sync-riders', ['--recheck' => true]);

        $this->assertSame(['2026-12-28', '2026-12-29', '2026-12-30'], $this->asked);
    }

    // ── Parcels submitted, by status ────────────────────────────────────────

    public function test_submitted_parcels_stand_beside_the_dms_total_for_each_status(): void
    {
        $date = '2026-12-20';
        $this->rows = [
            $this->row('D-1', $date, 500), $this->row('D-2', $date, 300, 'Verified'),
            $this->row('O-1', $date, 200, 'Online Pay'), $this->row('V-1', $date, 200, 'Online Pay (Vendor)'),
            $this->row('C-1', $date, 400, 'Cancelled'),
        ];
        $this->handedIn($date, 800, 4);
        $this->read($date);

        $day = $this->day($date);

        $this->assertSame(4, $day['submitted']['total']);
        $this->assertSame(5, $day['parcels_total']);
        $this->assertSame(['delivered' => 2, 'online_pay' => 1, 'online_pay_vendor' => 1, 'cancelled' => 1, 'prepaid' => 0], $day['by_status']);
        $this->assertSame([], $day['lowered']);

        $month = $this->getJson($this->url('rider-settlements/month?month=2026-12'))->assertOk()->json('totals');
        $this->assertSame([4, 5, 1], [$month['submitted'], $month['parcels_total'], $month['by_status']['cancelled']]);
    }

    // ── An amount that goes away after the rider handed in ──────────────────

    public function test_a_day_that_matches_only_because_an_amount_went_to_zero_is_marked(): void
    {
        $date = '2026-12-20';
        $this->rows = [$this->row('A', $date, 1000), $this->row('B', $date, 500)];
        // The rider keeps 1,000 back. Short, as it should be.
        $this->handedIn($date, 500, 2);
        $this->read($date);
        $this->assertSame('short', $this->day($date)['status']);

        Carbon::setTestNow('2027-01-01 09:00:00');
        CarbonImmutable::setTestNow('2027-01-01 09:00:00');
        $this->rows[0] = $this->row('A', $date, 0);
        $this->read($date);

        $day = $this->day($date);
        $this->assertSame('matched', $day['status'], 'The figures themselves stay the DMS\'s own');
        $this->assertCount(1, $day['lowered']);
        $this->assertEquals(['A', 1000, 0, 1000, true], [
            $day['lowered'][0]['package_number'], $day['lowered'][0]['before'], $day['lowered'][0]['now'],
            $day['lowered'][0]['missing'], $day['lowered'][0]['after_submission'],
        ]);

        // Read again with the same 0: still marked, with the time it was first seen.
        Carbon::setTestNow('2027-01-01 10:00:00');
        CarbonImmutable::setTestNow('2027-01-01 10:00:00');
        $this->read($date);
        $this->assertSame($day['lowered'], $this->day($date)['lowered']);

        // Put back in the DMS, it is short again and nothing is marked.
        $this->rows[0] = $this->row('A', $date, 1000);
        $this->read($date);
        $this->assertSame(['short', []], [$this->day($date)['status'], $this->day($date)['lowered']]);
    }

    public function test_a_parcel_moved_to_cancelled_at_zero_shows_what_it_was(): void
    {
        $date = '2026-12-20';
        $this->rows = [$this->row('A', $date, 1000), $this->row('B', $date, 500)];
        $this->read($date);
        $this->rows[0] = $this->row('A', $date, 0, 'Cancelled');
        $this->read($date);

        $lowered = $this->day($date)['lowered'];

        $this->assertEquals([1000, 0, 'Cancelled', false], [$lowered[0]['before'], $lowered[0]['now'], $lowered[0]['status'], $lowered[0]['after_submission']]);
    }

    public function test_a_parcel_first_read_at_zero_is_compared_with_the_package_list(): void
    {
        $date = '2026-12-03';
        foreach ([['A', $date], ['B', null]] as [$number, $delivered]) {
            DmsPackage::create([
                'company_id' => $this->company->id, 'package_number' => $number, 'vendor_name' => 'Test Shop',
                'status' => 'Delivered', 'cod_amount' => 800, 'delivery_date' => $delivered,
            ]);
        }
        $this->rows = [$this->row('A', $date, 0), $this->row('B', $date, 0), $this->row('C', $date, 0)];
        $this->read($date);

        // B was read before it was delivered, when its amount could still change.
        $this->assertSame(['A'], array_column($this->day($date)['lowered'], 'package_number'));
    }

    public function test_cash_the_dms_later_calls_paid_is_marked_and_still_counted(): void
    {
        $date = '2026-12-20';
        $this->rows = [$this->row('A', $date, 1000)];
        $this->read($date);
        app(PrepaidRiderParcels::class)->store($this->company->id, [$this->row('A', $date, 1000)->statusChangedOn('2026-12-22')]);

        $day = $this->day($date);

        $this->assertEquals(1000, $day['delivered_cod']);
        $this->assertEquals([1000, 0, 0], [$day['lowered'][0]['before'], $day['lowered'][0]['now'], $day['lowered'][0]['missing']]);
        $this->assertSame(1, DmsRiderAssignment::count());
    }

    public function test_an_amount_that_goes_up_is_not_marked(): void
    {
        $this->rows = [$this->row('A', '2026-12-20', 500)];
        $this->read('2026-12-20');
        $this->rows = [$this->row('A', '2026-12-20', 900)];
        $this->read('2026-12-20');

        $this->assertSame([], $this->day('2026-12-20')['lowered']);
        $this->assertSame(1, DmsRiderSettlement::count());
    }
}
