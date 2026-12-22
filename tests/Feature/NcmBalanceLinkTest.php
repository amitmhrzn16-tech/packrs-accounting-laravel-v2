<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\NcmBalanceLink;
use App\Models\NcmConfig;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Ncm\NcmSyncService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The private NCM balance link: what it shows, who can open it, and that it
 * rides on the NCM sync without costing a sign-in.
 */
class NcmBalanceLinkTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        // 17:28 in Kathmandu.
        $this->travelTo(Carbon::parse('2026-12-22 11:43:00', 'UTC'));

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'ncm-link@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->path = "/api/companies/{$this->company->id}/ncm/balance-link";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'ncm'],
            ['enabled' => true],
        );
    }

    private function saveLogin(): void
    {
        NcmConfig::create([
            'company_id' => $this->company->id,
            'environment' => 'production',
            'base_url' => 'https://portal.nepalcanmove.com',
            'api_token' => 'token',
            'portal_email' => 'vendor@example.test',
            'portal_password' => 'p4ss',
            'sync_enabled' => true,
        ]);
    }

    /** Make a link as the page does, and give back its path. */
    private function makeLink(array $body = []): string
    {
        Sanctum::actingAs($this->admin, ['*']);
        $url = $this->postJson($this->path, $body)->assertOk()->json('url');

        return parse_url($url, PHP_URL_PATH);
    }

    private function link(): NcmBalanceLink
    {
        return NcmBalanceLink::where('company_id', $this->company->id)->firstOrFail();
    }

    private const FORM = '<form><input type="hidden" name="csrfmiddlewaretoken" value="csrf-abc">'
        .'<input name="email"><input type="password" name="password"></form>';

    /** The portal, answering a sign-in and the two pages. */
    private function portal(string|\Closure|null $dashboard = null): void
    {
        // The way the live dashboard is laid out: number then label in the
        // boxes at the top, label then rupees further down, and a chart script
        // that names the same things.
        $dashboard ??= '<html><body><script>var x = "Pending Value Rs. 1 In Delivery";</script>'
            .'<div><h3>123662</h3><p>Delivered</p></div>'
            .'<div><h3>500</h3><p>In Delivery</p></div><div><h3>9</h3><p>Hold Orders</p></div>'
            .'<div><h3>55</h3><p>Return Process</p><span>RTV 45</span></div>'
            .'<div><h3>Rs. 2,820.00</h3><p>Pending COD</p></div>'
            .'<table><tr><td>PENDING&nbsp;VALUE</td><td>Rs. 747,675.00</td></tr></table></body></html>';

        Http::fake([
            'portal.nepalcanmove.com/login/' => fn ($request) => Http::response(
                $request->method() === 'POST' ? '<html>Dashboard</html>' : self::FORM,
            ),
            'portal.nepalcanmove.com/accounts/vendor/codPending' => Http::response(
                '<table><thead><tr><th>Order ID</th><th>COD</th><th>Returned</th><th>Charge</th><th>Net</th></tr></thead>'
                .'<tbody><tr><td>#1</td><td>950.00</td><td>0</td><td>170.00</td><td>780.00</td></tr>'
                .'<tr><td>#2</td><td>2,350.00</td><td>0</td><td>165.50</td><td>2,184.50</td></tr>'
                .'<tr><td>#3-RTV</td><td>0.00</td><td>0</td><td>144.50</td><td>-144.50</td></tr></tbody></table>',
            ),
            'portal.nepalcanmove.com/accounts/vendor/codtransfer*' => Http::response(
                '<table><thead><tr><th>COD ID</th><th>Transfer Date</th><th>Orders Count</th><th>Amount</th></tr></thead><tbody>'
                .'<tr><td>COD3</td><td>July 26, 2026</td><td>2</td><td>300.50</td></tr>'
                .'<tr><td>COD2</td><td>July 26, 2026</td><td>1</td><td>200.00</td></tr>'
                .'<tr><td>COD1</td><td>July 23, 2026</td><td>9</td><td>9,999.00</td></tr></tbody></table>',
            ),
            'portal.nepalcanmove.com/accounts/vendor/codExport/*' => Http::response(
                "Order Id,COD,Delivery Charge,Net\n",
            ),
            'portal.nepalcanmove.com/accounts/vendor/' => is_string($dashboard) ? Http::response($dashboard) : $dashboard,
        ]);
    }

    /** The part of the hourly sync, and of the Sync Now button, that reads the COD. */
    private function sync(): array
    {
        return app(NcmSyncService::class)->refreshCodPosition(
            NcmConfig::where('company_id', $this->company->id)->firstOrFail(),
        );
    }

    private function signIns(): int
    {
        return Http::recorded(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/login/'))->count();
    }

    public function test_the_link_shows_the_totals_from_the_sync_and_nothing_else(): void
    {
        $this->saveLogin();
        $this->portal();
        $open = $this->makeLink();

        // Nothing has been read yet, and the link says so rather than failing.
        $this->getJson($open)->assertOk()->assertJson(['at' => null, 'pendingCod' => null, 'lastPayout' => null]);

        $this->assertTrue($this->sync()['ok']);

        $res = $this->getJson($open)->assertOk();
        $this->assertEquals([
            'at' => '2026-12-22T11:43:00Z',
            'goal' => 700000,
            'pendingCod' => 2820,
            'codParcels' => 3,
            'pendingValue' => 747675,
            'valueParcels' => 555,
            // Two batches on the last day, and not the one before it.
            'lastPayout' => 500.5,
            'lastPayoutOn' => '2026-07-26',
        ], $res->json());
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
    }

    public function test_the_link_costs_no_extra_sign_in(): void
    {
        $this->saveLogin();
        $this->portal();
        $dashboards = fn () => Http::recorded(fn ($r) => str_ends_with($r->url(), '/accounts/vendor/'))->count();

        // Once to get the transfers' statements out of the way, which are read
        // a single time each, then once to count an ordinary hour.
        $this->sync();
        $before = $this->signIns();
        $this->sync();
        $ordinary = $this->signIns() - $before;
        // Without a link the sync asks for nothing it did not ask for before.
        $this->assertSame(0, $dashboards());

        $this->makeLink();
        $before = $this->signIns();
        $this->sync();
        $this->assertSame($ordinary, $this->signIns() - $before);
        $this->assertSame(1, $dashboards());

        // Switched off is the same as no link.
        $this->putJson($this->path, ['enabled' => false])->assertOk();
        $this->sync();
        $this->assertSame(1, $dashboards());
    }

    public function test_opening_the_link_never_contacts_ncm(): void
    {
        $this->saveLogin();
        $open = $this->makeLink();
        Http::fake();

        $this->getJson($open)->assertOk();

        Http::assertNothingSent();
    }

    public function test_a_new_link_starts_from_the_figure_the_sync_already_holds(): void
    {
        $this->saveLogin();
        NcmConfig::where('company_id', $this->company->id)->firstOrFail()->forceFill([
            'pending_cod_amount' => 18279, 'pending_cod_orders' => 17,
            'pending_cod_fetched_at' => now()->subMinutes(20),
        ])->save();

        $this->getJson($this->makeLink())->assertOk()->assertJson([
            'at' => '2026-12-22T11:23:00Z', 'pendingCod' => 18279, 'codParcels' => 17, 'pendingValue' => null,
        ]);
    }

    public function test_the_link_is_given_once_and_kept_only_as_a_hash(): void
    {
        $this->saveLogin();
        $secret = basename($this->makeLink());

        $this->assertSame(48, strlen($secret));
        $this->assertStringNotContainsString($secret, json_encode($this->link()->getAttributes()));

        $shown = $this->getJson($this->path)->assertOk();
        $this->assertStringNotContainsString($secret, $shown->getContent());
        $this->assertStringNotContainsString($this->link()->secret_hash, $shown->getContent());
    }

    public function test_replacing_ends_the_old_link_and_keeps_the_figures(): void
    {
        $this->saveLogin();
        $this->portal();
        $old = $this->makeLink();
        $this->sync();

        $new = $this->makeLink();

        $this->getJson($old)->assertNotFound();
        $this->getJson($new)->assertOk()->assertJson(['pendingCod' => 2820, 'pendingValue' => 747675]);
        $this->assertSame(1, NcmBalanceLink::count());
    }

    public function test_switching_off_closes_the_link_until_it_is_switched_on(): void
    {
        $this->saveLogin();
        $open = $this->makeLink();

        $this->putJson($this->path, ['enabled' => false])->assertOk()->assertJsonPath('link.enabled', false);
        $this->getJson($open)->assertNotFound();

        $this->putJson($this->path, ['enabled' => true])->assertOk();
        $this->getJson($open)->assertOk();
    }

    public function test_a_wrong_link_is_not_found(): void
    {
        $this->getJson('/api/ncm/balance/'.str_repeat('a', 48))->assertNotFound();
    }

    public function test_a_failed_sync_leaves_the_last_figures_up_with_their_own_time(): void
    {
        $this->saveLogin();
        $open = $this->makeLink();
        $this->link()->forceFill(['pending_cod' => 500, 'pending_cod_parcels' => 2, 'read_at' => now()])->save();
        // The form again after the POST is how the portal says no.
        Http::fake(['*' => Http::response(self::FORM)]);
        $this->travel(1)->hours();

        $this->assertFalse($this->sync()['ok']);

        $this->getJson($open)->assertOk()->assertJson(['pendingCod' => 500, 'at' => '2026-12-22T11:43:00Z']);
    }

    public function test_a_changed_dashboard_loses_the_pending_value_and_nothing_else(): void
    {
        $this->saveLogin();
        $this->portal('<html><body>A new design</body></html>');
        $open = $this->makeLink();

        $this->assertTrue($this->sync()['ok']);

        $this->getJson($open)->assertOk()
            ->assertJson(['pendingCod' => 2820, 'pendingValue' => null, 'valueParcels' => null]);
    }

    public function test_a_dashboard_that_fails_does_not_fail_the_sync(): void
    {
        $this->saveLogin();
        $this->portal(fn () => Http::response('Bad gateway', 502));
        $open = $this->makeLink();

        $this->assertTrue($this->sync()['ok']);

        $this->getJson($open)->assertJson(['pendingCod' => 2820, 'pendingValue' => null]);
    }

    public function test_a_link_needs_a_saved_ncm_login(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson($this->path)->assertStatus(422);
        $this->assertSame(0, NcmBalanceLink::count());
    }

    public function test_the_target_can_be_set_and_changed(): void
    {
        $this->saveLogin();
        $open = $this->makeLink(['goal' => 500000]);
        $this->getJson($open)->assertJson(['goal' => 500000]);

        $this->putJson($this->path, ['goal' => 0])->assertStatus(422);
        $this->putJson($this->path, ['goal' => 800000])->assertOk();
        $this->getJson($open)->assertJson(['goal' => 800000]);
    }

    public function test_the_page_side_needs_a_sign_in(): void
    {
        $this->getJson($this->path)->assertUnauthorized();
        $this->postJson($this->path)->assertUnauthorized();
        $this->putJson($this->path, ['enabled' => false])->assertUnauthorized();
    }
}
