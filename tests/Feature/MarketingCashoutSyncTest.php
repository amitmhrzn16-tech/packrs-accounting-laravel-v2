<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Locks in the outbound mirror of approved COD cashouts to the marketing
 * system: approve → MarketingCashoutSync push, with vendor enrichment,
 * status mapping, 2xx-only stamping, and the safety-net sweep command.
 */
class MarketingCashoutSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SYNC_URL = 'https://marketing.test/api/webhooks/packrs-cod-cashouts';
    private const SECRET = 'shared-secret';

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        config([
            'services.marketing.sync_url' => self::SYNC_URL,
            'services.marketing.sync_secret' => self::SECRET,
        ]);

        $this->user = User::create([
            'name' => 'Cashout Approver',
            'email' => 'approver@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs COD Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company,
            'logistics',
            ['banking', 'cod_cashout'],
            $this->user,
        );
        $this->user->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        PaymentMethod::create([
            'company_id' => $this->company->id,
            'key' => 'laxmi_sunrise_bank',
            'label' => 'Laxmi Sunrise Bank',
            'opening_balance' => 50_000,
            'is_active' => true,
        ]);

        // Vendor directory entry the sync enriches phone/email/type from —
        // CodCashout itself only stores vendor_name.
        Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Acme Vendor',
            'phone' => '9811111111',
            'email' => 'ops@acme.test',
            'vendor_type' => 'merchant',
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);
    }

    /** Create a cashout via the API and return the persisted model. */
    private function createCashout(array $overrides = []): CodCashout
    {
        $payload = array_merge([
            'vendor_name' => 'Acme Vendor',
            'date' => '2026-05-01',
            'collection_amount' => 10_000,
            'cashout_amount' => 9_300,
            'commission' => 500,
            'inside_valley_charges' => 100,
            'outside_valley_charges' => 50,
            'banking_charges' => 25,
            'cancellation_charges' => 0,
            'additional_charges' => 25,
            'payment_method' => 'laxmi_sunrise_bank',
            'reference_no' => 'COD-' . uniqid(),
        ], $overrides);

        $this->postJson("/api/companies/{$this->company->id}/cod-cashouts", $payload)
            ->assertCreated();

        return CodCashout::where('company_id', $this->company->id)
            ->where('reference_no', $payload['reference_no'])
            ->firstOrFail();
    }

    private function approve(CodCashout $c)
    {
        return $this->postJson("/api/companies/{$this->company->id}/cod-cashouts/{$c->id}/approve");
    }

    public function test_approving_a_cashout_pushes_it_to_marketing(): void
    {
        $this->actingAs($this->user);
        Http::fake([self::SYNC_URL => Http::response(['ok' => true], 200)]);

        $cashout = $this->createCashout(); // pending
        $this->approve($cashout)->assertOk();

        Http::assertSent(function (ClientRequest $r) use ($cashout) {
            $row = $r->data()['cod_cashouts'][0] ?? [];

            return $r->url() === self::SYNC_URL
                && $r->hasHeader('Authorization', 'Bearer ' . self::SECRET)
                && ($r->data()['source'] ?? null) === 'packrs-accounting'
                && $row['id'] === $cashout->id
                && $row['status'] === 'completed'
                && $row['vendor_phone'] === '9811111111'      // enriched from Vendor
                && $row['vendor_email'] === 'ops@acme.test'
                && abs(($row['total_charges'] ?? 0) - 700) < 0.01; // 500+100+50+25+0+25
        });

        $this->assertNotNull($cashout->fresh()->marketing_synced_at);
    }

    public function test_failed_push_does_not_block_approval_and_leaves_row_unsynced(): void
    {
        $this->actingAs($this->user);
        Http::fake([self::SYNC_URL => Http::response('upstream down', 500)]);

        $cashout = $this->createCashout();
        // Approval itself must still succeed even though the mirror failed.
        $this->approve($cashout)->assertOk();

        $cashout->refresh();
        $this->assertSame('completed', $cashout->status);
        $this->assertNull($cashout->marketing_synced_at);
    }

    public function test_push_is_a_noop_when_marketing_is_unconfigured(): void
    {
        config(['services.marketing.sync_url' => null, 'services.marketing.sync_secret' => null]);
        $this->actingAs($this->user);
        Http::fake();

        $cashout = $this->createCashout();
        $this->approve($cashout)->assertOk();

        Http::assertNothingSent();
        $this->assertNull($cashout->fresh()->marketing_synced_at);
    }

    public function test_sweep_command_resends_cashouts_the_live_push_missed(): void
    {
        $this->actingAs($this->user);
        Http::fake([self::SYNC_URL => Http::response(['ok' => true], 200)]);

        // A completed cashout that was never mirrored (e.g. the approve-time
        // push failed while marketing was down). Created directly as completed
        // — store() does not push, so marketing_synced_at stays null.
        $cashout = $this->createCashout(['status' => 'completed']);
        $this->assertNull($cashout->marketing_synced_at);

        $this->artisan('cod-cashouts:sync-marketing')->assertExitCode(0);

        Http::assertSent(fn (ClientRequest $r) => ($r->data()['cod_cashouts'][0]['id'] ?? null) === $cashout->id);
        $this->assertNotNull($cashout->fresh()->marketing_synced_at);
    }

    public function test_rejecting_a_previously_synced_cashout_pushes_the_cancellation(): void
    {
        $this->actingAs($this->user);
        Http::fake([self::SYNC_URL => Http::response(['ok' => true], 200)]);

        $cashout = $this->createCashout();
        $this->approve($cashout)->assertOk();            // first push: completed
        $this->assertNotNull($cashout->fresh()->marketing_synced_at);

        $this->postJson("/api/companies/{$this->company->id}/cod-cashouts/{$cashout->id}/reject", [
            'reason' => 'duplicate',
        ])->assertOk();

        // Second push carries the cancellation so marketing doesn't stay 'completed'.
        Http::assertSent(fn (ClientRequest $r) => ($r->data()['cod_cashouts'][0]['id'] ?? null) === $cashout->id
            && ($r->data()['cod_cashouts'][0]['status'] ?? null) === 'cancelled');
    }
}
