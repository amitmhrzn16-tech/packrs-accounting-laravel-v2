<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\IntegrationConnection;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorShopWebhookDelivery;
use App\Services\Vendors\VendorShopWebhookNotifier;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The outbound half: telling a vendor's shop that its money moved.
 *
 * The assertions that matter are the ones about the shop's own matcher — it
 * maps our event name onto a journal, and words it doesn't recognise are stored
 * and never posted. A link that looks alive and books nothing is the failure
 * this whole file exists to catch.
 */
class VendorShopWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Company $courier;

    private Vendor $abc;

    private IntegrationConnection $connection;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'hooks@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->courier = Company::create([
            'name' => 'Kumari Express', 'profile' => 'logistics',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $this->courier->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );

        $this->abc = Vendor::create([
            'company_id' => $this->courier->id, 'name' => 'ABC Company',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $this->connection = IntegrationConnection::create([
            'company_id' => $this->courier->id,
            'vendor_id' => $this->abc->id,
            'name' => 'ABC shop link',
            'target_url' => 'https://abc.example/api',
            'signing_secret' => 'shared-secret',
            'webhook_enabled' => true,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
    }

    private function package(array $overrides = []): DmsPackage
    {
        return DmsPackage::create(array_merge([
            'company_id' => $this->courier->id,
            'package_number' => 'PKG-1',
            'order_ref' => 'ORD-1001',
            'vendor_name' => 'ABC Company',
            'customer_name' => 'Sita Rai',
            'cod_amount' => 2900,
            'delivery_charge' => 120,
            'status' => 'Ready to Dispatch',
        ], $overrides));
    }

    private function cashout(array $overrides = []): CodCashout
    {
        return CodCashout::create(array_merge([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => '2026-08-14',
            'collection_amount' => 12200,
            'commission' => 610,
            'total_cod_payment' => 11590,
            'payment_method' => 'bank',
            'reference_no' => 'KUM-2026-08-14-abc',
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ], $overrides));
    }

    // ── Queueing ────────────────────────────────────────────────────────────

    public function test_a_dispatched_parcel_queues_a_handover(): void
    {
        $this->package();

        $delivery = VendorShopWebhookDelivery::sole();

        $this->assertSame('handover', $delivery->event);
        $this->assertSame($this->abc->id, $delivery->vendor_id);
        $this->assertSame('PKG-1', $delivery->payload['package_number']);
        $this->assertSame('ORD-1001', $delivery->payload['ref_id']);
    }

    public function test_delivery_queues_a_second_event_rather_than_replacing_the_first(): void
    {
        $package = $this->package();
        $package->update(['status' => 'Delivered', 'delivery_date' => '2026-08-14']);

        $this->assertSame(
            ['handover', 'delivered'],
            VendorShopWebhookDelivery::orderBy('created_at')->pluck('event')->all(),
        );
    }

    public function test_resaving_an_unchanged_parcel_queues_nothing(): void
    {
        $package = $this->package();
        // What a re-sync of yesterday's page does: same row, same status.
        $package->update(['customer_name' => 'Sita Rai']);
        $package->update(['status' => 'Ready to Dispatch']);

        $this->assertSame(1, VendorShopWebhookDelivery::count());
    }

    public function test_a_return_is_not_read_as_a_delivery(): void
    {
        // The courier's own wording carries both words. Read as a delivery, the
        // shop would relieve a receivable for goods sitting in its warehouse.
        $this->package(['status' => 'Returned - delivered back to vendor']);

        $this->assertSame('returned', VendorShopWebhookDelivery::sole()->event);
    }

    public function test_a_completed_cashout_queues_a_settlement_carrying_the_statement(): void
    {
        $this->cashout();

        $delivery = VendorShopWebhookDelivery::where('event', 'settled')->sole();

        $this->assertSame('KUM-2026-08-14-abc', $delivery->payload['reference']);
        // assertEquals, not assertSame: the payload round-trips through JSON,
        // where a whole-number amount comes back an int. The shop casts to
        // float on read, so the type is not part of the contract.
        $this->assertEquals(12200, $delivery->payload['gross_amount']);
        $this->assertEquals(11590, $delivery->payload['net_amount']);
        // The shop falls back to this body when fetching the statement fails,
        // so it has to be the statement.
        $this->assertArrayHasKey('items', $delivery->payload);
    }

    /**
     * Their importer computes `gross - fees - adjustment - net` and refuses to
     * post anything outside a 0.05 tolerance. Counting the declared adjustment
     * inside `total_charge` as well as reporting it separately makes that sum
     * come to exactly minus the adjustment, so every settlement carrying one
     * lands as flagged-and-unposted — a link that looks healthy and pays nobody.
     */
    public function test_a_settlement_with_an_adjustment_balances_under_their_variance_check(): void
    {
        $this->cashout([
            'collection_amount' => 10000,
            'commission' => 500,
            'additional_charges' => 200,
            'total_cod_payment' => 9300,
        ]);

        $p = VendorShopWebhookDelivery::where('event', 'settled')->sole()->payload;

        $this->assertEqualsWithDelta(
            0,
            $p['gross_amount'] - $p['total_charge'] - $p['adjustment'] - $p['net_amount'],
            0.05,
        );
        // Disjoint, not nested: the adjustment is named on its own and the
        // charge total is everything else.
        $this->assertEquals(500, $p['total_charge']);
        $this->assertEquals(200, $p['adjustment']);
    }

    public function test_a_draft_cashout_announces_nothing(): void
    {
        $this->cashout(['status' => 'pending']);

        $this->assertSame(0, VendorShopWebhookDelivery::where('event', 'settled')->count());
    }

    public function test_a_cashout_that_loses_its_completed_status_withdraws_an_unsent_notification(): void
    {
        $cashout = $this->cashout();
        $this->assertSame(1, VendorShopWebhookDelivery::where('event', 'settled')->count());

        $cashout->update(['status' => 'cancelled']);

        $this->assertSame(0, VendorShopWebhookDelivery::where('event', 'settled')->count());
    }

    public function test_nothing_is_queued_for_a_vendor_with_no_webhook_connection(): void
    {
        $this->connection->update(['webhook_enabled' => false]);

        $this->package();

        $this->assertSame(0, VendorShopWebhookDelivery::count());
    }

    public function test_a_connection_can_narrow_itself_to_settlements(): void
    {
        $this->connection->update(['webhook_events' => ['settled']]);

        $this->package();
        $this->cashout();

        $this->assertSame(['settled'], VendorShopWebhookDelivery::pluck('event')->all());
    }

    // ── Delivery ────────────────────────────────────────────────────────────

    public function test_it_posts_a_signed_body_the_shops_matcher_can_read(): void
    {
        Http::fake(['abc.example/*' => Http::response(['status' => true], 200)]);

        $this->package(['status' => 'Delivered', 'delivery_date' => '2026-08-14']);
        $delivery = VendorShopWebhookDelivery::sole();

        $this->assertTrue(app(VendorShopWebhookNotifier::class)->deliver($delivery->fresh()));

        Http::assertSent(function (ClientRequest $request) use ($delivery) {
            $raw = $request->body();
            $body = json_decode($raw, true);

            // Derived from target_url — the shop's path is fixed.
            $this->assertSame('https://abc.example/api/webhooks/packrs', $request->url());

            // Their verifier: HMAC-SHA256 of the RAW body, hex.
            $this->assertSame(
                hash_hmac('sha256', $raw, 'shared-secret'),
                $request->header('X-Packrs-Signature')[0],
            );
            $this->assertNotEmpty($request->header('X-Packrs-Timestamp')[0]);

            // The outbox row is the idempotency key, so a retry is the same
            // event to them rather than a second one.
            $this->assertSame($delivery->id, $body['event_id']);
            // Signed, unlike the header — the replay window can be made real
            // without a protocol change.
            $this->assertArrayHasKey('sent_at', $body);

            return true;
        });

        $delivery->refresh();
        $this->assertSame('sent', $delivery->status);
        $this->assertNotNull($delivery->delivered_at);
        $this->assertNotNull($this->connection->fresh()->last_webhook_at);
    }

    /**
     * The one that would silently do nothing. Their matcher takes the first of
     * the five it can match on the event name OR the status, by exact match or
     * substring, against a vocabulary that contains neither "handover" nor
     * "settled".
     */
    public function test_every_event_maps_to_a_word_the_shop_recognises(): void
    {
        $vocabulary = [
            'handover' => ['created', 'package_created', 'picked_up', 'pickup', 'in_transit', 'on the way', 'on_the_way'],
            'delivered' => ['delivered', 'online pay', 'online pay (vendor)', 'completed', 'cod_collected'],
            'returned' => ['returned', 'rto', 'return_to_vendor', 'returned_to_vendor'],
            'cancelled' => ['cancelled', 'canceled', 'rejected', 'void'],
            'settled' => ['remitted', 'settlement', 'payment_settled', 'remittance.settled'],
        ];

        // Their PackrsPayload::action(), transcribed.
        $resolve = function (array $body) use ($vocabulary): ?string {
            $candidates = array_filter([
                mb_strtolower((string) ($body['event'] ?? '')),
                mb_strtolower((string) ($body['status'] ?? '')),
            ]);

            foreach ($vocabulary as $action => $words) {
                foreach ($candidates as $candidate) {
                    foreach ($words as $word) {
                        if ($candidate === $word || str_contains($candidate, $word)) {
                            return $action;
                        }
                    }
                }
            }

            return null;
        };

        $this->package(['package_number' => 'PKG-H', 'status' => 'Ready to Dispatch']);
        $this->package(['package_number' => 'PKG-D', 'status' => 'Delivered', 'delivery_date' => '2026-08-14']);
        $this->package(['package_number' => 'PKG-R', 'status' => 'Return to Vendor']);
        $this->package(['package_number' => 'PKG-C', 'status' => 'Cancelled by vendor - returned']);
        $this->cashout();

        $queued = VendorShopWebhookDelivery::pluck('event')->all();
        sort($queued);
        $this->assertSame(['cancelled', 'delivered', 'handover', 'returned', 'settled'], $queued);

        foreach (VendorShopWebhookDelivery::all() as $delivery) {
            $this->assertSame(
                $delivery->event,
                $resolve($delivery->payload),
                "The shop would map our `{$delivery->event}` onto something else.",
            );
        }
    }

    public function test_a_failed_post_is_kept_and_backed_off_rather_than_lost(): void
    {
        Http::fake(['abc.example/*' => Http::response('gateway timeout', 504)]);

        $this->package();
        $delivery = VendorShopWebhookDelivery::sole();

        $this->assertFalse(app(VendorShopWebhookNotifier::class)->deliver($delivery));

        $delivery->refresh();
        $this->assertSame('failed', $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(504, $delivery->http_status);
        $this->assertTrue($delivery->next_attempt_at->isFuture());
        // Still due later, never dropped — a shop being down must not cost it
        // the notification.
        $this->assertSame(1, VendorShopWebhookDelivery::count());
    }

    public function test_attempts_run_out_and_the_row_is_marked_for_a_human(): void
    {
        Http::fake(['abc.example/*' => Http::response('nope', 500)]);

        $this->package();
        $delivery = VendorShopWebhookDelivery::sole();
        $notifier = app(VendorShopWebhookNotifier::class);

        for ($i = 0; $i < VendorShopWebhookDelivery::MAX_ATTEMPTS; $i++) {
            $notifier->deliver($delivery->fresh());
        }

        $this->assertSame('dead', $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->next_attempt_at);
    }

    public function test_an_unsigned_connection_is_refused_before_anything_leaves(): void
    {
        Http::fake();
        $this->connection->update(['signing_secret' => null]);

        $this->package();
        app(VendorShopWebhookNotifier::class)->deliver(VendorShopWebhookDelivery::sole());

        // Their receiver rejects unsigned calls, so sending would only fill
        // both logs with a 401.
        Http::assertNothingSent();
        $this->assertStringContainsString('signing secret', VendorShopWebhookDelivery::sole()->last_error);
    }

    public function test_the_drain_command_sends_what_is_due(): void
    {
        Http::fake(['abc.example/*' => Http::response(['status' => true], 200)]);

        $this->package(['package_number' => 'PKG-A']);
        $this->package(['package_number' => 'PKG-B']);

        $this->artisan('vendor-shop:deliver-webhooks')
            ->expectsOutputToContain('Sent 2/2')
            ->assertSuccessful();

        $this->assertSame(2, VendorShopWebhookDelivery::where('status', 'sent')->count());
    }

    public function test_pairing_hands_over_the_webhook_secret_and_registers_the_receiver(): void
    {
        $this->connection->update(['signing_secret' => null]);
        $token = $this->connection->issueSetupToken();

        $response = $this->postJson("/api/vendor-shop/claim/{$token}", [
            'webhook_url' => 'https://abc.example/api/webhooks/packrs',
        ])->assertOk();

        $secret = $response->json('data.packrs_webhook_secret');

        $this->assertNotEmpty($secret);
        $this->assertSame('hmac', $response->json('data.webhook_mode'));
        $this->assertSame('X-Packrs-Signature', $response->json('data.webhook_header'));
        $this->assertSame('X-Packrs-Timestamp', $response->json('data.webhook_ts_header'));

        $connection = $this->connection->fresh();
        $this->assertSame('https://abc.example/api/webhooks/packrs', $connection->webhook_url);
        // The one time it is ever handed out.
        $this->assertSame($secret, $connection->signing_secret);
    }
}
