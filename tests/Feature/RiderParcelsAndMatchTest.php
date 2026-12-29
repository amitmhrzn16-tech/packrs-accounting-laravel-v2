<?php

namespace Tests\Feature;

use App\Models\AdvancePayment;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\ExpenseVoucher;
use App\Models\RiderDmsCheck;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\DmsClient;
use App\Services\Dms\DmsPackageRecord;
use App\Services\Dms\DmsRiderAssignmentClient;
use App\Services\Dms\DmsRiderAssignmentSyncService;
use App\Services\Dms\DmsRiderDayClient;
use App\Services\Dms\DmsRiderOpenParcelsClient;
use App\Services\Dms\DmsVendorClient;
use App\Services\Dms\RiderCodGroup;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What a rider sees of their own work, and a collection that has to come to
 * what the DMS shows they collected.
 *
 * The two things that must never slip: a rider reads their own parcels and
 * figures and nobody else's, and money that does not match reaches the daily
 * cash only through an admin.
 */
class RiderParcelsAndMatchTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private DmsSyncConfig $config;

    private Staff $ravi;

    private Staff $sita;

    private string $date = '2026-12-15';

    /** @var DmsPackageRecord[] */
    public array $cod = [];

    /** @var DmsPackageRecord[] */
    public array $prepaid = [];

    /** @var array<int, array{0: string, 1: bool, 2: bool}> each single-rider read: date, asked for Ravi, asked for Sita */
    public array $dayReads = [];

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-15 12:00:00');
        Carbon::setTestNow('2026-12-15 12:00:00');
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $owner = $this->user('Owner', 'super_admin');
        $this->company = Company::create([
            'name' => 'Packrs Test', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $owner->id,
            'timezone' => 'Asia/Kathmandu',
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['banking', 'staff', 'payroll'], $owner);

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1', 'sync_enabled' => true,
        ]);
        $this->ravi = $this->rider('Ravi Shrestha', $owner);
        $this->sita = $this->rider('Sita Rai', $owner);

        $this->app->instance(DmsClient::class, new class($this) implements DmsRiderAssignmentClient, DmsRiderDayClient, DmsRiderOpenParcelsClient, DmsVendorClient
        {
            public function __construct(private RiderParcelsAndMatchTest $test) {}

            public function fetchRiderAssignments(DmsSyncConfig $config, string $from, string $to): array
            {
                return $this->test->cod;
            }

            public function fetchRiderOpenParcels(DmsSyncConfig $config): array
            {
                return [];
            }

            public function fetchRiderDay(DmsSyncConfig $config, string $date, callable $wanted): array
            {
                $this->test->dayReads[] = [$date, $wanted('Ravi Shrestha'), $wanted('Sita Rai')];
                $mine = fn ($rows) => array_values(array_filter($rows, fn ($r) => $wanted($r->riderName)));

                return ['cod' => $mine($this->test->cod), 'prepaid' => $mine($this->test->prepaid)];
            }

            public function fetchRiderPrepaid(DmsSyncConfig $config, string $date, callable $wanted): array
            {
                return array_values(array_filter($this->test->prepaid, fn ($r) => $wanted($r->riderName)));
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

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $name, string $role): User
    {
        return User::create([
            'name' => $name, 'email' => mb_strtolower($name).'@example.test',
            'password_hash' => Hash::make('StrongPass!234'), 'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    private function member(string $name, string $role, string $module): User
    {
        $user = $this->user($name, 'user');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'role' => $role]);
        CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $module], ['enabled' => true]);
        foreach (['view', 'create', 'edit', 'approve'] as $action) {
            CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'module_key' => $module, 'action' => $action]);
        }

        return $user;
    }

    private function rider(string $name, User $by): Staff
    {
        return Staff::create([
            'company_id' => $this->company->id, 'name' => $name, 'position' => 'Rider',
            'salary' => 31000, 'is_active' => true, 'created_by' => $by->id,
        ]);
    }

    private function parcel(string $number, Staff $rider, float $cod, string $group = RiderCodGroup::CASH, ?string $date = null, ?string $status = null): DmsRiderAssignment
    {
        $cash = $group === RiderCodGroup::CASH;

        return DmsRiderAssignment::create([
            'company_id' => $this->company->id, 'package_number' => $number, 'rider_name' => $rider->name,
            'rider_key' => DmsRiderAssignmentSyncService::riderKey($rider->name), 'staff_id' => $rider->id,
            'vendor_name' => 'Shop', 'status' => $status ?? ($cash ? 'Delivered' : 'Ready to Deliver'),
            'cod_amount' => $cod, 'cod_group' => $group, 'assigned_date' => $date ?? $this->date,
            'delivery_date' => $cash ? ($date ?? $this->date) : null, 'is_delivered' => $cash,
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    private function record(string $number, string $rider, float $cod, string $status): DmsPackageRecord
    {
        return new DmsPackageRecord(
            packageNumber: $number, vendorName: 'Shop', status: $status, codAmount: $cod, riderName: $rider,
            createdDate: '2026-12-14', deliveryDate: $status === 'Delivered' ? $this->date : null, statusDate: $this->date,
        );
    }

    private function as(Staff $rider): void
    {
        Sanctum::actingAs($rider, ['*'], 'staff');
    }

    private function matchOn(string $from = '2026-12-10'): void
    {
        $this->config->update(['collection_match_from' => $from]);
    }

    private function handIn(array $data)
    {
        return $this->postJson('/api/rider/daily-collections', $data + ['date' => $this->date, 'parcels' => []]);
    }

    // ── My parcels ──────────────────────────────────────────────────────────

    public function test_a_rider_sees_their_own_parcels_of_the_day_and_nobody_elses(): void
    {
        $this->parcel('R-1', $this->ravi, 1000);
        $this->parcel('R-2', $this->ravi, 700, RiderCodGroup::READY_TO_DELIVER);
        $this->parcel('R-3', $this->ravi, 0, RiderCodGroup::PREPAID, status: 'Delivered');
        $this->parcel('R-4', $this->ravi, 500, RiderCodGroup::READY_TO_DELIVER, '2026-12-13');
        $this->parcel('R-5', $this->ravi, 900, date: '2026-12-14');
        $this->parcel('R-6', $this->ravi, 900, RiderCodGroup::MOVED_ON);
        $this->parcel('S-1', $this->sita, 4000);

        $this->as($this->ravi);
        $res = $this->getJson("/api/rider/parcels?date={$this->date}&staff_id={$this->sita->id}")->assertOk();

        $this->assertEqualsCanonicalizing(['R-1', 'R-2', 'R-3'], array_column($res->json('parcels'), 'tracking'));
        $this->assertSame(['R-4'], array_column($res->json('earlier'), 'tracking'), 'today also lists what is still out');
        $res->assertJsonPath('counts.total', 3)->assertJsonPath('counts.delivered', 2)->assertJsonPath('counts.out', 1)
            ->assertJsonPath('cod_delivered', 1000)->assertJsonPath('cod_to_collect', 700)->assertJsonPath('linked', true);

        $yesterday = $this->getJson('/api/rider/parcels?date=2026-12-14')->assertOk();
        $this->assertSame(['R-5'], array_column($yesterday->json('parcels'), 'tracking'));
        $this->assertSame([], $yesterday->json('earlier'));
    }

    public function test_the_rider_pages_need_a_rider(): void
    {
        foreach (['parcels', 'summary', 'collection-figures'] as $page) {
            $this->getJson("/api/rider/{$page}")->assertUnauthorized();
        }
        $this->postJson('/api/rider/dms-check')->assertUnauthorized();
    }

    public function test_the_hourly_read_adds_prepaid_parcels_and_leaves_the_cash_alone(): void
    {
        $this->cod = [$this->record('C-1', 'Ravi Shrestha', 1000, 'Delivered')];
        $this->prepaid = [
            $this->record('P-1', 'Ravi Shrestha', 0, 'Ready to Deliver'),
            $this->record('C-1', 'Ravi Shrestha', 0, 'Delivered'),
            $this->record('P-2', 'Ravi Shrestha', 0, 'Verified'),
            $this->record('P-3', 'Ravi Shrestha', 0, 'Received at Warehouse'),
        ];
        $sync = app(DmsRiderAssignmentSyncService::class);
        $sync->sync($this->config->fresh(), $this->date, $this->date);

        $rows = DmsRiderAssignment::pluck('cod_group', 'package_number');
        $this->assertSame(['C-1' => RiderCodGroup::CASH, 'P-1' => RiderCodGroup::PREPAID], $rows->sortKeys()->all());
        $this->assertEquals(1000, DmsRiderAssignment::where('package_number', 'C-1')->value('cod_amount'));

        // Delivered, then turned into Verified the next day by the office:
        // it stays on the day the rider delivered it.
        $this->prepaid = [new DmsPackageRecord(packageNumber: 'P-1', vendorName: 'Shop', status: 'Verified', riderName: 'Ravi Shrestha', statusDate: '2026-12-16')];
        $sync->sync($this->config->fresh(), '2026-12-16', '2026-12-16');
        $p = DmsRiderAssignment::where('package_number', 'P-1')->first();
        $this->assertSame($this->date, $p->assigned_date->toDateString());
        $this->assertSame('Verified', $p->status);
    }

    public function test_asking_again_reads_only_that_riders_day_once(): void
    {
        $this->cod = [$this->record('C-1', 'Ravi Shrestha', 1000, 'Delivered'), $this->record('C-2', 'Sita Rai', 1000, 'Delivered')];

        $this->as($this->ravi);
        $this->postJson('/api/rider/dms-check', ['date' => $this->date])->assertStatus(202)->assertJsonPath('checking', true);
        $this->postJson('/api/rider/dms-check', ['date' => $this->date])->assertStatus(202);
        $this->postJson('/api/rider/dms-check', ['date' => '2026-11-01'])->assertStatus(422);
        $this->assertSame(1, RiderDmsCheck::count());

        $this->artisan('dms:check-riders')->assertSuccessful();
        $this->artisan('dms:check-riders')->assertSuccessful();
        $this->assertSame([[$this->date, true, false]], $this->dayReads);
        $this->assertSame(['C-1'], DmsRiderAssignment::pluck('package_number')->all());
        $this->getJson("/api/rider/collection-figures?date={$this->date}")->assertJsonPath('checking', false)->assertJsonPath('cod_amount', 1000);
    }

    // ── My month ────────────────────────────────────────────────────────────

    public function test_the_month_shows_days_counted_advances_ssf_and_cod(): void
    {
        foreach (range(1, 10) as $d) {
            Attendance::create(['company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => sprintf('2026-12-%02d', $d), 'status' => 'present']);
        }
        AdvancePayment::create(['company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => '2026-12-05', 'amount' => 3000, 'recovered_amount' => 1000, 'status' => 'partial', 'created_by' => $this->company->created_by_id]);
        AdvancePayment::create(['company_id' => $this->company->id, 'staff_id' => $this->sita->id, 'date' => '2026-12-05', 'amount' => 9000, 'recovered_amount' => 0, 'status' => 'pending', 'created_by' => $this->company->created_by_id]);
        $this->parcel('R-1', $this->ravi, 1500);
        $this->parcel('S-1', $this->sita, 8000);
        DailyCollection::create(['company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => $this->date, 'cash_in' => 1200, 'fonepay_in' => 300, 'status' => 'pending']);

        $this->as($this->ravi);
        $res = $this->getJson('/api/rider/summary?month=2026-12')->assertOk()
            ->assertJsonPath('salary.entered', false)->assertJsonPath('salary.ssf', null)
            ->assertJsonPath('advances.given_this_month', 3000)->assertJsonPath('advances.left_to_repay', 2000)
            ->assertJsonPath('cod.delivered', 1500)->assertJsonPath('cod.handed_in', 1500)->assertJsonPath('cod.waiting_for_approval', 1500);
        $this->assertGreaterThanOrEqual(10, $res->json('salary.days_counted'));

        SalaryPayment::create([
            'company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'month' => '2026-12', 'base_salary' => 31000,
            'bonus' => 0, 'deductions' => 1500, 'advance_deduction' => 1000, 'net_amount' => 28500, 'status' => 'paid',
            'deduction_lines' => [['label' => 'SSF', 'amount' => 1100], ['label' => 'Late', 'amount' => 400]],
            'created_by' => $this->company->created_by_id,
        ]);
        $this->getJson('/api/rider/summary?month=2026-12')->assertJsonPath('salary.ssf', 1100)
            ->assertJsonPath('salary.net', 28500)->assertJsonPath('salary.advance_taken_off', 1000)->assertJsonPath('salary.paid', true);
    }

    // ── A collection has to match ───────────────────────────────────────────

    public function test_nothing_is_checked_while_the_switch_is_off(): void
    {
        $this->parcel('R-1', $this->ravi, 1000);
        $this->as($this->ravi);
        $this->handIn(['cash_in' => 10, 'total_parcels' => 9])->assertCreated()->assertJsonPath('total_parcels', 9);
        $this->assertNull(DailyCollection::first()->dms_amount);
    }

    public function test_the_amount_has_to_match_and_the_counts_come_from_the_dms(): void
    {
        $this->matchOn();
        $this->parcel('R-1', $this->ravi, 1000);
        $this->parcel('R-2', $this->ravi, 500);
        $this->parcel('R-3', $this->ravi, 700, RiderCodGroup::READY_TO_DELIVER);
        $this->parcel('R-4', $this->ravi, 0, RiderCodGroup::PREPAID, status: 'Delivered');
        $this->parcel('R-5', $this->ravi, 900, RiderCodGroup::CANCELLED, status: 'Cancelled');
        $this->parcel('S-1', $this->sita, 9999);

        $this->as($this->ravi);
        $this->getJson("/api/rider/collection-figures?date={$this->date}")->assertOk()
            ->assertJsonPath('must_match', true)->assertJsonPath('total_parcels', 4)->assertJsonPath('parcel_amount', 2400)
            ->assertJsonPath('delivery_count', 3)->assertJsonPath('return_count', 1)
            ->assertJsonPath('return_amount', 900)->assertJsonPath('cod_amount', 1500)
            ->assertJsonPath('out_count', 1)->assertJsonPath('out_amount', 700);

        $this->handIn(['cash_in' => 1400])->assertStatus(422)->assertJsonPath('needs_reason', true)->assertJsonPath('difference', -100);
        $this->assertSame(0, DailyCollection::count());

        // The rider's own counts do not decide.
        $this->handIn(['cash_in' => 1000, 'fonepay_in' => 500, 'total_parcels' => 99, 'parcel_amount' => 1])->assertCreated()
            ->assertJsonPath('total_parcels', 4)->assertJsonPath('mismatch_reason', null);

        // The same parcels cannot be handed in twice.
        $this->handIn(['cash_in' => 1500])->assertStatus(422);
        $this->getJson("/api/rider/collection-figures?date={$this->date}")->assertJsonPath('cod_amount', 0);
    }

    public function test_parcels_still_out_are_not_returned(): void
    {
        $this->matchOn();
        $this->parcel('R-1', $this->ravi, 1000, RiderCodGroup::READY_TO_DELIVER);
        $this->parcel('R-2', $this->ravi, 500, RiderCodGroup::POSTPONED);
        $this->parcel('R-3', $this->ravi, 300, RiderCodGroup::CALL_NOT_RECEIVED);
        $this->parcel('R-4', $this->ravi, 200, RiderCodGroup::LOCATION_CHANGE);
        $this->parcel('R-5', $this->ravi, 0, RiderCodGroup::PREPAID, status: 'Ready to Deliver');

        $this->as($this->ravi);
        $this->getJson("/api/rider/collection-figures?date={$this->date}")->assertOk()
            ->assertJsonPath('total_parcels', 0)->assertJsonPath('parcel_amount', 0)
            ->assertJsonPath('delivery_count', 0)->assertJsonPath('return_count', 0)->assertJsonPath('return_amount', 0)
            ->assertJsonPath('out_count', 5)->assertJsonPath('out_amount', 2000);
    }

    public function test_a_parcel_from_a_day_close_by_can_be_added_and_nobody_elses(): void
    {
        $this->matchOn();
        $this->parcel('R-1', $this->ravi, 1000);
        $this->parcel('R-9', $this->ravi, 300, date: '2026-12-14');
        $this->parcel('R-0', $this->ravi, 400, date: '2026-12-01');
        $this->parcel('S-1', $this->sita, 800, date: '2026-12-14');

        $this->as($this->ravi);
        $this->assertSame(['R-9'], array_column($this->getJson("/api/rider/collection-figures?date={$this->date}")->json('nearby'), 'tracking'));
        $this->handIn(['cash_in' => 1800, 'parcels' => ['S-1']])->assertStatus(422)->assertJsonPath('dms_amount', 1000);
        $id = $this->handIn(['cash_in' => 1300, 'parcels' => ['R-9']])->assertCreated()->json('id');
        $this->assertEqualsCanonicalizing(['R-1', 'R-9'], DmsRiderAssignment::where('daily_collection_id', $id)->pluck('package_number')->all());
    }

    public function test_a_real_shortage_goes_in_with_a_reason_and_only_an_admin_books_it(): void
    {
        $this->matchOn();
        $manager = $this->member('Manager', 'hr_manager', 'daily_cash');
        $admin = $this->member('Admin', 'company_admin', 'daily_cash');
        $this->parcel('R-1', $this->ravi, 1000);

        $this->as($this->ravi);
        $id = $this->handIn(['cash_in' => 900, 'mismatch_reason' => 'Customer paid 100 less'])->assertCreated()->json('id');
        $this->assertSame(0, DailyCashPayment::count());

        $url = "/api/companies/{$this->company->id}/daily-collections/{$id}";
        Sanctum::actingAs($manager);
        $this->postJson("{$url}/approve")->assertForbidden();
        $this->assertSame(0, DailyCashPayment::count());

        Sanctum::actingAs($admin);
        $this->postJson("{$url}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertEquals(900, DailyCashPayment::first()->amount);
    }

    public function test_a_rejected_collection_lets_its_parcels_go(): void
    {
        $this->matchOn();
        $admin = $this->member('Admin', 'company_admin', 'daily_cash');
        $this->parcel('R-1', $this->ravi, 1000);
        $this->as($this->ravi);
        $id = $this->handIn(['cash_in' => 1000])->assertCreated()->json('id');

        Sanctum::actingAs($admin);
        $url = "/api/companies/{$this->company->id}/daily-collections/{$id}";
        $this->postJson("{$url}/reject", ['reason' => 'Send it again'])->assertOk();
        $this->postJson("{$url}/approve")->assertStatus(422);

        $this->as($this->ravi);
        $this->handIn(['cash_in' => 1000])->assertCreated();
    }

    public function test_the_app_already_on_the_phones_gives_its_reason_in_the_notes(): void
    {
        $this->matchOn();
        $this->parcel('R-1', $this->ravi, 1000);
        $this->as($this->ravi);
        $old = ['date' => $this->date, 'cash_in' => 900, 'total_parcels' => 1];
        $this->postJson('/api/rider/daily-collections', $old)->assertStatus(422);
        $this->postJson('/api/rider/daily-collections', $old + ['notes' => 'Customer paid less'])->assertCreated()
            ->assertJsonPath('mismatch_reason', 'Customer paid less');
    }

    public function test_only_an_admin_switches_the_check_on_and_it_starts_today(): void
    {
        $manager = $this->member('Manager', 'hr_manager', 'rider_cod_check');
        $admin = $this->member('Admin', 'company_admin', 'rider_cod_check');
        $url = "/api/companies/{$this->company->id}/dms-sync/collection-match";

        Sanctum::actingAs($manager);
        $this->putJson($url, ['on' => true])->assertForbidden();
        Sanctum::actingAs($admin);
        $this->putJson($url, ['on' => true])->assertOk()->assertJsonPath('match_from', '2026-12-15');
        $this->putJson($url, ['on' => false])->assertOk()->assertJsonPath('match_from', null);
    }

    // ── Vouchers ────────────────────────────────────────────────────────────

    private function voucher(array $lines, array $extra = [])
    {
        return $this->postJson('/api/rider/expense-vouchers', $extra + [
            'date' => $this->date, 'above_usual_reason' => '',
            'particulars' => array_map(fn ($l, $a) => ['label' => $l, 'amount' => $a], array_keys($lines), $lines),
        ]);
    }

    public function test_a_particular_paid_by_the_parcel_follows_the_days_deliveries(): void
    {
        $this->company->update(['voucher_particulars' => [['label' => 'Extra delivery', 'per_parcel' => 50], ['label' => 'Fuel', 'amount' => 400]]]);
        $this->parcel('R-1', $this->ravi, 1000);
        $this->parcel('R-2', $this->ravi, 0, RiderCodGroup::PREPAID, status: 'Delivered');
        $this->parcel('R-3', $this->ravi, 700, RiderCodGroup::READY_TO_DELIVER);
        $this->parcel('S-1', $this->sita, 700);

        $this->as($this->ravi);
        $this->getJson("/api/rider/expense-voucher-presets?date={$this->date}")->assertOk()
            ->assertJsonPath('parcels', 2)->assertJsonPath('data.0.amount', 100)->assertJsonPath('data.1.amount', 400);

        $this->voucher(['Extra delivery' => 150])->assertStatus(422)->assertJsonPath('needs_reason', true);
        $this->voucher(['Extra delivery' => 60])->assertCreated();
        // A second claim for the same day counts with the first.
        $this->voucher(['extra delivery' => 60])->assertStatus(422);
        $this->voucher(['extra delivery' => 40])->assertCreated();
        $this->assertSame(2, ExpenseVoucher::count());
    }

    public function test_more_than_the_usual_day_needs_a_reason(): void
    {
        foreach (range(1, 8) as $d) {
            ExpenseVoucher::create([
                'company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => sprintf('2026-12-%02d', $d),
                'particulars' => [['label' => 'Fuel', 'amount' => 400]], 'amount' => 400, 'payment_method' => 'cash',
                'status' => 'approved', 'created_by_id' => $this->company->created_by_id,
            ]);
        }
        $this->as($this->ravi);
        $this->voucher(['Fuel' => 400])->assertCreated();
        $this->voucher(['Fuel' => 300])->assertStatus(422)->assertJsonPath('needs_reason', true);
        $this->voucher(['Fuel' => 300], ['above_usual_reason' => 'Went to Banepa'])->assertCreated()
            ->assertJsonPath('above_usual_reason', 'Went to Banepa');
    }
}
