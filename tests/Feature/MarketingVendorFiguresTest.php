<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorFigures;
use App\Models\VendorMessageSettings;
use App\Models\VendorParcel;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Each vendor's parcels and COD, read from the DMS for the marketing site. Every shop here is made up. */
class MarketingVendorFiguresTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private array $lines = [];

    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class]);
        config(['app.marketing_api_token' => 'mkt-test-token', 'services.dms.live_sync' => true]);
        $user = User::create(['name' => 'T', 'email' => 'figures@example.test', 'password_hash' => Hash::make('StrongPass!234'), 'role' => 'super_admin', 'password_changed_at' => now()]);
        $this->company = Company::create(['name' => 'Sample Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $user->id]);
        config(['app.marketing_api_default_company_id' => $this->company->id]);
        DmsSyncConfig::create(['company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test', 'dms_username' => 'u', 'dms_password' => 'p', 'branch_id' => '1', 'branch_name' => 'Head Office', 'sync_enabled' => true]);
        Vendor::create(['company_id' => $this->company->id, 'name' => 'Mint Leaf', 'phone' => '+977 980-0000021', 'vendor_type' => 'supplier', 'is_active' => true, 'created_by' => $user->id]);
        $this->lines = [
            ['vendor_name' => 'Mint Leaf (Head Office)', 'last_package_created_date' => '2026-12-21', 'total_packages' => 40, 'total_cancelled_packages' => 3, 'total_ongoing_packages' => 6, 'total_left_for_invoice' => 2,
                'total_invoiced_packages' => 29, 'total_release_cod_amount' => '50,000', 'total_ongoing_cod_amount' => 9000, 'total_ready_to_bill_amount' => 2500, 'total_invoiced_amount' => 12500, 'total_delivery_charges_earned' => 4000, 'total_pending_delivery_charges' => 1500, 'total_actual_payment_to_be_collected' => 22500],
            ['vendor_name' => 'Quiet Books', 'last_package_created_date' => '-', 'total_packages' => 0],
        ];
        Http::fake([
            '*/dmsadmin/login' => Http::response('<html><body><form action="/dmsadmin/account/userLogin" method="post"><input name="username"><input type="password" name="password"></form></body></html>'),
            '*/load-cod-report*' => fn () => Http::response(['success' => true, 'data' => $this->lines, 'totals' => [], 'totalRows' => count($this->lines), 'currentPage' => 1, 'totalPages' => 1], $this->status),
            '*' => Http::response('<html>dashboard</html>'),
        ]);
    }

    private function ask()
    {
        return $this->withToken('mkt-test-token')->getJson('/api/marketing/vendor-figures');
    }

    public function test_it_needs_the_token(): void
    {
        $this->getJson('/api/marketing/vendor-figures')->assertUnauthorized();
        $this->withToken('wrong')->getJson('/api/marketing/vendor-figures')->assertUnauthorized();
        $this->assertSame(0, VendorFigures::count());
    }

    public function test_the_secret_of_the_cash_outs_opens_the_couriers_figures_and_nothing_else(): void
    {
        config(['app.marketing_api_token' => '', 'app.marketing_api_default_company_id' => null, 'app.marketing_sync_secret' => 'shared-already']);
        $shop = Company::create(['name' => 'Sample Shop', 'base_currency_id' => $this->company->base_currency_id, 'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->company->created_by_id]);
        $ask = fn (string $key, string $path = 'vendor-figures') => $this->withToken($key)->getJson("/api/marketing/{$path}");

        $ask('wrong')->assertUnauthorized();
        $ask('shared-already', "vendor-figures?company_id={$shop->id}")->assertOk();
        $this->assertSame([$this->company->id], VendorFigures::pluck('company_id')->all());
        $ask('shared-already', 'cod-cashouts?vendor_name=Mint%20Leaf&phone=9800000021')->assertUnauthorized();
        $this->withToken('shared-already')->postJson('/api/marketing/vendors', [])->assertUnauthorized();

        // Two couriers: it can't know whose, so it says neither.
        DmsSyncConfig::create(['company_id' => $shop->id, 'dms_base_url' => 'https://dms.example.test', 'dms_username' => 'u', 'dms_password' => 'p', 'branch_id' => '2', 'branch_name' => 'Two', 'sync_enabled' => true]);
        $ask('shared-already')->assertStatus(400);

        config(['app.marketing_sync_secret' => '']);
        $ask('')->assertUnauthorized();
    }

    public function test_nothing_is_read_until_marketing_asks_and_then_every_vendor_comes(): void
    {
        $this->artisan('vendors:figures')->assertSuccessful();
        Http::assertNothingSent();

        $this->ask()->assertOk()->assertJson(['read_at' => null, 'vendors' => []]);
        $this->artisan('vendors:figures')->assertSuccessful();

        $this->ask()->assertOk()->assertJsonPath('problem', null)->assertJsonPath('vendors.0', [
            'name' => 'Mint Leaf', 'phone' => '9800000021', 'last_parcel_on' => '2026-12-21', 'parcels' => 40, 'cancelled' => 3, 'on_the_way' => 6, 'late' => null,
            'cod_paid' => 50000, 'cod_on_the_way' => 9000, 'cod_delivered' => 15000, 'cod_ready' => 2500, 'charges_due' => 1500,
        ])->assertJsonPath('vendors.1.name', 'Quiet Books')->assertJsonPath('vendors.1.phone', null)->assertJsonPath('vendors.1.last_parcel_on', null);
    }

    public function test_it_is_read_again_after_six_hours_and_not_when_nobody_asks(): void
    {
        $this->ask();
        $this->artisan('vendors:figures');
        $sent = count(Http::recorded());
        $this->artisan('vendors:figures');
        $this->assertCount($sent, Http::recorded());

        $this->travel(7)->hours();
        $this->artisan('vendors:figures');
        $this->assertGreaterThan($sent, $again = count(Http::recorded()));

        $this->travel(3)->days();
        $this->artisan('vendors:figures');
        $this->assertCount($again, Http::recorded());
    }

    public function test_when_the_dms_fails_the_last_figures_stay_and_the_reason_is_said(): void
    {
        $this->ask();
        $this->artisan('vendors:figures');
        $this->travel(7)->hours();
        $this->status = 500;
        $this->artisan('vendors:figures')->assertSuccessful();

        $answer = $this->ask()->assertOk()->assertJsonPath('vendors.0.name', 'Mint Leaf');
        $this->assertNotEmpty($answer->json('problem'));
        $this->assertStringNotContainsString('password', $answer->json('problem'));
    }

    public function test_late_parcels_come_from_the_evening_count_once_it_is_old_enough(): void
    {
        $day = $this->company->today()->toImmutable();
        $s = VendorMessageSettings::create(['company_id' => $this->company->id, 'counted_on' => $day->toDateString(), 'count_first_on' => $day->subDays(5)->toDateString()]);
        foreach ([[3, true], [2, true], [1, true], [4, false]] as $i => [$ago, $open]) {
            VendorParcel::create(['company_id' => $this->company->id, 'package_number' => "P{$i}", 'vendor_key' => 'mint leaf', 'status' => 'In Transit', 'since' => $day->subDays($ago)->toDateString(), 'is_open' => $open]);
        }
        $this->ask();
        $this->artisan('vendors:figures');
        $this->ask()->assertJsonPath('vendors.0.late', 2)->assertJsonPath('vendors.1.late', 0);

        $s->update(['counted_on' => $day->subDays(3)->toDateString()]);
        $this->travel(7)->hours();
        $this->artisan('vendors:figures');
        $this->ask()->assertJsonPath('vendors.0.late', null);
    }
}
