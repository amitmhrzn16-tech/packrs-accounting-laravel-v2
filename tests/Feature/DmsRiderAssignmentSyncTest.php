<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\DmsPackage;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderLink;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\JournalEntry;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\BackfillService;
use App\Services\Accounting\CodClearingAccounts;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\FiscalPeriodService;
use App\Services\Accounting\PostingService;
use App\Services\Dms\DmsClient;
use App\Services\Dms\DmsPackageRecord;
use App\Services\Dms\DmsRiderAssignmentClient;
use App\Services\Dms\DmsRiderAssignmentSyncService;
use App\Services\Dms\DmsRiderOpenParcelsClient;
use App\Services\Dms\DmsVendorClient;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\RiderSettlementService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The DMS's rider assignments reach the accounting app: one row per parcel,
 * one settlement per rider per day, and, only when switched on, a draft entry
 * that the sync may redraft but never change once a person has posted it.
 *
 * Runs on the in-memory test database, never on the live books.
 */
class DmsRiderAssignmentSyncTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private DmsSyncConfig $config;

    private string $date = '2026-12-15';

    /** What the fake DMS returns, changed between runs by a test. */
    private array $rows = [];

    /** The parcels the fake DMS shows riders holding now, as Postponed and the like. */
    private array $openRows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'riders@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Rider Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['banking'], $this->admin);

        // Whatever day CI runs on, the test date needs an open period.
        $periods = app(FiscalPeriodService::class);
        $periods->createPeriodsForYear($periods->ensureYearForDate($this->company, CarbonImmutable::parse($this->date)));

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master',
            'dms_password' => 'secret',
            'branch_id' => '1',
            'sync_enabled' => true,
        ]);

        $test = $this;
        $this->app->instance(DmsClient::class, new class($test) implements DmsRiderAssignmentClient, DmsRiderOpenParcelsClient, DmsVendorClient
        {
            public function __construct(private DmsRiderAssignmentSyncTest $test) {}

            public function fetchRiderAssignments(DmsSyncConfig $config, string $from, string $to): array
            {
                return $this->test->dmsRows();
            }

            public function fetchRiderOpenParcels(DmsSyncConfig $config): array
            {
                return $this->test->openDmsRows();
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
    }

    /** @return DmsPackageRecord[] */
    public function dmsRows(): array
    {
        return $this->rows;
    }

    /** @return DmsPackageRecord[] */
    public function openDmsRows(): array
    {
        return $this->openRows;
    }

    private function withStatus(string $number, string $rider, float $cod, string $status, bool $onTheDay = true): DmsPackageRecord
    {
        return new DmsPackageRecord(
            packageNumber: $number, vendorName: 'Girliyapa', status: $status, codAmount: $cod,
            riderName: $rider, createdDate: '2026-12-10', deliveryDate: $onTheDay ? $this->date : null,
        );
    }

    private function parcel(string $number, string $rider, float $cod, bool $delivered = true, string $vendor = 'Girliyapa'): DmsPackageRecord
    {
        return new DmsPackageRecord(
            packageNumber: $number,
            vendorName: $vendor,
            status: $delivered ? 'Delivered' : 'Ready to Deliver',
            codAmount: $cod,
            riderName: $rider,
            createdDate: '2026-12-14',
            deliveryDate: $delivered ? $this->date : null,
        );
    }

    private function rider(string $name): Staff
    {
        return Staff::create([
            'company_id' => $this->company->id, 'name' => $name,
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    private function handedIn(Staff $rider, float $cash, float $fonepay = 0): DailyCollection
    {
        return DailyCollection::create([
            'company_id' => $this->company->id, 'staff_id' => $rider->id,
            'date' => $this->date, 'cash_in' => $cash, 'fonepay_in' => $fonepay, 'status' => 'approved',
        ]);
    }

    private function sync(): array
    {
        return app(DmsRiderAssignmentSyncService::class)->sync($this->config->fresh(), $this->date, $this->date);
    }

    private function settlement(string $rider): DmsRiderSettlement
    {
        return DmsRiderSettlement::where('company_id', $this->company->id)
            ->where('rider_key', DmsRiderAssignmentSyncService::riderKey($rider))
            ->firstOrFail();
    }

    private function entriesFor(DmsRiderSettlement $s)
    {
        return JournalEntry::withoutGlobalScope('company')
            ->where('source_type', RiderSettlementService::SOURCE_TYPE)
            ->where('source_id', RiderSettlementService::sourceId($s->id))
            ->get();
    }

    // ── Assignments ─────────────────────────────────────────────────────────

    public function test_each_parcel_is_stored_once_with_its_rider_and_the_rider_reaches_the_package(): void
    {
        $ravi = $this->rider('Ravi Shrestha');

        // Stored earlier by the package sync from a report with no rider.
        DmsPackage::create([
            'company_id' => $this->company->id, 'package_number' => 'P-1',
            'vendor_name' => 'Girliyapa', 'status' => 'Delivered', 'cod_amount' => 1000,
        ]);

        $this->rows = [$this->parcel('P-1', 'Ravi  Shrestha', 1000), $this->parcel('P-2', 'Ravi Shrestha', 500)];
        $first = $this->sync();
        $again = $this->sync();

        $this->assertSame(2, $first['assignments']);
        $this->assertSame(1, $first['packages_filled']);
        $this->assertSame(0, $again['packages_filled']);
        $this->assertSame(2, DmsRiderAssignment::where('company_id', $this->company->id)->count());

        $p1 = DmsRiderAssignment::where('package_number', 'P-1')->first();
        $this->assertSame($ravi->id, $p1->staff_id, 'Extra spaces in the DMS name still find the staff record');
        $this->assertSame($this->date, $p1->assigned_date->toDateString());
        $this->assertSame('Ravi  Shrestha', DmsPackage::where('package_number', 'P-1')->value('rider_name'));
    }

    public function test_a_parcel_moved_to_another_rider_keeps_the_first_rider(): void
    {
        $this->rider('Ravi');
        $this->rider('Sita');

        $this->rows = [$this->parcel('P-1', 'Ravi', 1000, delivered: false)];
        $this->sync();

        $this->rows = [$this->parcel('P-1', 'Sita', 1000)];
        $result = $this->sync();

        $p1 = DmsRiderAssignment::where('package_number', 'P-1')->first();
        $this->assertSame(1, $result['reassigned']);
        $this->assertSame('Sita', $p1->rider_name);
        $this->assertSame('Ravi', $p1->previous_rider_name);
    }

    // ── Settlements ─────────────────────────────────────────────────────────

    public function test_each_riders_day_is_set_against_what_they_handed_in(): void
    {
        $ravi = $this->rider('Ravi');
        $sita = $this->rider('Sita');
        $hari = $this->rider('Hari');

        $this->handedIn($ravi, 900, 300);   // 1,200 against 1,500: short 300
        $this->handedIn($hari, 250);        // 250 against 250: matched

        $this->rows = [
            $this->parcel('P-1', 'Ravi', 1000),
            $this->parcel('P-2', 'Ravi', 500),
            $this->parcel('P-3', 'Ravi', 700, delivered: false), // still out: no money yet
            $this->parcel('P-4', 'Sita', 400),
            $this->parcel('P-5', 'Hari', 250),
            $this->parcel('P-6', 'cancellation departs', 90),
        ];
        $this->sync();

        $r = $this->settlement('Ravi');
        $this->assertSame(DmsRiderSettlement::STATUS_SHORT, $r->status);
        $this->assertSame(2, $r->delivered_count);
        $this->assertEquals(1500, (float) $r->delivered_cod);
        $this->assertEquals(1200, (float) $r->handed_total);
        $this->assertEquals(-300, (float) $r->difference);

        $this->assertSame(DmsRiderSettlement::STATUS_NOT_HANDED_IN, $this->settlement('Sita')->status);
        $this->assertSame(DmsRiderSettlement::STATUS_MATCHED, $this->settlement('Hari')->status);
        $this->assertSame(DmsRiderSettlement::STATUS_UNKNOWN_RIDER, $this->settlement('cancellation departs')->status);

        // Posting is off by default: the tally is there, the books are not touched.
        $this->assertSame(DmsRiderSettlement::POSTING_OFF, $r->posting_status);
        $this->assertSame(0, JournalEntry::withoutGlobalScope('company')->where('source_type', RiderSettlementService::SOURCE_TYPE)->count());
    }

    public function test_a_rider_whose_parcels_vanish_from_a_refetch_drops_to_zero(): void
    {
        $this->rider('Ravi');
        $this->rows = [$this->parcel('P-1', 'Ravi', 1000)];
        $this->sync();

        DmsRiderAssignment::where('package_number', 'P-1')->delete();
        $this->rows = [];
        $this->sync();

        $this->assertEquals(0, (float) $this->settlement('Ravi')->delivered_cod);
    }

    public function test_a_rider_who_handed_money_in_with_no_parcel_still_gets_a_row(): void
    {
        $ravi = $this->rider('Ravi');
        $gita = $this->rider('Gita');
        $this->handedIn($ravi, 1000);
        $this->handedIn($gita, 650);

        $this->rows = [$this->parcel('P-1', 'Ravi', 1000)];
        $this->sync();

        $g = $this->settlement('Gita');
        $this->assertSame(DmsRiderSettlement::STATUS_OVER, $g->status);
        $this->assertEquals($gita->id, $g->staff_id);
        $this->assertSame(0, $g->delivered_count);
        $this->assertEquals(650, (float) $g->handed_total);
        $this->assertSame(DmsRiderSettlement::STATUS_MATCHED, $this->settlement('Ravi')->status);
        $this->assertSame(2, DmsRiderSettlement::where('company_id', $this->company->id)->count());
    }

    public function test_a_rider_the_dms_spells_shorter_still_reaches_their_staff_record(): void
    {
        $tej = $this->rider('tej bahadur saud');
        $this->handedIn($tej, 1000);

        $this->rows = [$this->parcel('P-1', 'Tej Saud', 1000)];
        $this->sync();

        $s = $this->settlement('Tej Saud');
        $this->assertSame($tej->id, $s->staff_id);
        $this->assertSame(DmsRiderSettlement::STATUS_MATCHED, $s->status);
        $this->assertSame(1, DmsRiderSettlement::where('company_id', $this->company->id)->count(),
            'The handover is not shown a second time under the staff name');
    }

    public function test_two_dms_spellings_of_one_rider_are_one_day_and_one_handover(): void
    {
        $ravi = $this->rider('ravi kumar shrestha');
        $this->handedIn($ravi, 1500);

        $this->rows = [
            $this->parcel('P-1', 'ravi shrestha', 1000),
            $this->parcel('P-2', 'Ravi Kumar Shrestha', 500),
        ];
        $this->sync();

        $rows = DmsRiderSettlement::where('company_id', $this->company->id)->get();
        $this->assertCount(1, $rows);
        $this->assertEquals(1500, (float) $rows->first()->delivered_cod);
        $this->assertEquals(1500, (float) $rows->first()->handed_total);
        $this->assertSame(DmsRiderSettlement::STATUS_MATCHED, $rows->first()->status);
    }

    public function test_a_link_set_by_hand_moves_the_day_onto_the_rider(): void
    {
        $roshan = $this->rider('roshan magarati');
        $this->handedIn($roshan, 700);

        $this->rows = [$this->parcel('P-1', 'Mangranti Roshan', 700)];
        $this->sync();

        $this->assertSame(DmsRiderSettlement::STATUS_UNKNOWN_RIDER, $this->settlement('Mangranti Roshan')->status);
        $this->assertSame(2, DmsRiderSettlement::where('company_id', $this->company->id)->count());

        DmsRiderLink::create([
            'company_id' => $this->company->id, 'rider_key' => 'mangranti roshan',
            'rider_name' => 'Mangranti Roshan', 'staff_id' => $roshan->id,
        ]);
        app(RiderSettlementService::class)->rebuild($this->config->fresh(), $this->date);

        $s = $this->settlement('Mangranti Roshan');
        $this->assertSame($roshan->id, $s->staff_id);
        $this->assertSame(DmsRiderSettlement::STATUS_MATCHED, $s->status);
        $this->assertSame(1, DmsRiderSettlement::where('company_id', $this->company->id)->count(),
            'The cash-only row under the staff name is gone once the parcels are theirs');
        $this->assertSame($roshan->id, DmsRiderAssignment::where('package_number', 'P-1')->value('staff_id'));
    }

    public function test_the_customer_and_package_details_are_kept_for_the_drop_down(): void
    {
        $this->rider('Ravi');
        $this->rows = [new DmsPackageRecord(
            packageNumber: 'P-1', vendorName: 'Girliyapa', status: 'Invoiced # 27596', codAmount: 6850,
            riderName: 'Ravi', customerName: 'Sita Rai', customerPhone: '9800000000',
            customerAddress: 'Chabahil, Kathmandu', packageType: 'Inside Valley',
            createdDate: '2026-12-14', deliveryDate: $this->date,
        )];
        $this->sync();

        $p = DmsRiderAssignment::where('package_number', 'P-1')->first();
        $this->assertSame('Sita Rai', $p->customer_name);
        $this->assertSame('9800000000', $p->customer_phone);
        $this->assertSame('Chabahil, Kathmandu', $p->customer_address);
        $this->assertSame('Inside Valley', $p->package_type);

        // A later read with blank cells keeps what was read before.
        $this->rows = [$this->parcel('P-1', 'Ravi', 6850)];
        $this->sync();
        $this->assertSame('Sita Rai', $p->fresh()->customer_name);
    }

    /**
     * 20 Dec 2026, rider Dil diyali, from the live panel: six parcels still
     * Delivered (Rs 14,750), two Verified and six Invoiced. All fourteen are
     * the rider's delivered COD for the day, Rs 28,526.
     */
    public function test_verified_and_invoiced_parcels_count_toward_the_riders_day(): void
    {
        $dil = $this->rider('Dil bahadur dyali');
        $this->rows = [
            $this->parcel('D-1', 'Dil diyali', 14750),
            new DmsPackageRecord(packageNumber: 'V-1', vendorName: 'X', status: 'Verified', codAmount: 3726,
                riderName: 'Dil diyali', deliveryDate: $this->date),
            new DmsPackageRecord(packageNumber: 'I-1', vendorName: 'X', status: 'Invoiced # 27610', codAmount: 10050,
                riderName: 'Dil diyali', deliveryDate: $this->date),
        ];
        $this->sync();

        $s = $this->settlement('Dil diyali');
        $this->assertSame($dil->id, $s->staff_id);
        $this->assertSame(3, $s->delivered_count);
        $this->assertEquals(28526, (float) $s->delivered_cod);
    }

    public function test_cancelled_and_online_pay_are_kept_apart_and_not_counted_as_cash(): void
    {
        $this->rider('Ravi');
        $this->rows = [
            $this->parcel('D-1', 'Ravi', 1000),
            $this->withStatus('C-1', 'Ravi', 700, 'Cancelled'),
            $this->withStatus('O-1', 'Ravi', 500, 'Online Pay'),
            $this->withStatus('V-1', 'Ravi', 300, 'Online Pay (Vendor)'),
        ];
        $this->sync();

        $s = $this->settlement('Ravi');
        $this->assertSame(1, $s->delivered_count);
        $this->assertSame(1, $s->assigned_count, 'Only the cash parcels are on the rider\'s day');
        $this->assertEquals(1000, (float) $s->delivered_cod);

        $groups = DmsRiderAssignment::pluck('cod_group', 'package_number');
        $this->assertSame(RiderCodGroup::CASH, $groups['D-1']);
        $this->assertSame(RiderCodGroup::CANCELLED, $groups['C-1']);
        $this->assertSame(RiderCodGroup::ONLINE_PAY, $groups['O-1']);
        $this->assertSame(RiderCodGroup::ONLINE_PAY_VENDOR, $groups['V-1']);
        $this->assertFalse(DmsRiderAssignment::where('package_number', 'C-1')->value('is_delivered'));
    }

    public function test_an_open_parcel_shows_until_its_status_changes(): void
    {
        $this->rider('Ravi');
        $this->openRows = [
            $this->withStatus('P-1', 'Ravi', 1500, 'Postponed', false),
            $this->withStatus('L-1', 'Ravi', 800, 'Location Change', false),
        ];
        $result = $this->sync();

        $this->assertSame(2, $result['open_parcels']);
        $this->assertSame('2026-12-10', DmsRiderAssignment::where('package_number', 'P-1')->value('assigned_date')->toDateString(),
            'With no day of change from the DMS, it sits on the day it was created');
        $this->assertNull($result['open_error']);
        $this->assertSame(RiderCodGroup::POSTPONED, DmsRiderAssignment::where('package_number', 'P-1')->value('cod_group'));
        $this->assertSame(0, DmsRiderSettlement::count(), 'A parcel still out is not money the rider owes');

        // Somebody changed L-1's status in the DMS: it is no longer open.
        $this->openRows = [$this->withStatus('P-1', 'Ravi', 1500, 'Postponed', false)];
        $this->sync();

        $this->assertSame(RiderCodGroup::POSTPONED, DmsRiderAssignment::where('package_number', 'P-1')->value('cod_group'));
        $this->assertSame(RiderCodGroup::MOVED_ON, DmsRiderAssignment::where('package_number', 'L-1')->value('cod_group'));
    }

    public function test_an_open_parcel_sits_on_the_day_its_status_was_set(): void
    {
        $this->rider('Ravi');
        $this->openRows = [$this->withStatus('P-1', 'Ravi', 1500, 'Postponed', false)->statusChangedOn('2026-12-14')];
        $this->sync();

        $p = DmsRiderAssignment::where('package_number', 'P-1')->first();
        $this->assertSame('2026-12-14', $p->assigned_date->toDateString());

        // Postponed again on a later day: it moves to that day.
        $this->openRows = [$this->withStatus('P-1', 'Ravi', 1500, 'Postponed', false)->statusChangedOn('2026-12-15')];
        $this->sync();
        $this->assertSame('2026-12-15', $p->fresh()->assigned_date->toDateString());
    }

    public function test_a_parcel_delivered_then_moved_back_is_taken_off_the_day_and_listed(): void
    {
        $this->rider('Ravi');
        $this->rows = [$this->parcel('D-1', 'Ravi', 1000), $this->parcel('D-2', 'Ravi', 400)];
        $this->sync();
        $this->assertEquals(1400, (float) $this->settlement('Ravi')->delivered_cod);

        // Later somebody put D-2 back to Postponed. A day fetch for another
        // day does not see it; the open list does.
        $this->rows = [];
        $this->openRows = [$this->withStatus('D-2', 'Ravi', 400, 'Postponed', false)];
        app(DmsRiderAssignmentSyncService::class)->sync($this->config->fresh(), '2026-12-16', '2026-12-16');

        $d2 = DmsRiderAssignment::where('package_number', 'D-2')->first();
        $this->assertFalse($d2->is_delivered);
        $this->assertSame(RiderCodGroup::POSTPONED, $d2->cod_group);
        $this->assertSame($this->date, $d2->taken_back_on->toDateString());

        $s = $this->settlement('Ravi');
        $this->assertSame(1, $s->delivered_count, 'The day it was counted on is rebuilt without it');
        $this->assertEquals(1000, (float) $s->delivered_cod);
    }

    public function test_a_failed_open_read_leaves_the_days_cash_in_place(): void
    {
        $this->rider('Ravi');
        $this->app->instance(DmsClient::class, new class implements DmsRiderAssignmentClient, DmsRiderOpenParcelsClient, DmsVendorClient
        {
            public function fetchRiderAssignments(DmsSyncConfig $config, string $from, string $to): array
            {
                return [new DmsPackageRecord(packageNumber: 'D-1', vendorName: 'X', status: 'Delivered',
                    codAmount: 1000, riderName: 'Ravi', deliveryDate: '2026-12-15')];
            }

            public function fetchRiderOpenParcels(DmsSyncConfig $config): array
            {
                throw new \RuntimeException('The panel did not answer');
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

        $result = $this->sync();

        $this->assertSame('The panel did not answer', $result['open_error']);
        $this->assertEquals(1000, (float) $this->settlement('Ravi')->delivered_cod);
    }

    // ── The ledger ──────────────────────────────────────────────────────────

    public function test_with_posting_on_each_riders_day_gets_one_draft_entry(): void
    {
        $this->config->update(['post_rider_settlements' => true]);
        $this->rider('Ravi');
        $this->rows = [$this->parcel('P-1', 'Ravi', 1000), $this->parcel('P-2', 'Ravi', 500)];

        $this->sync();
        $this->sync();

        $s = $this->settlement('Ravi');
        $entries = $this->entriesFor($s);

        $this->assertSame(DmsRiderSettlement::POSTING_DRAFT, $s->posting_status);
        $this->assertCount(1, $entries, 'A re-run keeps the same draft');
        $this->assertFalse((bool) $entries[0]->is_posted, 'Drafts wait for a person');

        $clearing = app(CodClearingAccounts::class);
        $lines = $entries[0]->lines->keyBy('account_id');
        $this->assertEquals(1500, (float) $lines[$clearing->heldByRiders($this->company)->id]->debit);
        $this->assertEquals(1500, (float) $lines[$clearing->payableToVendors($this->company)->id]->credit);
        $this->assertSame(0, Account::withoutGlobalScope('company')->where('company_id', $this->company->id)->where('code', '6900')->first()->lines()->count());
    }

    public function test_a_changed_amount_replaces_the_draft(): void
    {
        $this->config->update(['post_rider_settlements' => true]);
        $this->rider('Ravi');

        $this->rows = [$this->parcel('P-1', 'Ravi', 1000)];
        $this->sync();
        $firstId = $this->settlement('Ravi')->journal_entry_id;

        $this->rows = [$this->parcel('P-1', 'Ravi', 1000), $this->parcel('P-2', 'Ravi', 300)];
        $this->sync();

        $s = $this->settlement('Ravi');
        $this->assertSame(DmsRiderSettlement::POSTING_DRAFT, $s->posting_status, (string) $s->posting_note);
        $this->assertNotSame($firstId, $s->journal_entry_id);
        $this->assertCount(1, $this->entriesFor($s), 'The old draft is gone from the live entries');
        $this->assertEquals(1300, (float) $s->posted_amount);
        $this->assertNotNull(JournalEntry::withoutGlobalScope('company')->withTrashed()->find($firstId)?->deleted_at);
    }

    public function test_a_posted_entry_is_never_changed_and_a_new_figure_is_flagged(): void
    {
        $this->config->update(['post_rider_settlements' => true]);
        $this->rider('Ravi');

        $this->rows = [$this->parcel('P-1', 'Ravi', 1000)];
        $this->sync();

        $entry = JournalEntry::withoutGlobalScope('company')->find($this->settlement('Ravi')->journal_entry_id);
        app(PostingService::class)->postDraft($entry, $this->admin);

        $this->rows = [$this->parcel('P-1', 'Ravi', 1000), $this->parcel('P-2', 'Ravi', 300)];
        $this->sync();

        $s = $this->settlement('Ravi');
        $this->assertSame($entry->id, $s->journal_entry_id);
        $this->assertSame(DmsRiderSettlement::POSTING_NEEDS_REVIEW, $s->posting_status);
        $this->assertStringContainsString('1,300.00', (string) $s->posting_note);
        $this->assertEquals(1000, (float) $entry->fresh()->lines->sum('debit'), 'The posted amount is untouched');
        $this->assertCount(1, $this->entriesFor($s));
    }

    public function test_switching_posting_off_leaves_an_existing_draft_alone(): void
    {
        $this->config->update(['post_rider_settlements' => true]);
        $this->rider('Ravi');
        $this->rows = [$this->parcel('P-1', 'Ravi', 1000)];
        $this->sync();

        $this->config->update(['post_rider_settlements' => false]);
        $this->rows = [$this->parcel('P-1', 'Ravi', 1000), $this->parcel('P-2', 'Ravi', 300)];
        $this->sync();

        $s = $this->settlement('Ravi');
        $this->assertCount(1, $this->entriesFor($s));
        $this->assertEquals(1300, (float) $s->delivered_cod);
    }

    // ── The handover side ───────────────────────────────────────────────────

    private function handoverRow(Staff $rider): DailyCashPayment
    {
        return DailyCashPayment::create([
            'company_id' => $this->company->id,
            'staff_id' => $rider->id,
            'date' => $this->date,
            'amount' => 1200,
            'category' => 'rider_collection',
            'description' => 'Rider collection — 2 parcels, 2 delivered, 0 returned',
            'payment_method' => 'mixed',
            'lines' => [
                ['payment_method' => 'cash', 'category' => 'rider_collection', 'amount' => 900],
                ['payment_method' => 'fonepay', 'category' => 'rider_collection', 'amount' => 300],
            ],
            'status' => 'approved',
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_with_posting_on_a_handover_brings_cod_held_by_riders_down(): void
    {
        $this->config->update(['post_rider_settlements' => true]);
        $ravi = $this->rider('Ravi');
        $this->rows = [$this->parcel('P-1', 'Ravi', 1200)];
        $this->sync();
        $this->handoverRow($ravi);

        $result = app(BackfillService::class)->backfillDailyCash($this->company, $this->admin);
        $this->assertSame(1, $result['migrated'], json_encode($result['errors']));

        $entry = JournalEntry::withoutGlobalScope('company')->where('source_type', 'DailyCashPayment')->firstOrFail();
        $held = app(CodClearingAccounts::class)->heldByRiders($this->company);
        $cash = Account::withoutGlobalScope('company')->where('company_id', $this->company->id)->where('code', '1110')->first();

        $this->assertTrue((bool) $entry->is_posted);
        $this->assertEquals(1200, (float) $entry->lines->firstWhere('account_id', $held->id)->credit);
        $this->assertEquals(900, (float) $entry->lines->firstWhere('account_id', $cash->id)->debit);
        $this->assertEquals(1200, (float) $entry->lines->sum('debit'));
        $this->assertNull($entry->lines->first(fn ($l) => $l->account->code === '6900'));
    }

    public function test_with_posting_off_the_handover_posts_as_it_always_has(): void
    {
        $ravi = $this->rider('Ravi');
        $this->handoverRow($ravi);

        app(BackfillService::class)->backfillDailyCash($this->company, $this->admin);

        $entry = JournalEntry::withoutGlobalScope('company')->where('source_type', 'DailyCashPayment')->firstOrFail();
        $this->assertNotNull($entry->lines->first(fn ($l) => $l->account->code === '6900'));
    }

    // ── The hourly command ──────────────────────────────────────────────────

    public function test_the_command_records_its_run_and_does_nothing_while_live_sync_is_off(): void
    {
        config(['services.dms.live_sync' => false]);
        $this->artisan('dms:sync-riders')->assertSuccessful();
        $this->assertSame(0, DmsRiderAssignment::count());

        config(['services.dms.live_sync' => true]);
        $this->rider('Ravi');
        $this->rows = [$this->parcel('P-1', 'Ravi', 1000)];
        $this->artisan('dms:sync-riders', ['--date' => $this->date, '--days' => 1])->assertSuccessful();

        $this->assertSame(1, DmsRiderAssignment::count());
        $this->assertDatabaseHas('dms_sync_logs', ['config_id' => $this->config->id, 'sync_type' => 'riders', 'status' => 'completed']);
    }

    public function test_the_requested_run_fetches_only_days_someone_asked_for(): void
    {
        config(['services.dms.live_sync' => true]);
        $this->rider('Ravi');
        $this->rows = [$this->parcel('P-1', 'Ravi', 1000)];

        // Nobody asked: nothing is fetched.
        $this->artisan('dms:sync-riders', ['--requested' => true])->assertSuccessful();
        $this->assertSame(0, DmsRiderAssignment::count());

        $this->config->forceFill([
            'riders_requested_from' => $this->date,
            'riders_requested_to' => $this->date,
            'riders_requested_at' => now(),
        ])->save();

        $this->artisan('dms:sync-riders', ['--requested' => true])->assertSuccessful();

        $this->assertSame(1, DmsRiderAssignment::count());
        $this->assertNull($this->config->fresh()->riders_requested_from, 'The request is taken off once picked up');
    }
}
