<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\DmsParcelStatus;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\DmsVendorLedgerEntry;
use App\Models\McpConnection;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Every parcel of a followed shop, prepaid ones too, for that shop's own order sheet. */
class DmsParcelStatusTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '9841000001';

    private User $admin;

    private Company $company;

    private DmsVendorAccount $shop;

    /** @var list<array{string, string, string, string, string}> number, vendor, phone, status, created */
    private array $parcels = [];

    /** @var list<array<string, mixed>> */
    private array $asked = [];

    private bool $broken = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->travelTo('2026-12-24 03:50:00');
        config(['services.dms.live_sync' => true]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'parcels@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = $this->company('Courier Co');
        $this->shop = $this->shop($this->company, 'Sample shoes', '173');

        $this->parcels = [
            ['PREPAID1', 'Sample shoes', self::PHONE, 'Ready to Dispatch', '2026/12/20'],
            ['RETURN01', 'Sample shoes', '984-1000002', 'Return Delivered', '2026/12/10'],
            ['INVOICE1', 'Sample shoes', '9841000003', 'Invoiced # 24638', '2026/12/01'],
        ];
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->panel($r));
    }

    public function test_every_parcel_of_a_followed_shop_is_kept_whatever_its_status(): void
    {
        $this->artisan('dms:follow-parcels')->assertSuccessful();

        $this->assertSame(
            ['INVOICE1' => 'Invoiced', 'PREPAID1' => 'Ready to Dispatch', 'RETURN01' => 'Return Delivered'],
            DmsParcelStatus::orderBy('package_number')->pluck('status', 'package_number')->all(),
        );
        $this->assertCount(1, $this->asked);
        $this->assertSame('173', $this->asked[0]['vendor']);
        $this->assertSame('created', $this->asked[0]['match_with']);
        $this->assertSame(['2026-11-09', '2026-12-24'], [$this->asked[0]['from_date'], $this->asked[0]['to_date']]);
        $this->assertArrayNotHasKey('payment_status', $this->asked[0]);
        $this->assertArrayNotHasKey('package_status', $this->asked[0]);
    }

    public function test_an_invoiced_parcel_keeps_its_invoice_number_and_no_other_does(): void
    {
        $this->parcels[] = ['INVOICE2', 'Sample shoes', '9841000004', 'Invoiced', '2026/12/02'];
        $this->parcels[] = ['HOLD0001', 'Sample shoes', '9841000005', 'Postponed # 3', '2026/12/03'];
        $this->artisan('dms:follow-parcels')->assertSuccessful();

        $this->assertSame(
            ['HOLD0001' => null, 'INVOICE1' => '24638', 'INVOICE2' => null, 'PREPAID1' => null, 'RETURN01' => null],
            DmsParcelStatus::orderBy('package_number')->pluck('invoice_no', 'package_number')->all(),
        );

        $token = McpConnection::issue($this->company->id, $this->admin->id, 'laptop')['token'];
        $text = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'dms_and_ncm', 'arguments' => ['view' => 'parcel_status', 'search' => '9841000003']],
        ])->assertOk()->json('result.content.0.text');
        $this->assertSame('24638', json_decode($text, true)['rows'][0]['invoice_no']);
    }

    public function test_the_books_are_not_touched(): void
    {
        $this->artisan('dms:follow-parcels')->assertSuccessful();

        $this->assertSame(0, DmsPackage::count());
        $this->assertSame(0, DmsVendorLedgerEntry::count());
    }

    public function test_the_next_run_updates_and_forgets_what_the_dms_no_longer_has(): void
    {
        $this->artisan('dms:follow-parcels')->assertSuccessful();
        $this->parcels = [['PREPAID1', 'Sample shoes', self::PHONE, 'Delivered', '2026/12/20']];
        $this->artisan('dms:follow-parcels')->assertSuccessful();

        $this->assertSame(['PREPAID1' => 'Delivered'], DmsParcelStatus::pluck('status', 'package_number')->all());
    }

    public function test_a_failed_or_empty_reading_leaves_the_last_one(): void
    {
        $this->artisan('dms:follow-parcels')->assertSuccessful();

        $this->broken = true;
        $this->artisan('dms:follow-parcels')->assertFailed();
        $this->broken = false;
        $this->parcels = [];
        $this->artisan('dms:follow-parcels')->assertFailed();

        $this->assertSame(3, DmsParcelStatus::count());
    }

    public function test_another_shops_parcels_are_never_kept_when_the_filter_falls_open(): void
    {
        $this->parcels[] = ['OTHER001', 'second shop', '9841000009', 'Receive', '2026/12/20'];
        $this->artisan('dms:follow-parcels')->assertSuccessful();

        $this->assertSame(0, DmsParcelStatus::where('package_number', 'OTHER001')->count());
    }

    public function test_a_shop_the_panel_does_not_offer_is_not_read_as_every_shop(): void
    {
        $this->shop->update(['dms_vendor_ref' => '999', 'vendor_name' => 'Unknown shop']);
        $this->artisan('dms:follow-parcels')->assertFailed();

        $this->assertSame([], $this->asked);
    }

    public function test_a_shop_stored_by_name_is_found_in_the_panels_list(): void
    {
        $this->shop->update(['dms_vendor_ref' => 'sample shoes']);
        $this->artisan('dms:follow-parcels')->assertSuccessful();

        $this->assertSame('173', $this->asked[0]['vendor']);
    }

    public function test_nothing_is_asked_for_a_shop_nobody_ticked(): void
    {
        $this->shop->update(['track_parcels' => false]);
        $this->artisan('dms:follow-parcels')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_shop_known_only_from_its_parcels_can_be_followed_and_stopped(): void
    {
        $this->shop->delete();
        DmsPackage::create([
            'company_id' => $this->company->id, 'package_number' => 'COD00001', 'vendor_name' => 'Sample shoes',
            'cod_amount' => 900, 'status' => 'Delivered', 'delivery_date' => '2026-12-20',
        ]);
        Sanctum::actingAs($this->admin);

        $this->follow('Sample shoes', true)->assertOk();
        $this->getJson("/api/companies/{$this->company->id}/dms-sync/vendors")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.track_parcels', true);
        $this->artisan('dms:follow-parcels')->assertSuccessful();
        $this->assertSame('173', $this->asked[0]['vendor']);
        $this->assertSame(3, DmsParcelStatus::count());

        $this->follow('Sample shoes', false)->assertOk();
        $this->assertSame([false], DmsVendorAccount::pluck('track_parcels')->all());
    }

    public function test_a_shop_already_on_record_is_not_added_twice(): void
    {
        $this->shop->update(['track_parcels' => false]);
        Sanctum::actingAs($this->admin);
        $this->follow('sample shoes (Chabahil)', true)->assertOk();

        $this->assertSame([true], DmsVendorAccount::pluck('track_parcels')->all());
    }

    public function test_a_name_no_parcel_carries_is_refused(): void
    {
        Sanctum::actingAs($this->admin);
        $this->follow('Nobody', true)->assertStatus(422);

        $this->assertSame(1, DmsVendorAccount::count());
    }

    /** On a shop's own connection every record is a name whose parcels it books. */
    public function test_a_shops_own_connection_never_gains_another_shop(): void
    {
        DmsSyncConfig::query()->update(['perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR]);
        DmsPackage::create([
            'company_id' => $this->company->id, 'package_number' => 'COD00002', 'vendor_name' => 'second shop',
            'cod_amount' => 900, 'status' => 'Delivered', 'delivery_date' => '2026-12-20',
        ]);
        Sanctum::actingAs($this->admin);
        $this->follow('second shop', true)->assertStatus(422);

        $this->assertSame(1, DmsVendorAccount::count());
    }

    public function test_several_phones_are_looked_up_at_once_and_no_phone_comes_back(): void
    {
        $this->artisan('dms:follow-parcels')->assertSuccessful();
        Sanctum::actingAs($this->admin);

        $res = $this->getJson($this->url(['search' => self::PHONE.', 9841000002,9849999999']))->assertOk();
        $this->assertSame(
            ['PREPAID1' => [self::PHONE], 'RETURN01' => ['9841000002']],
            collect($res->json('data'))->pluck('matched', 'package_number')->all(),
        );
        $this->assertArrayNotHasKey('customer_phone', $res->json('data.0'));

        $this->assertSame([], $this->getJson($this->url(['search' => ' , ']))->assertOk()->json('data'));
        $this->assertSame([], $this->getJson($this->url(['search' => '%']))->assertOk()->json('data'));
        $this->assertSame(1, $this->getJson($this->url(['from' => '2026-12-15', 'vendor' => 'SAMPLE SHOES']))->assertOk()->json('total'));
    }

    public function test_another_company_sees_none_of_it(): void
    {
        $this->artisan('dms:follow-parcels')->assertSuccessful();
        $other = $this->company('Other Co');
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/companies/{$other->id}/dms-sync/parcel-status")->assertOk()->assertJsonPath('total', 0);
    }

    public function test_the_connector_answers_without_phones(): void
    {
        $this->artisan('dms:follow-parcels')->assertSuccessful();
        $token = McpConnection::issue($this->company->id, $this->admin->id, 'laptop')['token'];

        $text = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'dms_and_ncm', 'arguments' => ['view' => 'parcel_status', 'from' => '2026-12-15']],
        ])->assertOk()->json('result.content.0.text');
        $row = json_decode($text, true)['rows'][0];

        $this->assertSame(['PREPAID1', 'Ready to Dispatch'], [$row['package_number'], $row['status']]);
        $this->assertArrayHasKey('read_at', $row);
        $this->assertStringNotContainsString(self::PHONE, $text);
    }

    public function test_it_runs_before_the_daily_sheet_checks(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, 'dms:follow-parcels'));

        $this->assertSame('35 9,13,19,21 * * *', $event->expression);
        $this->assertSame('Asia/Kathmandu', (string) $event->timezone);
    }

    private function follow(string $shop, bool $followed)
    {
        return $this->postJson("/api/companies/{$this->company->id}/dms-sync/followed-shops", ['vendor_name' => $shop, 'followed' => $followed]);
    }

    private function url(array $query): string
    {
        return "/api/companies/{$this->company->id}/dms-sync/parcel-status?".http_build_query($query);
    }

    private function company(string $name): Company
    {
        return Company::create([
            'name' => $name, 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
    }

    private function shop(Company $company, string $name, string $ref): DmsVendorAccount
    {
        $config = DmsSyncConfig::create([
            'company_id' => $company->id, 'dms_base_url' => 'https://dms.example.test', 'dms_username' => 'master',
            'dms_password' => 'secret', 'branch_id' => '1', 'sync_enabled' => true,
        ]);

        return DmsVendorAccount::create([
            'company_id' => $company->id, 'config_id' => $config->id, 'dms_vendor_ref' => $ref,
            'vendor_name' => $name, 'track_parcels' => true,
        ]);
    }

    private function panel(Request $r)
    {
        return match (parse_url($r->url(), PHP_URL_PATH)) {
            '/dmsadmin/login' => Http::response('<form action="/dmsadmin/account/userLogin" method="post"><input name="username"><input type="password" name="password"></form>'),
            '/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>'),
            '/dmsadmin/package' => isset($r['action']) ? $this->search($r)
                : Http::response('<form><select name="vendor"><option value="">Select Vendor</option><option value="173">Sample shoes (Chabahil)</option><option value="174">second shop (Chabahil)</option></select></form>'),
        };
    }

    private function search(Request $r)
    {
        if ($this->broken) {
            return Http::response('Busy', 503);
        }
        $this->asked[] = $r->data();
        $rows = implode('', array_map(
            fn ($p) => "<tr><td>1</td><td>Chabahil</td><td>{$p[0]}</td><td>{$p[1]}</td><td>Receiver</td><td>{$p[2]}</td><td>{$p[4]}</td><td>1,900</td><td>Inside Valley</td><td>{$p[3]}</td></tr>",
            $this->parcels,
        ));

        return Http::response('<html><body><table><thead><tr><th>S.no.</th><th>Branch</th><th>Package ID</th><th>Vendor Name</th><th>Customer</th><th>Mobile</th><th>Created Date</th><th>Package Amount</th><th>Package Type</th><th>Status</th></tr></thead><tbody>'
            .$rows.'</tbody></table></body></html>');
    }
}
