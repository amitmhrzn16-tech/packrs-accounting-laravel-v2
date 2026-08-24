<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\NcmConfig;
use App\Models\NcmOrder;
use App\Models\User;
use App\Services\Ncm\NcmClient;
use App\Services\Ncm\NcmOrderRecord;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The NCM callback endpoint. It is public — NCM has no session and sends no
 * signature — so the secret in the path is the only credential, and these
 * cover both that it works and that it can't be bypassed.
 */
class NcmWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private NcmConfig $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'ncm-hook@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'NCM Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $admin->id,
        ]);
        $this->config = NcmConfig::create([
            'company_id' => $this->company->id,
            'environment' => 'demo',
            'base_url' => 'https://demo.nepalcanmove.com',
            'api_token' => 'tok',
            'sync_enabled' => true,
        ]);
    }

    private function url(?string $secret = null): string
    {
        return '/api/ncm/webhook/'.($secret ?? $this->config->webhook_secret);
    }

    private function fakeClient(?NcmOrderRecord $record): void
    {
        $this->app->instance(NcmClient::class, new class($record) implements NcmClient
        {
            public function __construct(private ?NcmOrderRecord $record) {}

            public function fetchOrder(NcmConfig $config, string $orderId): ?NcmOrderRecord
            {
                return $this->record;
            }

            public function fetchOrders(NcmConfig $config, string $from, string $to): array
            {
                return [];
            }

            public function testConnection(NcmConfig $config): array
            {
                return ['ok' => true, 'status' => 200, 'message' => '', 'sample' => null];
            }
        });
    }

    private function order(array $overrides = []): NcmOrder
    {
        return NcmOrder::create(array_merge([
            'company_id' => $this->company->id,
            'ncm_order_id' => 'NCM-1',
            'cod_amount' => 1000,
            'delivery_charge' => 100,
            'other_charges' => 0,
            'payable_amount' => 900,
            'ncm_status' => 'Pickup Complete',
            'payment_bucket' => NcmOrder::BUCKET_IN_TRANSIT,
            'match_status' => 'unmatched',
        ], $overrides));
    }

    public function test_a_secret_is_generated_and_the_url_is_exposed(): void
    {
        $this->assertNotEmpty($this->config->webhook_secret);
        $this->assertStringContainsString(
            $this->config->webhook_secret,
            (string) $this->config->webhookUrl(),
        );
    }

    public function test_status_update_moves_the_order_into_a_bucket(): void
    {
        $order = $this->order();

        $this->postJson($this->url(), [
            'order_id' => 'NCM-1',
            'status' => 'Delivered',
            'timestamp' => '2026-07-28 10:00:00',
        ])->assertOk()->assertJsonPath('ok', true);

        $order->refresh();
        $this->assertSame('Delivered', $order->ncm_status);
        $this->assertSame(NcmOrder::BUCKET_COD_PENDING, $order->payment_bucket);
        $this->assertNotNull($order->delivered_at);
    }

    public function test_released_status_stamps_released_at(): void
    {
        $order = $this->order();

        $this->postJson($this->url(), ['order_id' => 'NCM-1', 'status' => 'COD Released'])
            ->assertOk();

        $order->refresh();
        $this->assertSame(NcmOrder::BUCKET_RELEASED, $order->payment_bucket);
        $this->assertNotNull($order->released_at);
    }

    /**
     * A later callback must not rewrite the day money was released — that date
     * is what the COD-cashout reconciliation matches on. (The column is cast to
     * a date, so the comparison is by day.)
     */
    public function test_existing_released_at_is_not_overwritten(): void
    {
        $order = $this->order([
            'payment_bucket' => NcmOrder::BUCKET_RELEASED,
            'released_at' => '2026-07-01',
        ]);

        $this->postJson($this->url(), ['order_id' => 'NCM-1', 'status' => 'COD Released'])
            ->assertOk();

        $this->assertSame('2026-07-01', $order->refresh()->released_at->toDateString());
    }

    public function test_a_wrong_secret_is_rejected(): void
    {
        $this->order();

        $this->postJson($this->url(str_repeat('x', 48)), ['order_id' => 'NCM-1', 'status' => 'Delivered'])
            ->assertStatus(401);

        $this->assertSame('Pickup Complete', NcmOrder::first()->ncm_status);
    }

    /** A short path segment can't be a secret; refuse before touching the db. */
    public function test_a_trivial_secret_is_rejected(): void
    {
        $this->postJson($this->url('abc'), ['order_id' => 'NCM-1', 'status' => 'Delivered'])
            ->assertStatus(401);
    }

    /** One company's secret must not reach another company's orders. */
    public function test_a_secret_only_touches_its_own_company(): void
    {
        $other = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => User::first()->id,
        ]);
        $otherConfig = NcmConfig::create([
            'company_id' => $other->id, 'environment' => 'demo',
            'base_url' => 'https://demo.nepalcanmove.com', 'api_token' => 't', 'sync_enabled' => true,
        ]);
        $mine = $this->order();

        // Same order id, but delivered with the other company's secret.
        $this->postJson('/api/ncm/webhook/'.$otherConfig->webhook_secret, [
            'order_id' => 'NCM-1', 'status' => 'Delivered',
        ])->assertOk();

        $this->assertSame('Pickup Complete', $mine->refresh()->ncm_status);
    }

    /** NCM pings the URL while registering it. */
    public function test_test_ping_is_acknowledged(): void
    {
        $this->postJson($this->url(), ['test' => true])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    /**
     * NCM has no list endpoint, so the callback IS the intake — an unknown
     * order has to be created here or it never exists at all. The by-id lookup
     * fills in the money a status callback doesn't carry.
     */
    public function test_unknown_order_is_created_and_enriched(): void
    {
        $this->fakeClient(new NcmOrderRecord(
            orderId: 'NCM-NEW',
            customerName: 'Sita',
            codAmount: 2000.0,
            deliveryCharge: 150.0,
            status: 'Pickup Complete',
        ));

        $this->postJson($this->url(), ['order_id' => 'NCM-NEW', 'status' => 'Delivered'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $order = NcmOrder::where('ncm_order_id', 'NCM-NEW')->firstOrFail();
        $this->assertSame($this->company->id, $order->company_id);
        $this->assertSame('Sita', $order->customer_name);
        $this->assertSame('2000.00', $order->cod_amount);
        // Payable is COD net of charges.
        $this->assertSame('1850.00', $order->payable_amount);
        // The callback's status wins over the lookup's — it's the newer fact.
        $this->assertSame('Delivered', $order->ncm_status);
        $this->assertSame(NcmOrder::BUCKET_COD_PENDING, $order->payment_bucket);
    }

    /** If NCM can't be reached, keep the order rather than losing the event. */
    public function test_unknown_order_is_still_recorded_when_enrichment_fails(): void
    {
        $this->app->instance(NcmClient::class, new class implements NcmClient
        {
            public function fetchOrder(NcmConfig $config, string $orderId): ?NcmOrderRecord
            {
                throw new \RuntimeException('NCM unreachable');
            }

            public function fetchOrders(NcmConfig $config, string $from, string $to): array
            {
                return [];
            }

            public function test_connection(NcmConfig $config): array
            {
                return ['ok' => true, 'status' => 200, 'message' => '', 'sample' => null];
            }
        });

        $this->postJson($this->url(), ['order_id' => 'NCM-STUB', 'status' => 'Delivered'])
            ->assertOk();

        $order = NcmOrder::where('ncm_order_id', 'NCM-STUB')->firstOrFail();
        $this->assertSame('Delivered', $order->ncm_status);
        $this->assertSame('0.00', $order->cod_amount);
    }

    public function test_a_malformed_payload_is_refused(): void
    {
        $this->postJson($this->url(), ['status' => 'Delivered'])->assertStatus(422);
        $this->postJson($this->url(), ['order_id' => 'NCM-1'])->assertStatus(422);
    }

    public function test_receipt_is_timestamped_on_the_config(): void
    {
        $this->order();
        $this->assertNull($this->config->webhook_last_received_at);

        $this->postJson($this->url(), ['order_id' => 'NCM-1', 'status' => 'Delivered'])->assertOk();

        $this->assertNotNull($this->config->refresh()->webhook_last_received_at);
    }

    /** The endpoint must not require a session — NCM has none. */
    public function test_no_authentication_is_required(): void
    {
        $this->order();

        $this->postJson($this->url(), ['order_id' => 'NCM-1', 'status' => 'Delivered'])
            ->assertOk();
    }

    /** Alternate field spellings NCM might use. */
    public function test_alternate_payload_keys_are_accepted(): void
    {
        $order = $this->order();

        $this->postJson($this->url(), ['orderid' => 'NCM-1', 'order_status' => 'Delivered'])
            ->assertOk();

        $this->assertSame('Delivered', $order->refresh()->ncm_status);
    }
}
