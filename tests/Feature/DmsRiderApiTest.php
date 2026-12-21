<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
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

    private string $date = '2026-12-15';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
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
}
