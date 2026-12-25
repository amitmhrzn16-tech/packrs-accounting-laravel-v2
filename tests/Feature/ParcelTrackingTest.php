<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\ParcelTrackingLink;
use App\Models\TrackedParcel;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\Tracking\ParcelStep;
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
        $answer->assertJsonPath('parcels', [
            ['shop' => 'Girliyapa', 'step' => 'with_rider', 'since' => '2026-12-25', 'booked_on' => '2026-12-23'],
            ['shop' => 'Girliyapa', 'step' => 'delivered', 'since' => null, 'booked_on' => '2026-12-23'],
        ]);
        foreach (['Sita', 'Hidden', '4321', '9812345678', 'AAA1'] as $private) {
            $this->assertStringNotContainsString($private, $answer->getContent());
        }
        $this->ask($key, '9841111111')->assertJsonCount(1, 'parcels');
        $this->ask($key, '9855555555')->assertOk()->assertJsonCount(0, 'parcels');
        $this->ask($key, '12345')->assertUnprocessable();
        $this->withToken($key)->postJson('/api/parcel-tracking', ['phone' => ['x']])->assertUnprocessable();
    }

    public function test_paperwork_keeps_the_delivery_day_and_older_days_never_win(): void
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
        $this->ask($key, '9822222222')->assertJsonPath('parcels.0.since', '2026-12-25');
        $this->travel(15)->days();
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

    public function test_every_status_has_a_step_a_customer_understands(): void
    {
        foreach (['Ready_To-Pick ' => 'booked', 'Invoiced # 5' => 'delivered', 'Online Pay (Vendor)' => 'delivered',
            'Call Not Received' => 'no_answer', 'Returned to Warehouse' => 'returning', 'Delivery Return Receive' => 'returning',
            'Something New' => 'with_us'] as $status => $step) {
            $this->assertSame($step, ParcelStep::of($status), $status);
        }
    }
}
