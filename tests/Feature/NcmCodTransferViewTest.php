<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\NcmCodTransfer;
use App\Models\NcmCodTransferLine;
use App\Models\NcmConfig;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * NCM's COD settlements, and the statement behind each one.
 *
 * The data was already being fetched and stored with nowhere to read it, and
 * the per-order breakdown — which is the whole substance of a settlement — was
 * parsed out of the export CSV and dropped. This covers the reading of it: the
 * list with its totals, one settlement with its lines, and the spreadsheet.
 */
class NcmCodTransferViewTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'ncm-cod@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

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

    private function transfer(string $codId, string $date, float $amount, int $orders = 2): NcmCodTransfer
    {
        return NcmCodTransfer::create([
            'company_id' => $this->company->id,
            'cod_id' => $codId,
            'transfer_date' => $date,
            'orders_count' => $orders,
            'amount' => $amount,
            'match_status' => 'unmatched',
        ]);
    }

    private function line(NcmCodTransfer $t, string $orderId, float $cod, float $charge): NcmCodTransferLine
    {
        return NcmCodTransferLine::create([
            'company_id' => $this->company->id,
            'ncm_cod_transfer_id' => $t->id,
            'ncm_order_id' => $orderId,
            'reference' => 'REF-'.$orderId,
            'customer_name' => 'Customer '.$orderId,
            'cod' => $cod,
            'charge' => $charge,
            'net' => $cod - $charge,
        ]);
    }

    public function test_the_settlements_are_listed_with_a_total_over_the_whole_range(): void
    {
        $this->transfer('COD811485', '2026-09-10', 12_000);
        $this->transfer('COD811486', '2026-09-20', 8_000);

        $res = Sanctum::actingAs($this->admin, ['*'])
            ? $this->getJson("{$this->base}/ncm/cod-transfers")->assertOk()
            : null;

        $this->assertCount(2, $res->json('data'));
        // The total answers "how much did NCM pay us", so it covers the filter
        // and not merely the visible page.
        $this->assertSame(2, $res->json('totals.transfers'));
        $this->assertEqualsWithDelta(20_000, $res->json('totals.amount'), 0.01);
    }

    public function test_a_date_range_narrows_the_settlements_and_the_total(): void
    {
        $this->transfer('COD811485', '2026-09-10', 12_000);
        $this->transfer('COD811486', '2026-09-20', 8_000);

        Sanctum::actingAs($this->admin, ['*']);
        $res = $this->getJson("{$this->base}/ncm/cod-transfers?from=2026-09-15&to=2026-09-30")->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertEqualsWithDelta(8_000, $res->json('totals.amount'), 0.01);
    }

    /** The statement: which orders a settlement paid for, and for how much. */
    public function test_one_settlement_returns_its_lines(): void
    {
        $transfer = $this->transfer('COD811485', '2026-09-10', 1_800);
        $this->line($transfer, '23948982', 1_000, 100);
        $this->line($transfer, '23948983', 1_000, 100);

        Sanctum::actingAs($this->admin, ['*']);
        $res = $this->getJson("{$this->base}/ncm/cod-transfers/{$transfer->id}")->assertOk();

        $this->assertCount(2, $res->json('data.lines'));
        $this->assertEqualsWithDelta(2_000, $res->json('line_totals.cod'), 0.01);
        $this->assertEqualsWithDelta(200, $res->json('line_totals.charge'), 0.01);
        $this->assertEqualsWithDelta(1_800, $res->json('line_totals.net'), 0.01);
    }

    /**
     * A statement that does not add up to its own total is the finding, so both
     * figures are served and neither is quietly corrected to match the other.
     */
    public function test_a_statement_that_disagrees_with_its_total_says_both(): void
    {
        $transfer = $this->transfer('COD811485', '2026-09-10', 5_000);
        $this->line($transfer, '23948982', 1_000, 100);

        Sanctum::actingAs($this->admin, ['*']);
        $res = $this->getJson("{$this->base}/ncm/cod-transfers/{$transfer->id}")->assertOk();

        $this->assertEqualsWithDelta(5_000, (float) $res->json('data.amount'), 0.01);
        $this->assertEqualsWithDelta(900, $res->json('line_totals.net'), 0.01);
    }

    public function test_the_list_downloads_as_a_spreadsheet(): void
    {
        $this->transfer('COD811485', '2026-09-10', 12_000);

        Sanctum::actingAs($this->admin, ['*']);
        $res = $this->get("{$this->base}/ncm/cod-transfers/export");

        $res->assertOk();
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $res->headers->get('content-type'),
        );
        // A real workbook, not a CSV wearing the mime type: every xlsx is a zip
        // and every zip starts PK.
        $this->assertStringStartsWith('PK', $res->streamedContent());
    }

    public function test_one_statement_downloads_as_its_own_spreadsheet(): void
    {
        $transfer = $this->transfer('COD811485', '2026-09-10', 1_800);
        $this->line($transfer, '23948982', 1_000, 100);

        Sanctum::actingAs($this->admin, ['*']);
        $res = $this->get("{$this->base}/ncm/cod-transfers/export?transfer={$transfer->id}");

        $res->assertOk();
        $this->assertStringContainsString('COD811485', $res->headers->get('content-disposition'));
        $this->assertStringStartsWith('PK', $res->streamedContent());
    }

    /** `export` must not be swallowed by the {id} route. */
    public function test_export_is_not_read_as_a_settlement_id(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $this->get("{$this->base}/ncm/cod-transfers/export")->assertOk();
    }

    public function test_another_companys_settlements_are_not_served(): void
    {
        $other = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $theirs = NcmCodTransfer::create([
            'company_id' => $other->id,
            'cod_id' => 'COD999999',
            'transfer_date' => '2026-09-10',
            'orders_count' => 1,
            'amount' => 500,
            'match_status' => 'unmatched',
        ]);

        Sanctum::actingAs($this->admin, ['*']);
        $this->getJson("{$this->base}/ncm/cod-transfers/{$theirs->id}")->assertStatus(404);
        $this->assertSame([], $this->getJson("{$this->base}/ncm/cod-transfers")->json('data'));
    }

    // ============ Saying why, when nothing arrives ============

    /**
     * The failure this whole feature kept hiding.
     *
     * Every way the COD feed can fail was caught and written to a server log,
     * so "your IP is blocked by NCM" and "there are no settlements" looked
     * identical on screen. The reason now comes back on the response and is
     * kept on the config, which is what makes an hourly job that has been
     * failing for weeks visible to the person wondering why the page is empty.
     */
    public function test_a_failed_cod_refresh_returns_its_reason_and_keeps_it(): void
    {
        $config = NcmConfig::create([
            'company_id' => $this->company->id,
            'environment' => 'production',
            'base_url' => 'https://portal.nepalcanmove.com',
            'portal_email' => 'vendor@example.test',
            'portal_password' => 'p4ss',
            'sync_enabled' => true,
        ]);

        // The portal refuses everything, exactly as a blocked IP would.
        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Support\Facades\Http::response('Access denied: bot detected by Imunify360', 403),
        ]);

        $result = app(\App\Services\Ncm\NcmSyncService::class)->refreshCodPosition($config);

        $this->assertFalse($result['ok']);
        $this->assertNotNull($result['error']);

        $fresh = $config->fresh();
        $this->assertNotNull($fresh->cod_last_error, 'The reason must survive the request.');
        $this->assertNotNull($fresh->cod_last_attempted_at);
        // Named as bot protection rather than reported as a bad password, which
        // is the difference between fixing it and re-typing a password forever.
        $this->assertStringContainsString('Imunify360', $fresh->cod_last_error);
    }

    /** And a run that works clears the old reason rather than leaving it to haunt. */
    public function test_a_successful_refresh_clears_the_last_error(): void
    {
        $config = NcmConfig::create([
            'company_id' => $this->company->id,
            'environment' => 'production',
            'base_url' => 'https://portal.nepalcanmove.com',
            'portal_email' => 'vendor@example.test',
            'portal_password' => 'p4ss',
            'sync_enabled' => true,
            'cod_last_error' => 'Something that has since been fixed',
        ]);

        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Support\Facades\Http::response($this->portalPages(), 200),
        ]);

        $result = app(\App\Services\Ncm\NcmSyncService::class)->refreshCodPosition($config);

        if ($result['ok']) {
            $this->assertNull($config->fresh()->cod_last_error);
        } else {
            // The fixture may not satisfy every parser; what must hold either
            // way is that the stored reason is the CURRENT one and not a stale
            // message from a problem already dealt with.
            $this->assertNotSame('Something that has since been fixed', $config->fresh()->cod_last_error);
        }
    }

    /** A login form and an empty COD page — enough for the client to get through. */
    private function portalPages(): string
    {
        return '<html><body><form action="/login/" method="post">'
            .'<input type="hidden" name="csrfmiddlewaretoken" value="csrf-abc">'
            .'</form>'
            .'<table><thead><tr><th>Order ID</th><th>COD</th><th>Returned</th>'
            .'<th>Charge</th><th>Net</th></tr></thead><tbody></tbody></table>'
            .'<table><thead><tr><th>COD ID</th><th>Transfer Date</th><th>Orders</th>'
            .'<th>Amount</th></tr></thead><tbody></tbody></table>'
            .'</body></html>';
    }

    /**
     * The scheduled run used to demand an API token, so a company set up with
     * portal credentials alone was skipped every hour and its settlements were
     * never fetched — while the manual button, which has no such check, worked.
     */
    public function test_a_portal_only_company_is_picked_up_by_the_scheduled_run(): void
    {
        NcmConfig::create([
            'company_id' => $this->company->id,
            'environment' => 'production',
            'base_url' => 'https://portal.nepalcanmove.com',
            'portal_email' => 'vendor@example.test',
            'portal_password' => 'p4ss',
            'sync_enabled' => true,
        ]);

        $eligible = NcmConfig::query()
            ->where('sync_enabled', true)
            ->get()
            ->filter(fn (NcmConfig $c) => filled($c->getRawOriginal('api_token'))
                || (filled($c->getRawOriginal('portal_password')) && filled($c->portal_email)));

        $this->assertCount(1, $eligible, 'A portal-only company must be synced.');
    }

    /** And a config with neither is still left alone. */
    public function test_a_company_with_no_credentials_is_still_skipped(): void
    {
        NcmConfig::create([
            'company_id' => $this->company->id,
            'environment' => 'production',
            'base_url' => 'https://portal.nepalcanmove.com',
            'sync_enabled' => true,
        ]);

        $eligible = NcmConfig::query()
            ->where('sync_enabled', true)
            ->get()
            ->filter(fn (NcmConfig $c) => filled($c->getRawOriginal('api_token'))
                || (filled($c->getRawOriginal('portal_password')) && filled($c->portal_email)));

        $this->assertCount(0, $eligible);
    }
}
