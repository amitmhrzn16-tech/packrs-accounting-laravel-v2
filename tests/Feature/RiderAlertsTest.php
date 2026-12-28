<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\Pickup;
use App\Models\RiderAlert;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\RiderCodGroup;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What riders are told. What must never slip: the same news twice, another
 * rider's news, and an alert that fails taking the pickup or the review with it.
 */
class RiderAlertsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Staff $ravi;

    private Staff $sita;

    private DmsVendorAccount $shoes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-15 04:15:00'); // 10 AM in Kathmandu.
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Test', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->owner->id, 'timezone' => 'Asia/Kathmandu',
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['staff', 'attendance'], $this->owner);
        $config = DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'x', 'branch_id' => '1', 'sync_enabled' => true,
        ]);
        $this->ravi = $this->rider('Ravi Shrestha');
        $this->sita = $this->rider('Sita Rai');
        $this->shoes = DmsVendorAccount::create(['company_id' => $this->company->id, 'config_id' => $config->id, 'dms_vendor_ref' => '11', 'vendor_name' => 'Sample Shoes']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $utc): void
    {
        CarbonImmutable::setTestNow($utc);
        Carbon::setTestNow($utc);
    }

    private function rider(string $name): Staff
    {
        return Staff::create([
            'company_id' => $this->company->id, 'name' => $name, 'position' => 'Rider', 'salary' => 31000,
            'is_active' => true, 'can_login' => true, 'created_by' => $this->owner->id,
        ]);
    }

    private function pickup(?Staff $rider, array $more = []): Pickup
    {
        return Pickup::create($more + [
            'company_id' => $this->company->id, 'vendor_id' => $this->shoes->id, 'day' => '2026-12-15',
            'slot' => 'morning', 'rider_id' => $rider?->id, 'expected' => 4,
        ]);
    }

    private function missed(Staff $rider, string $number, string $date): void
    {
        DmsRiderSettlement::firstOrCreate(['company_id' => $this->company->id, 'date' => '2026-12-01', 'rider_key' => 'anybody'], [
            'rider_name' => 'Anybody', 'assigned_count' => 1, 'delivered_count' => 1, 'delivered_cod' => 100, 'status' => 'unknown_rider',
        ]);
        DmsRiderAssignment::create([
            'company_id' => $this->company->id, 'package_number' => $number, 'rider_name' => $rider->name,
            'rider_key' => mb_strtolower($rider->name), 'staff_id' => $rider->id, 'vendor_name' => 'Shop', 'status' => 'Delivered',
            'cod_amount' => 1000, 'cod_group' => RiderCodGroup::CASH, 'assigned_date' => $date, 'delivery_date' => $date,
            'is_delivered' => true, 'first_seen_at' => now(), 'last_seen_at' => CarbonImmutable::parse($date)->addDay()->setTime(6, 0),
        ]);
    }

    /** @return list<string> */
    private function told(Staff $rider): array
    {
        return RiderAlert::where('staff_id', $rider->id)->orderBy('created_at')->orderBy('title')->pluck('title')->all();
    }

    /** One location post, as the phone app's tracking service sends it. */
    private function phone(Staff $rider, array $more = ['alerts' => true])
    {
        Sanctum::actingAs($rider, ['*'], 'staff');

        return $this->postJson('/api/rider/attendance/location', $more + ['pings' => [['lat' => 27.7, 'lng' => 85.3]]])->assertOk();
    }

    public function test_a_rider_is_told_of_a_pickup_once(): void
    {
        $p = $this->pickup($this->ravi);
        $p->update(['note' => 'Ring first']);
        $p->update(['expected' => 9]);

        $this->assertSame(['New pickup'], $this->told($this->ravi));
        $this->assertSame('Sample Shoes, this morning, about 4 parcels.', RiderAlert::first()->body);
        $this->assertSame([], $this->told($this->sita));
    }

    public function test_a_pickup_with_no_rider_or_another_day_tells_nobody(): void
    {
        $this->pickup(null);
        $this->pickup($this->ravi, ['day' => '2026-12-16', 'slot' => 'afternoon']);
        $this->assertSame(0, RiderAlert::count());
    }

    public function test_a_moved_pickup_tells_the_new_rider_and_the_old_one_only_if_they_saw_it(): void
    {
        $p = $this->pickup($this->ravi)->load('rider');
        $p->update(['rider_id' => $this->sita->id]);
        $this->assertSame([], $this->told($this->ravi), 'never reached him, so there is nothing to take back');
        $this->assertSame(['New pickup'], $this->told($this->sita));

        $id = $this->phone($this->sita)->json('alerts.0.id');
        $this->phone($this->sita, ['alerts' => true, 'alerts_shown' => [$id]]);
        $p->update(['rider_id' => $this->ravi->id]);
        $this->assertSame(['Pickup no longer yours'], $this->told($this->sita));
        $this->assertSame(['New pickup'], $this->told($this->ravi));

        $p->update(['rider_id' => $this->sita->id]);
        $this->assertSame(['New pickup'], $this->told($this->sita));
    }

    public function test_a_cancelled_pickup_is_taken_back(): void
    {
        $p = $this->pickup($this->ravi);
        RiderAlert::query()->update(['read_at' => now()]);
        $p->update(['status' => Pickup::CANCELLED]);
        $this->assertSame(['Pickup no longer yours'], $this->told($this->ravi));
    }

    public function test_a_rejected_submission_is_told_with_the_reason_and_an_approved_one_is_not(): void
    {
        $sent = fn (string $date) => DailyCollection::create([
            'company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => $date, 'cash_in' => 9000, 'fonepay_in' => 7850, 'status' => 'pending',
        ]);
        $sent('2026-12-12')->update(['status' => 'approved']);
        $sent('2026-12-13')->update(['status' => 'rejected', 'review_comment' => 'Fonepay is short']);

        $this->assertSame(['Submission rejected'], $this->told($this->ravi));
        $this->assertSame('13 Dec, Rs 16,850. Fonepay is short', RiderAlert::first()->body);
    }

    public function test_the_morning_reminder_comes_once_a_day_and_stops_when_the_day_is_in(): void
    {
        $this->missed($this->ravi, 'R-1', '2026-12-10');
        $this->missed($this->ravi, 'R-2', '2026-12-14');
        $this->artisan('riders:remind-missed')->assertSuccessful();
        $this->artisan('riders:remind-missed')->assertSuccessful();
        $this->assertSame(['2 days to hand in'], $this->told($this->ravi));
        $this->assertSame([], $this->told($this->sita));

        foreach (['2026-12-10', '2026-12-14'] as $date) {
            DailyCollection::create(['company_id' => $this->company->id, 'staff_id' => $this->ravi->id, 'date' => $date, 'cash_in' => 1000, 'status' => 'pending']);
        }
        $this->at('2026-12-16 04:15:00');
        $this->artisan('riders:remind-missed')->assertSuccessful();
        $this->assertSame([], $this->told($this->ravi));
    }

    public function test_riders_who_left_and_companies_without_the_dms_are_not_reminded(): void
    {
        $this->missed($this->ravi, 'R-1', '2026-12-10');
        $this->ravi->update(['is_active' => false]);
        $this->artisan('riders:remind-missed')->assertSuccessful();
        $this->ravi->update(['is_active' => true]);
        DmsSyncConfig::query()->update(['sync_enabled' => false]);
        $this->artisan('riders:remind-missed')->assertSuccessful();
        $this->assertSame(0, RiderAlert::count());
    }

    public function test_the_phone_gets_an_alert_until_it_says_it_was_shown(): void
    {
        $this->pickup($this->ravi);
        $first = $this->phone($this->ravi)->json('alerts');
        $this->assertSame(['New pickup'], array_column($first, 'title'));
        $this->assertSame(['id', 'title', 'body'], array_keys($first[0]));
        $this->assertCount(1, $this->phone($this->ravi)->json('alerts'), 'the answer may have been lost on the way');

        $this->phone($this->sita, ['alerts' => true, 'alerts_shown' => [$first[0]['id']]]);
        $this->assertCount(1, $this->phone($this->ravi)->json('alerts'), 'another rider cannot settle it');
        $this->assertSame([], $this->phone($this->ravi, ['alerts' => true, 'alerts_shown' => [$first[0]['id']]])->json('alerts'));
    }

    public function test_the_app_riders_have_now_is_answered_as_before(): void
    {
        $this->pickup($this->ravi);
        $this->phone($this->ravi, [])->assertJsonMissingPath('alerts');
        $this->assertNull(RiderAlert::first()->shown_at);
    }

    public function test_old_and_read_alerts_do_not_reach_the_phone(): void
    {
        $this->pickup($this->ravi);
        $this->at('2026-12-15 17:00:00');
        $this->assertSame([], $this->phone($this->ravi)->json('alerts'));

        $this->pickup($this->sita, ['slot' => 'afternoon']);
        Sanctum::actingAs($this->sita, ['*'], 'staff');
        $this->postJson('/api/rider/alerts/read')->assertOk()->assertJsonPath('unread', 0);
        $this->assertSame([], $this->phone($this->sita)->json('alerts'));
    }

    public function test_a_rider_sees_and_reads_only_their_own(): void
    {
        $this->pickup($this->ravi);
        $this->pickup($this->sita, ['slot' => 'afternoon']);
        Sanctum::actingAs($this->ravi, ['*'], 'staff');
        $this->getJson('/api/rider/alerts')->assertOk()->assertJsonPath('unread', 1)->assertJsonCount(1, 'alerts');
        $this->postJson('/api/rider/alerts/read', ['ids' => [RiderAlert::where('staff_id', $this->sita->id)->value('id')]])->assertOk();
        $this->assertSame(2, RiderAlert::whereNull('read_at')->count());
    }

    public function test_a_failed_alert_does_not_stop_the_pickup(): void
    {
        Schema::drop('rider_alerts');
        $this->assertTrue($this->pickup($this->ravi)->exists);
    }
}
