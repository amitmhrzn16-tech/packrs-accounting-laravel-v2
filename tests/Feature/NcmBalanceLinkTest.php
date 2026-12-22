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
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The private NCM balance link: what it shows, who can open it, when NCM is
 * read, and when that stops.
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
    private function portal(?string $dashboard = null): void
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
            'portal.nepalcanmove.com/accounts/vendor/' => Http::response($dashboard),
        ]);
    }

    public function test_the_link_shows_the_totals_read_from_ncm_and_nothing_else(): void
    {
        $this->saveLogin();
        $this->portal();
        $open = $this->makeLink();

        // Nothing has been read yet, and the link says so rather than failing.
        $this->getJson($open)->assertOk()->assertJson(['at' => null, 'pendingCod' => null]);

        $this->artisan('ncm:read-balance')->assertSuccessful();

        $res = $this->getJson($open)->assertOk();
        $this->assertEquals([
            'at' => '2026-12-22T11:43:00Z',
            'goal' => 700000,
            'pendingCod' => 2820,
            'codParcels' => 3,
            'pendingValue' => 747675,
            'valueParcels' => 555,
        ], $res->json());
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
    }

    public function test_opening_the_link_never_contacts_ncm(): void
    {
        $this->saveLogin();
        $open = $this->makeLink();
        Http::fake();

        $this->getJson($open)->assertOk();

        Http::assertNothingSent();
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
        $this->artisan('ncm:read-balance');

        $new = $this->makeLink();

        $this->getJson($old)->assertNotFound();
        $this->getJson($new)->assertOk()->assertJson(['pendingCod' => 2820]);
        $this->assertSame(1, NcmBalanceLink::count());
    }

    public function test_switching_off_closes_the_link_and_stops_the_reads(): void
    {
        $this->saveLogin();
        $open = $this->makeLink();
        $this->putJson($this->path, ['enabled' => false])->assertOk()->assertJsonPath('link.enabled', false);
        Http::fake();

        $this->getJson($open)->assertNotFound();
        $this->artisan('ncm:read-balance')->assertSuccessful();
        Http::assertNothingSent();

        // The same link works again once it is switched back on.
        $this->putJson($this->path, ['enabled' => true])->assertOk();
        $this->getJson($open)->assertOk();
    }

    public function test_a_wrong_link_is_not_found(): void
    {
        $this->getJson('/api/ncm/balance/'.str_repeat('a', 48))->assertNotFound();
    }

    public function test_ncm_is_read_every_half_hour_of_the_day_only(): void
    {
        $this->saveLogin();
        $this->portal();
        $this->makeLink();
        $reads = fn () => Http::recorded(fn ($r) => str_ends_with($r->url(), '/codPending'))->count();

        $this->artisan('ncm:read-balance');
        $this->assertSame(1, $reads());

        $this->travel(29)->minutes();
        $this->artisan('ncm:read-balance');
        $this->assertSame(1, $reads());

        $this->travel(1)->minutes();
        $this->artisan('ncm:read-balance');
        $this->assertSame(2, $reads());

        // 22:30 in Kathmandu, then 08:00 the next morning.
        $this->travelTo(Carbon::parse('2026-12-22 16:45:00', 'UTC'));
        $this->artisan('ncm:read-balance');
        $this->assertSame(2, $reads());

        $this->travelTo(Carbon::parse('2026-12-23 02:15:00', 'UTC'));
        $this->artisan('ncm:read-balance');
        $this->assertSame(3, $reads());
    }

    public function test_three_refused_sign_ins_stop_it_until_somebody_starts_it_again(): void
    {
        $this->saveLogin();
        $open = $this->makeLink();
        $this->link()->forceFill(['pending_cod' => 500, 'pending_cod_parcels' => 2, 'read_at' => now()])->save();
        // The form again after the POST is how the portal says no.
        Http::fake(['*' => Http::response(self::FORM)]);

        foreach (range(1, 3) as $time) {
            $this->artisan('ncm:read-balance')->assertFailed();
            $this->assertSame($time, $this->link()->refusals);
            $this->travel(30)->minutes();
        }
        $this->assertNotNull($this->link()->stopped_at);

        $sent = Http::recorded()->count();
        $this->artisan('ncm:read-balance')->assertSuccessful();
        $this->assertSame($sent, Http::recorded()->count());

        // The last figures stay up, with their own time.
        $this->getJson($open)->assertOk()
            ->assertJson(['pendingCod' => 500, 'at' => '2026-12-22T11:43:00Z']);

        $this->putJson($this->path, ['enabled' => true])->assertOk()
            ->assertJsonPath('link.stopped_at', null)
            ->assertJsonPath('link.last_error', null);
        $this->assertTrue($this->link()->due(now()));
    }

    public function test_a_failure_that_is_not_a_refusal_is_shown_and_tried_again(): void
    {
        $this->saveLogin();
        $this->makeLink();
        Http::fake(['*' => Http::response('Bad gateway', 502)]);

        foreach (range(1, 4) as $_) {
            $this->artisan('ncm:read-balance')->assertFailed();
            $this->travel(30)->minutes();
        }

        $this->assertNull($this->link()->stopped_at);
        $this->assertStringContainsString('502', $this->link()->last_error);
    }

    public function test_a_changed_dashboard_loses_the_pending_value_and_not_the_pending_cod(): void
    {
        $this->saveLogin();
        $this->portal('<html><body>A new design</body></html>');
        $open = $this->makeLink();

        $this->artisan('ncm:read-balance')->assertSuccessful();

        $this->getJson($open)->assertOk()
            ->assertJson(['pendingCod' => 2820, 'pendingValue' => null, 'valueParcels' => null]);
    }

    public function test_the_switch_for_all_ncm_traffic_stops_it_too(): void
    {
        $this->saveLogin();
        $this->makeLink();
        config(['services.ncm.live_sync' => false]);
        Http::fake();

        $this->artisan('ncm:read-balance')->assertSuccessful();

        Http::assertNothingSent();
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
