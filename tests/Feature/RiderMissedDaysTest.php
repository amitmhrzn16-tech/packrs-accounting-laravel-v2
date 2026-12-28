<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\RiderDmsCheck;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\DmsRiderAssignmentSyncService;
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
 * The days a rider still has to hand in, and the totals on their dashboard.
 *
 * What must never slip: a day whose money is already in is not asked for
 * again, a day the DMS was not read to its end is never shown as the full
 * amount, and nobody sees another rider's days.
 */
class RiderMissedDaysTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private DmsSyncConfig $config;

    private Staff $ravi;

    private Staff $sita;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        // 5:45 PM on 15 December in Kathmandu.
        CarbonImmutable::setTestNow('2026-12-15 12:00:00');
        Carbon::setTestNow('2026-12-15 12:00:00');
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = $this->user('Owner', 'super_admin');
        $this->company = Company::create([
            'name' => 'Packrs Test', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->owner->id,
            'timezone' => 'Asia/Kathmandu',
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['banking', 'staff', 'payroll'], $this->owner);
        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1', 'sync_enabled' => true,
        ]);
        $this->ravi = $this->rider('Ravi Shrestha');
        $this->sita = $this->rider('Sita Rai');
        $this->readFrom('2026-12-01');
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

    private function rider(string $name): Staff
    {
        return Staff::create([
            'company_id' => $this->company->id, 'name' => $name, 'position' => 'Rider',
            'salary' => 31000, 'is_active' => true, 'created_by' => $this->owner->id,
        ]);
    }

    /** The first day the app holds riders' parcels for. */
    private function readFrom(string $date): void
    {
        DmsRiderSettlement::query()->delete();
        DmsRiderSettlement::create([
            'company_id' => $this->company->id, 'date' => $date, 'rider_name' => 'Anybody', 'rider_key' => 'anybody',
            'assigned_count' => 1, 'delivered_count' => 1, 'delivered_cod' => 100, 'status' => 'unknown_rider',
        ]);
    }

    /** Read the next noon unless said otherwise, so after the day was over. */
    private function parcel(string $number, Staff $rider, float $cod, string $date, string $group = RiderCodGroup::CASH, ?string $status = null, ?string $readAt = null): DmsRiderAssignment
    {
        $cash = $group === RiderCodGroup::CASH;

        return DmsRiderAssignment::create([
            'company_id' => $this->company->id, 'package_number' => $number, 'rider_name' => $rider->name,
            'rider_key' => DmsRiderAssignmentSyncService::riderKey($rider->name), 'staff_id' => $rider->id,
            'vendor_name' => 'Shop', 'status' => $status ?? ($cash ? 'Delivered' : 'Ready to Deliver'),
            'cod_amount' => $cod, 'cod_group' => $group, 'assigned_date' => $date,
            'delivery_date' => $cash ? $date : null, 'is_delivered' => $cash,
            'first_seen_at' => now(), 'last_seen_at' => $readAt ?? CarbonImmutable::parse($date)->addDay()->setTime(6, 0),
        ]);
    }

    private function sent(Staff $rider, string $date, float $cash, float $fonepay = 0, string $status = 'approved', ?string $comment = null): DailyCollection
    {
        return DailyCollection::create([
            'company_id' => $this->company->id, 'staff_id' => $rider->id, 'date' => $date,
            'cash_in' => $cash, 'fonepay_in' => $fonepay, 'status' => $status, 'review_comment' => $comment,
        ]);
    }

    private function as(Staff $rider): void
    {
        Sanctum::actingAs($rider, ['*'], 'staff');
    }

    /** @return array<string, array<string, mixed>> date => day */
    private function days(Staff $rider): array
    {
        $this->as($rider);

        return collect($this->getJson('/api/rider/missed-days')->assertOk()->json('days'))->keyBy('date')->all();
    }

    private function handIn(string $date, array $data)
    {
        return $this->postJson('/api/rider/daily-collections', $data + ['date' => $date, 'parcels' => [], 'missed_day' => true]);
    }

    public function test_a_day_with_money_and_no_submission_is_missed_with_its_dms_figures(): void
    {
        $this->parcel('R-1', $this->ravi, 1000, '2026-12-10');
        $this->parcel('R-2', $this->ravi, 500, '2026-12-10');
        $this->parcel('R-3', $this->ravi, 0, '2026-12-10', RiderCodGroup::PREPAID, 'Delivered');
        $this->parcel('R-4', $this->ravi, 700, '2026-12-10', RiderCodGroup::CANCELLED, 'Cancelled');
        $this->parcel('R-5', $this->ravi, 900, '2026-12-10', RiderCodGroup::POSTPONED, 'Postponed');
        $this->parcel('R-6', $this->ravi, 800, '2026-12-11');
        $this->sent($this->ravi, '2026-12-11', 800);
        $this->parcel('S-1', $this->sita, 4000, '2026-12-09');

        $days = $this->days($this->ravi);
        $this->assertSame(['2026-12-10'], array_keys($days));
        $day = $days['2026-12-10'];
        $this->assertSame('missed', $day['status']);
        $this->assertEquals(1500, $day['amount']);
        $this->assertSame([3, 1], [$day['delivered'], $day['returned']], 'a parcel still out is in neither');
        $this->getJson('/api/rider/missed-days')->assertJsonPath('missed', 1500)->assertJsonPath('counted_from', '2026-12-01');
        $this->assertSame(['2026-12-09'], array_keys($this->days($this->sita)));
    }

    public function test_yesterday_is_due_and_today_is_not_asked_for(): void
    {
        $this->parcel('R-1', $this->ravi, 1000, '2026-12-14', readAt: '2026-12-15 03:30:00');
        $this->parcel('R-2', $this->ravi, 600, '2026-12-15', readAt: '2026-12-15 11:15:00');

        $days = $this->days($this->ravi);
        $this->assertSame(['2026-12-14'], array_keys($days));
        $this->assertSame('due', $days['2026-12-14']['status']);
        $this->getJson('/api/rider/missed-days')->assertJsonPath('missed', 0);
    }

    public function test_money_that_came_in_another_way_is_not_missed(): void
    {
        // Two days in one entry, a little off, as riders do.
        $this->parcel('R-1', $this->ravi, 8440, '2026-12-05');
        $this->parcel('R-2', $this->ravi, 13620, '2026-12-06');
        $this->sent($this->ravi, '2026-12-06', 12530, 9960);
        // Dated a day off.
        $this->parcel('R-3', $this->ravi, 3000, '2026-12-09');
        $this->sent($this->ravi, '2026-12-08', 3000);
        // Handed in for that day, for another amount.
        $this->parcel('R-4', $this->ravi, 9000, '2026-12-11');
        $this->sent($this->ravi, '2026-12-11', 700);
        // Typed in by the office.
        $this->parcel('R-5', $this->ravi, 2500, '2026-12-13');
        DailyCashPayment::create([
            'company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => '2026-12-13', 'amount' => 2500,
            'category' => 'COD collection', 'payment_method' => 'cash', 'status' => 'approved', 'created_by' => $this->owner->id,
        ]);

        $this->assertSame([], $this->days($this->ravi));
    }

    public function test_a_day_that_may_be_inside_another_entry_says_so(): void
    {
        $this->parcel('R-1', $this->ravi, 1000, '2026-12-08');
        $this->parcel('R-2', $this->ravi, 10000, '2026-12-09');
        $this->sent($this->ravi, '2026-12-09', 11800);
        $this->parcel('R-3', $this->ravi, 5000, '2026-12-11');

        $days = $this->days($this->ravi);
        $this->assertEquals(['date' => '2026-12-09', 'amount' => 1800], $days['2026-12-08']['maybe_in']);
        $this->assertNull($days['2026-12-11']['maybe_in']);
    }

    public function test_a_day_not_read_to_its_end_is_not_counted_and_cannot_be_sent(): void
    {
        // Last read at 4:45 PM Kathmandu time on the day itself.
        $this->parcel('R-1', $this->ravi, 1000, '2026-12-12', readAt: '2026-12-12 11:00:00');
        // One still out is read again every hour and says nothing about the day.
        $this->parcel('R-2', $this->ravi, 400, '2026-12-12', RiderCodGroup::POSTPONED, 'Postponed', now()->toDateTimeString());
        $this->parcel('R-3', $this->ravi, 900, '2026-12-02', readAt: '2026-12-02 11:00:00');

        $days = $this->days($this->ravi);
        $this->assertSame(['unread', 'unread'], array_column($days, 'status'));
        $this->assertTrue($days['2026-12-12']['can_read']);
        $this->assertFalse($days['2026-12-02']['can_read'], 'a rider can have the last seven days read');
        $this->getJson('/api/rider/missed-days')->assertJsonPath('missed', 0);
        $this->getJson('/api/rider/collection-figures?date=2026-12-12')->assertJsonPath('read_whole', false);
        $this->handIn('2026-12-12', ['cash_in' => 1000])->assertStatus(422);
        $this->assertSame(0, DailyCollection::count());

        RiderDmsCheck::create(['company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => '2026-12-12', 'requested_at' => now(), 'finished_at' => now(), 'error' => 'No answer']);
        $this->assertSame('unread', $this->days($this->ravi)['2026-12-12']['status'], 'a read that failed is no read');
        RiderDmsCheck::query()->update(['error' => null]);
        $this->assertSame('missed', $this->days($this->ravi)['2026-12-12']['status']);
        $this->handIn('2026-12-12', ['cash_in' => 1000])->assertCreated();
    }

    public function test_the_day_ends_on_kathmandus_clock(): void
    {
        // 11:00 PM and 12:30 AM in Kathmandu.
        $this->parcel('R-1', $this->ravi, 1000, '2026-12-10', readAt: '2026-12-10 17:15:00');
        $this->parcel('R-2', $this->ravi, 1000, '2026-12-08', readAt: '2026-12-08 18:45:00');

        $days = $this->days($this->ravi);
        $this->assertSame('unread', $days['2026-12-10']['status']);
        $this->assertSame('missed', $days['2026-12-08']['status']);
    }

    public function test_a_day_worked_that_the_dms_was_never_read_for_is_listed_without_an_amount(): void
    {
        foreach (['2026-12-03', '2026-12-04', '2026-12-05', '2026-11-20'] as $date) {
            Attendance::create(['company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => $date, 'status' => 'present']);
        }
        $this->sent($this->ravi, '2026-12-04', 100);
        // Read for somebody else, so this rider had nothing that day.
        $this->parcel('S-1', $this->sita, 700, '2026-12-05');

        $days = $this->days($this->ravi);
        $this->assertSame(['2026-12-03'], array_keys($days), 'nothing before the app had parcels at all');
        $this->assertSame('unread', $days['2026-12-03']['status']);
        $this->assertNull($days['2026-12-03']['amount']);
    }

    public function test_a_missed_day_is_sent_once_with_the_parcels_from_the_dms(): void
    {
        $this->parcel('R-1', $this->ravi, 1000, '2026-12-10');
        $this->parcel('R-2', $this->ravi, 500, '2026-12-10');

        $this->as($this->ravi);
        // The check on collections is off, and a missed day still has to add up.
        $this->handIn('2026-12-10', ['cash_in' => 1400])->assertStatus(422)->assertJsonPath('needs_reason', true);
        $id = $this->handIn('2026-12-10', ['cash_in' => 900, 'fonepay_in' => 600, 'total_parcels' => 40, 'parcel_amount' => 9])
            ->assertCreated()->assertJsonPath('total_parcels', 2)->assertJsonPath('mismatch_reason', null)->json('id');
        $this->assertSame(2, DmsRiderAssignment::where('daily_collection_id', $id)->count());

        $this->handIn('2026-12-10', ['cash_in' => 1500])->assertStatus(422);
        $this->assertSame(1, DailyCollection::count());
        $this->assertSame([], $this->days($this->ravi));
    }

    public function test_a_mistake_goes_to_an_admin_and_a_rejected_day_comes_back(): void
    {
        $manager = $this->member('Manager', 'hr_manager');
        $admin = $this->member('Admin', 'company_admin');
        $this->parcel('R-1', $this->ravi, 1000, '2026-12-10');
        $this->as($this->ravi);
        $id = $this->handIn('2026-12-10', ['cash_in' => 900, 'mismatch_reason' => 'Gave 100 too much change'])->assertCreated()->json('id');
        $this->assertSame([], $this->days($this->ravi));

        $url = "/api/companies/{$this->company->id}/daily-collections/{$id}";
        Sanctum::actingAs($manager);
        $this->postJson("{$url}/approve")->assertForbidden();
        Sanctum::actingAs($admin);
        $this->postJson("{$url}/reject", ['review_comment' => 'Bring the 100'])->assertOk();

        $day = $this->days($this->ravi)['2026-12-10'];
        $this->assertSame('missed', $day['status']);
        $this->assertEquals(['amount' => 900, 'comment' => 'Bring the 100'], $day['rejected']);
        $this->handIn('2026-12-10', ['cash_in' => 1000])->assertCreated();
    }

    public function test_parcels_delivered_after_the_day_was_sent_are_what_is_left(): void
    {
        $this->config->update(['collection_match_from' => '2026-12-01']);
        $entry = $this->sent($this->ravi, '2026-12-10', 1000);
        $this->parcel('R-1', $this->ravi, 1000, '2026-12-10')->update(['daily_collection_id' => $entry->id]);
        $this->parcel('R-2', $this->ravi, 300, '2026-12-10');

        $day = $this->days($this->ravi)['2026-12-10'];
        $this->assertEquals(300, $day['amount']);
        $this->assertTrue($day['more_after_entry']);
        $this->handIn('2026-12-10', ['cash_in' => 300])->assertCreated();
        $this->assertSame([], $this->days($this->ravi));
    }

    public function test_the_months_totals(): void
    {
        $this->readFrom('2026-12-05');
        $this->parcel('R-0', $this->ravi, 9999, '2026-11-30');
        $this->parcel('R-1', $this->ravi, 1000, '2026-12-06');
        $this->parcel('R-2', $this->ravi, 0, '2026-12-06', RiderCodGroup::PREPAID, 'Delivered');
        $this->parcel('R-3', $this->ravi, 450, '2026-12-06', RiderCodGroup::ONLINE_PAY, 'Online Pay');
        $this->parcel('R-4', $this->ravi, 700, '2026-12-08');
        $this->parcel('R-5', $this->ravi, 2000, '2026-12-10');
        $this->parcel('R-6', $this->ravi, 300, '2026-12-14', readAt: '2026-12-15 03:30:00');
        $this->parcel('R-7', $this->ravi, 50, '2026-12-12', readAt: '2026-12-12 09:00:00');
        $this->parcel('S-1', $this->sita, 5000, '2026-12-08');
        $this->sent($this->ravi, '2026-12-06', 600, 400);
        $this->sent($this->ravi, '2026-12-08', 700, 0, 'pending');
        $this->sent($this->ravi, '2026-12-08', 650, 0, 'rejected');
        $this->sent($this->ravi, '2026-12-10', 1900, 0, 'rejected', 'Count again');
        $this->sent($this->sita, '2026-12-08', 5000);

        $this->as($this->ravi);
        $this->assertEquals([
            'transferred' => 1700, 'transferred_waiting' => 700,
            'rejected' => 2550, 'rejected_count' => 2, 'rejected_open' => 1,
            'delivered_count' => 7, 'delivered_prepaid' => 1, 'dms_collection' => 4050,
            'missed' => 2000, 'missed_days' => 1, 'due' => 300, 'unread_days' => 1,
            'counted_from' => '2026-12-05',
        ], $this->getJson('/api/rider/summary?month=2026-12')->assertOk()->json('totals'));
        $this->getJson('/api/rider/summary?month=2026-10')->assertOk()->assertJsonPath('totals.missed', 0);
    }

    public function test_it_needs_a_rider_and_works_with_no_dms_at_all(): void
    {
        $this->getJson('/api/rider/missed-days')->assertUnauthorized();
        DmsRiderSettlement::query()->delete();
        $this->as($this->ravi);
        $this->getJson('/api/rider/missed-days')->assertOk()->assertJsonPath('days', [])
            ->assertJsonPath('counted_from', null)->assertJsonPath('linked', false);
    }

    private function member(string $name, string $role): User
    {
        $user = $this->user($name, 'user');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'role' => $role]);
        CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => 'daily_cash'], ['enabled' => true]);
        foreach (['view', 'create', 'edit', 'approve'] as $action) {
            CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'module_key' => 'daily_cash', 'action' => $action]);
        }

        return $user;
    }
}
