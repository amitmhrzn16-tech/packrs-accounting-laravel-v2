<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\NcmConfig;
use App\Models\NcmOrder;
use App\Models\User;
use App\Services\Ncm\NcmClient;
use App\Services\Ncm\NcmOrderRecord;
use App\Services\Ncm\NcmSyncService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class NcmSyncTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $admin;
    private NcmConfig $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'ncm-admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'NCM Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
        $this->config = NcmConfig::create([
            'company_id' => $this->company->id,
            'environment' => 'demo',
            'base_url' => 'https://demo.nepalcanmove.com',
            'api_token' => 'test-token',
            'sync_enabled' => true,
        ]);
    }

    /** Bind a fake NCM client returning the given records. */
    private function fakeNcm(array $records): void
    {
        $this->app->instance(NcmClient::class, new class($records) implements NcmClient {
            public function __construct(private array $records) {}

            public function fetchOrder(NcmConfig $config, string $orderId): ?\App\Services\Ncm\NcmOrderRecord
            {
                return null;
            }

            public function fetchOrders(NcmConfig $config, string $from, string $to): array
            {
                return $this->records;
            }

            public function testConnection(NcmConfig $config): array
            {
                return ['ok' => true, 'status' => 200, 'message' => 'ok', 'sample' => []];
            }
        });
    }

    private function order(array $overrides = []): NcmOrderRecord
    {
        return new NcmOrderRecord(...array_merge([
            'orderId' => 'NCM-1',
            'customerName' => 'Sita',
            'codAmount' => 1000.0,
            'deliveryCharge' => 100.0,
            'status' => 'Delivered',
            'orderDate' => '2026-07-01',
        ], $overrides));
    }

    private function sync(): \App\Models\NcmSyncLog
    {
        return app(NcmSyncService::class)->sync($this->config, '2026-07-01', '2026-07-31');
    }

    /**
     * "Sent to Vendor" is a return-to-vendor outcome — the parcel came back, so
     * its COD is never collected. It matched no bucket and sat in `unknown`,
     * silently excluded from every total.
     */
    public function test_sent_to_vendor_is_classified_as_cancelled(): void
    {
        $this->assertSame(
            \App\Models\NcmOrder::BUCKET_CANCELLED,
            app(NcmSyncService::class)->classify('Sent to Vendor', $this->config->statusMap()),
        );
    }

    /**
     * The headline number has to admit what it is. Scraped orders never carry a
     * settlement status, so with no release ever recorded "pending release" is
     * really "everything ever delivered" and overstates the truth by whatever
     * NCM has already paid out.
     */
    public function test_summary_flags_that_no_release_feed_is_active(): void
    {
        \App\Models\NcmOrder::create([
            'company_id' => $this->company->id, 'ncm_order_id' => 'D1',
            'cod_amount' => 1000, 'delivery_charge' => 0, 'other_charges' => 0,
            'payable_amount' => 1000, 'ncm_status' => 'Delivered',
            'payment_bucket' => \App\Models\NcmOrder::BUCKET_COD_PENDING,
            'match_status' => 'unmatched', 'order_date' => '2026-07-01',
        ]);

        $summary = app(NcmSyncService::class)->summary($this->company->id);

        $this->assertFalse($summary['release_feed']['active']);
        $this->assertSame(0, $summary['release_feed']['released_orders']);
        $this->assertStringContainsString('overstates', $summary['release_feed']['warning']);
    }

    /** Once a release exists the warning goes away on its own. */
    public function test_summary_stops_warning_once_a_release_is_recorded(): void
    {
        \App\Models\NcmOrder::create([
            'company_id' => $this->company->id, 'ncm_order_id' => 'R1',
            'cod_amount' => 500, 'delivery_charge' => 0, 'other_charges' => 0,
            'payable_amount' => 500, 'ncm_status' => 'COD Released',
            'payment_bucket' => \App\Models\NcmOrder::BUCKET_RELEASED,
            'match_status' => 'unmatched', 'order_date' => '2026-07-01',
        ]);

        $summary = app(NcmSyncService::class)->summary($this->company->id);

        $this->assertTrue($summary['release_feed']['active']);
        $this->assertNull($summary['release_feed']['warning']);
    }

    private function pendingOrder(float $payable, string $id): void
    {
        \App\Models\NcmOrder::create([
            'company_id' => $this->company->id, 'ncm_order_id' => $id,
            'cod_amount' => $payable, 'delivery_charge' => 0, 'other_charges' => 0,
            'payable_amount' => $payable, 'ncm_status' => 'Delivered',
            'payment_bucket' => \App\Models\NcmOrder::BUCKET_COD_PENDING,
            'match_status' => 'unmatched', 'order_date' => '2026-07-01',
        ]);
    }

    /**
     * The scheduled command must do the same three things the manual button
     * does. It only pulled orders, so an enabled schedule would have left
     * "pending" as every order ever delivered and never recorded a release —
     * automating the least useful half.
     */
    public function test_scheduled_command_refreshes_the_cod_position_too(): void
    {
        config(['services.ncm.live_sync' => true]);

        $this->app->instance(NcmClient::class, new class extends \App\Services\Ncm\PortalNcmClient {
            public function __construct() {}

            public function fetchOrders(NcmConfig $config, string $from, string $to): array
            {
                return [];
            }

            public function fetchPendingCod(NcmConfig $config): array
            {
                return ['orders' => 578, 'cod' => 614135.0, 'returned' => 17927.0,
                        'charge' => 108470.25, 'net' => 487737.75];
            }

            public function fetchCodTransfers(NcmConfig $config, ?string $from = null, ?string $to = null): array
            {
                return [[
                    'cod_id' => 'COD811485', 'transfer_date' => '2026-07-26',
                    'orders_count' => 122, 'amount' => 78448.0,
                ]];
            }

            public function fetchTransferOrders(NcmConfig $config, string $codId): array
            {
                return [];
            }
        });

        $this->artisan('ncm:sync')->assertSuccessful();

        // NCM's own pending figure was stored, not the derived one.
        $fresh = $this->config->fresh();
        $this->assertSame('487737.75', $fresh->pending_cod_amount);
        $this->assertSame(578, $fresh->pending_cod_orders);
        $this->assertNotNull($fresh->pending_cod_fetched_at);

        // And the settlement was recorded.
        $this->assertDatabaseHas('ncm_cod_transfers', [
            'company_id' => $this->company->id,
            'cod_id' => 'COD811485',
        ]);
    }

    /**
     * The whole point of the settlement feed: a COD transfer's export lists the
     * orders it paid for, and those orders move out of pending into released
     * with the settlement date attached — which is what the COD-cashout
     * reconciliation matches on.
     */
    public function test_transfer_details_release_the_orders_they_paid_for(): void
    {
        $this->pendingOrder(1130, '23948982');
        $this->pendingOrder(5688, '23949203');
        $this->pendingOrder(999, 'UNRELATED');

        $transfer = \App\Models\NcmCodTransfer::create([
            'company_id' => $this->company->id,
            'cod_id' => 'COD811485',
            'transfer_date' => '2026-07-26',
            'orders_count' => 2,
            'amount' => 6818,
            'match_status' => 'unmatched',
        ]);

        $this->app->instance(NcmClient::class, new class extends \App\Services\Ncm\PortalNcmClient {
            public function __construct() {}

            public function fetchTransferOrders(NcmConfig $config, string $codId): array
            {
                return [
                    ['order_id' => '23948982', 'reference' => 'MEGYJUHU', 'cod' => 1300.0, 'charge' => 170.0, 'net' => 1130.0],
                    ['order_id' => '23949203', 'reference' => '3TVPIG8Q', 'cod' => 6000.0, 'charge' => 312.0, 'net' => 5688.0],
                    // Settled an order we never pulled — skipped, not an error.
                    ['order_id' => 'NOT-HELD', 'reference' => null, 'cod' => 10.0, 'charge' => 0.0, 'net' => 10.0],
                ];
            }
        });

        $counts = app(NcmSyncService::class)->syncTransferDetails($this->config);

        $this->assertSame(1, $counts['transfers']);
        $this->assertSame(2, $counts['orders_released']);
        $this->assertSame(0, $counts['failed']);

        $released = \App\Models\NcmOrder::where('ncm_order_id', '23948982')->firstOrFail();
        $this->assertSame(\App\Models\NcmOrder::BUCKET_RELEASED, $released->payment_bucket);
        $this->assertSame('2026-07-26', $released->released_at->toDateString());

        // Untouched, because that settlement didn't include it.
        $this->assertSame(
            \App\Models\NcmOrder::BUCKET_COD_PENDING,
            \App\Models\NcmOrder::where('ncm_order_id', 'UNRELATED')->firstOrFail()->payment_bucket,
        );

        $transfer->refresh();
        $this->assertNotNull($transfer->details_synced_at);
        $this->assertSame(2, $transfer->orders_matched);
    }

    /** Detailed settlements are not walked again on the next run. */
    public function test_already_detailed_transfers_are_skipped(): void
    {
        \App\Models\NcmCodTransfer::create([
            'company_id' => $this->company->id, 'cod_id' => 'COD1',
            'transfer_date' => '2026-07-26', 'orders_count' => 1, 'amount' => 100,
            'match_status' => 'unmatched', 'details_synced_at' => now(),
        ]);

        $this->app->instance(NcmClient::class, new class extends \App\Services\Ncm\PortalNcmClient {
            public function __construct() {}

            public function fetchTransferOrders(NcmConfig $config, string $codId): array
            {
                throw new \RuntimeException('should not be called');
            }
        });

        $this->assertSame(0, app(NcmSyncService::class)->syncTransferDetails($this->config)['transfers']);
    }

    /**
     * The guard that matters: with no release ever recorded, "pending" is every
     * order ever delivered and includes COD already paid out. A ticket raised on
     * that would ask for money already received, so the threshold must not
     * report `reached` no matter how large the total.
     */
    public function test_threshold_is_not_evaluated_while_no_release_has_been_seen(): void
    {
        $this->config->update(['cod_release_threshold' => 500000]);
        $this->pendingOrder(900000, 'P1'); // well past the threshold

        $status = app(NcmSyncService::class)->codReleaseStatus($this->config->fresh());

        $this->assertTrue($status['blocked']);
        $this->assertFalse($status['reached']);
        $this->assertSame(900000.0, $status['pending']);
        $this->assertStringContainsString('already paid out', $status['reason']);
    }

    /**
     * The threshold unblocks on NCM's own pending figure, not merely on a
     * release existing. That figure nets returns and charges and excludes what
     * has already been transferred; the locally-derived one is every order ever
     * delivered, and on the live account was 13.7x too high.
     */
    public function test_threshold_uses_ncms_figure_once_fetched(): void
    {
        $this->config->update(['cod_release_threshold' => 500000]);
        $this->pendingOrder(900000, 'P1'); // the inflated local view

        $this->config->forceFill([
            'pending_cod_amount' => 487737.75, // what NCM actually says
            'pending_cod_orders' => 578,
            'pending_cod_fetched_at' => now(),
        ])->save();

        $status = app(NcmSyncService::class)->codReleaseStatus($this->config->fresh());

        $this->assertFalse($status['blocked']);
        $this->assertSame('ncm', $status['source']);
        // NCM's figure, not the 900k derived one.
        $this->assertSame(487737.75, $status['pending']);
        // And just under the threshold, so it must not fire.
        $this->assertFalse($status['reached']);
    }

    public function test_threshold_fires_on_ncms_figure_when_it_crosses(): void
    {
        $this->config->update(['cod_release_threshold' => 500000]);
        $this->config->forceFill([
            'pending_cod_amount' => 640000,
            'pending_cod_orders' => 700,
            'pending_cod_fetched_at' => now(),
        ])->save();

        $status = app(NcmSyncService::class)->codReleaseStatus($this->config->fresh());

        $this->assertTrue($status['reached']);
        $this->assertFalse($status['blocked']);
    }

    /** Below the threshold is not reached. */
    public function test_below_threshold_is_not_reached(): void
    {
        $this->config->update(['cod_release_threshold' => 500000]);
        $this->config->forceFill([
            'pending_cod_amount' => 120000,
            'pending_cod_orders' => 40,
            'pending_cod_fetched_at' => now(),
        ])->save();

        $status = app(NcmSyncService::class)->codReleaseStatus($this->config->fresh());

        $this->assertFalse($status['reached']);
        $this->assertSame(500000.0, $status['threshold']);
    }

    /** Auto-ticketing is opt-in: a deploy must not switch it on. */
    public function test_auto_ticket_is_off_by_default(): void
    {
        $this->assertFalse(
            app(NcmSyncService::class)->codReleaseStatus($this->config->fresh())['auto_ticket']
        );
    }

    /**
     * A refresh must leave a log row even when it does nothing. The page renders
     * that list, so a silent run lets an older failure sit at the top looking
     * like the current state — which is exactly how it read after the pull was
     * replaced.
     */
    public function test_refresh_writes_a_log_even_with_nothing_to_do(): void
    {
        $this->fakeNcm([]);

        $log = app(NcmSyncService::class)->refreshKnownOrders($this->config);

        $this->assertSame('completed', $log->status);
        $this->assertSame(0, $log->fetched_count);
        $this->assertNotNull($log->completed_at);
        $this->assertSame(1, \App\Models\NcmSyncLog::count());
        // Distinguished from the old range pulls in the history list.
        $this->assertSame('refresh', $log->sync_type);
        // "Last sync" reads from the config, not the log — it stayed on
        // "Never" through every successful refresh until this was stamped.
        $this->assertNotNull($this->config->refresh()->last_sync_at);
    }

    /** A run where every lookup failed must not claim a successful last sync. */
    public function test_a_wholly_failed_refresh_does_not_stamp_last_sync(): void
    {
        \App\Models\NcmOrder::create([
            'company_id' => $this->company->id,
            'ncm_order_id' => 'NCM-F1',
            'cod_amount' => 100, 'delivery_charge' => 0, 'other_charges' => 0,
            'payable_amount' => 100,
            'ncm_status' => 'Pickup Complete',
            'payment_bucket' => \App\Models\NcmOrder::BUCKET_IN_TRANSIT,
            'match_status' => 'unmatched',
        ]);

        $this->app->instance(NcmClient::class, new class implements NcmClient {
            public function fetchOrder(NcmConfig $config, string $orderId): ?\App\Services\Ncm\NcmOrderRecord
            {
                throw new \RuntimeException('NCM unreachable');
            }

            public function fetchOrders(NcmConfig $config, string $from, string $to): array { return []; }

            public function testConnection(NcmConfig $config): array
            {
                return ['ok' => true, 'status' => 200, 'message' => '', 'sample' => null];
            }
        });

        $log = app(NcmSyncService::class)->refreshKnownOrders($this->config);

        $this->assertSame('failed', $log->status);
        $this->assertNull($this->config->refresh()->last_sync_at);
    }

    /** A refresh that updates an order records what it touched. */
    public function test_refresh_logs_what_it_updated(): void
    {
        \App\Models\NcmOrder::create([
            'company_id' => $this->company->id,
            'ncm_order_id' => 'NCM-R1',
            'cod_amount' => 1000, 'delivery_charge' => 100, 'other_charges' => 0,
            'payable_amount' => 900,
            'ncm_status' => 'Pickup Complete',
            'payment_bucket' => \App\Models\NcmOrder::BUCKET_IN_TRANSIT,
            'match_status' => 'unmatched',
        ]);

        $this->app->instance(NcmClient::class, new class implements NcmClient {
            public function fetchOrder(NcmConfig $config, string $orderId): ?\App\Services\Ncm\NcmOrderRecord
            {
                return new \App\Services\Ncm\NcmOrderRecord(
                    orderId: $orderId, codAmount: 1000.0, deliveryCharge: 100.0,
                    status: 'Delivered',
                );
            }

            public function fetchOrders(NcmConfig $config, string $from, string $to): array { return []; }

            public function testConnection(NcmConfig $config): array
            {
                return ['ok' => true, 'status' => 200, 'message' => '', 'sample' => null];
            }
        });

        $log = app(NcmSyncService::class)->refreshKnownOrders($this->config);

        $this->assertSame('completed', $log->status);
        $this->assertSame(1, $log->fetched_count);
        $this->assertSame(1, $log->updated_count);
        $this->assertSame(
            \App\Models\NcmOrder::BUCKET_COD_PENDING,
            \App\Models\NcmOrder::first()->payment_bucket,
        );
    }

    /**
     * Test Connection exists to tell you whether the token and paths are right.
     * It shipped behind a live-calls flag that was off, so it answered "live
     * calls are disabled" instead of testing anything — the one answer it must
     * never give.
     *
     * The flag is set explicitly here rather than leaning on the config default:
     * .env.example (which CI copies to .env) also sets it, so an ambient-default
     * assertion would pass locally and fail in CI for reasons unrelated to the
     * behaviour under test.
     */
    public function test_test_connection_reaches_the_client_when_live_calls_are_on(): void
    {
        config(['services.ncm.live_sync' => true]);

        $this->app->instance(NcmClient::class, new class implements NcmClient {
            public function fetchOrder(NcmConfig $config, string $orderId): ?\App\Services\Ncm\NcmOrderRecord
            {
                return null;
            }

            public function fetchOrders(NcmConfig $config, string $from, string $to): array { return []; }
            public function testConnection(NcmConfig $config): array
            {
                return ['ok' => true, 'message' => 'Connected'];
            }
        });

        \Laravel\Sanctum\Sanctum::actingAs($this->admin);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        $res = $this->postJson("/api/companies/{$this->company->id}/ncm/test-connection");

        $res->assertOk();
        $this->assertTrue($res->json('ok'));
    }

    /**
     * The kill switch governs unattended traffic, not the diagnostic. With it
     * off, Test Connection must still run — otherwise the flag is
     * undiagnosable from the UI on a server whose .env pins it off — but it
     * warns that nothing will actually sync.
     */
    public function test_kill_switch_does_not_block_the_diagnostic_but_warns(): void
    {
        config(['services.ncm.live_sync' => false]);

        $this->app->instance(NcmClient::class, new class implements NcmClient {
            public function fetchOrder(NcmConfig $config, string $orderId): ?\App\Services\Ncm\NcmOrderRecord
            {
                return null;
            }

            public function fetchOrders(NcmConfig $config, string $from, string $to): array { return []; }
            public function testConnection(NcmConfig $config): array
            {
                return ['ok' => true, 'message' => 'Connected'];
            }
        });

        \Laravel\Sanctum\Sanctum::actingAs($this->admin);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        $res = $this->postJson("/api/companies/{$this->company->id}/ncm/test-connection");

        $res->assertOk();
        $this->assertTrue($res->json('ok'));
        $this->assertStringContainsString('NCM_LIVE_SYNC_ENABLED=false', $res->json('warning'));
    }

    /** Syncing, unlike the diagnostic, stays behind the switch — with an actionable message. */
    public function test_kill_switch_still_blocks_syncing(): void
    {
        config(['services.ncm.live_sync' => false]);

        \Laravel\Sanctum\Sanctum::actingAs($this->admin);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        $res = $this->postJson("/api/companies/{$this->company->id}/ncm/sync");

        $res->assertStatus(422);
        $this->assertStringContainsString('NCM_LIVE_SYNC_ENABLED=true', $res->json('message'));
    }

    public function test_orders_are_stored_with_payable_net_of_charges(): void
    {
        $this->fakeNcm([$this->order()]);

        $log = $this->sync();

        $this->assertSame('completed', $log->status);
        $this->assertSame(1, $log->fetched_count);
        $this->assertSame(1, $log->created_count);

        $order = NcmOrder::where('company_id', $this->company->id)->first();
        $this->assertSame('900.00', $order->payable_amount);
        $this->assertSame(NcmOrder::BUCKET_COD_PENDING, $order->payment_bucket);
    }

    public function test_charges_exceeding_cod_never_produce_a_negative_payable(): void
    {
        $this->fakeNcm([$this->order(['codAmount' => 50.0, 'deliveryCharge' => 120.0])]);

        $this->sync();

        $this->assertSame('0.00', NcmOrder::first()->payable_amount);
    }

    public function test_statuses_are_classified_into_payment_buckets(): void
    {
        $this->fakeNcm([
            $this->order(['orderId' => 'A', 'status' => 'Sent for delivery']),
            $this->order(['orderId' => 'B', 'status' => 'Delivered']),
            $this->order(['orderId' => 'C', 'status' => 'Payment released']),
            $this->order(['orderId' => 'D', 'status' => 'Returned to vendor']),
            $this->order(['orderId' => 'E', 'status' => 'Klingon']),
        ]);

        $this->sync();

        $bucket = fn (string $id) => NcmOrder::where('ncm_order_id', $id)->value('payment_bucket');

        $this->assertSame(NcmOrder::BUCKET_IN_TRANSIT, $bucket('A'));
        $this->assertSame(NcmOrder::BUCKET_COD_PENDING, $bucket('B'));
        $this->assertSame(NcmOrder::BUCKET_RELEASED, $bucket('C'));
        $this->assertSame(NcmOrder::BUCKET_CANCELLED, $bucket('D'));
        // An unrecognised status is surfaced, never silently counted as owed.
        $this->assertSame(NcmOrder::BUCKET_UNKNOWN, $bucket('E'));
    }

    public function test_resyncing_the_same_range_updates_in_place_instead_of_duplicating(): void
    {
        $this->fakeNcm([$this->order(['status' => 'Sent for delivery'])]);
        $this->sync();

        $this->fakeNcm([$this->order(['status' => 'Delivered'])]);
        $log = $this->sync();

        $this->assertSame(1, NcmOrder::count());
        $this->assertSame(0, $log->created_count);
        $this->assertSame(1, $log->updated_count);
        $this->assertSame(NcmOrder::BUCKET_COD_PENDING, NcmOrder::first()->payment_bucket);
    }

    public function test_released_cod_matches_a_cod_cashout_for_the_same_day(): void
    {
        $this->fakeNcm([
            $this->order(['orderId' => 'R1', 'status' => 'Paid', 'releasedAt' => '2026-07-10']),
        ]);

        CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => 'NCM',
            'date' => '2026-07-10',
            'collection_amount' => 900,
            'total_cod_payment' => 900,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $log = $this->sync();

        $this->assertSame(1, $log->matched_count);
        $this->assertSame('matched', NcmOrder::first()->match_status);
    }

    public function test_a_released_day_with_no_cashout_is_flagged_rather_than_matched(): void
    {
        $this->fakeNcm([
            $this->order(['orderId' => 'R1', 'status' => 'Paid', 'releasedAt' => '2026-07-10']),
        ]);

        $log = $this->sync();

        $this->assertSame(0, $log->matched_count);
        $this->assertSame('no_cashout', NcmOrder::first()->match_status);
    }

    public function test_a_short_cashout_is_reported_as_a_gap(): void
    {
        $this->fakeNcm([
            $this->order(['orderId' => 'R1', 'status' => 'Paid', 'releasedAt' => '2026-07-10']),
        ]);

        CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => 'NCM',
            'date' => '2026-07-10',
            'collection_amount' => 500,
            'total_cod_payment' => 500,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $this->sync();

        $rows = app(NcmSyncService::class)->reconciliationRows($this->company->id);

        $this->assertCount(1, $rows);
        $this->assertSame('mismatched', $rows[0]['status']);
        $this->assertEqualsWithDelta(400.0, $rows[0]['gap'], 0.001);
        $this->assertSame('mismatched', NcmOrder::first()->match_status);
    }

    public function test_summary_separates_pending_from_released(): void
    {
        $this->fakeNcm([
            $this->order(['orderId' => 'P1', 'status' => 'Delivered']),
            $this->order(['orderId' => 'P2', 'status' => 'Delivered']),
            $this->order(['orderId' => 'R1', 'status' => 'Paid', 'releasedAt' => '2026-07-10']),
            $this->order(['orderId' => 'X1', 'status' => 'Cancelled']),
        ]);

        $this->sync();

        $summary = app(NcmSyncService::class)->summary($this->company->id);

        $this->assertSame(2, $summary['cod_pending']['orders']);
        $this->assertEqualsWithDelta(1800.0, $summary['cod_pending']['payable_amount'], 0.001);
        $this->assertSame(1, $summary['released']['orders']);
        // Cancelled orders are never counted as receivable.
        $this->assertSame(1, $summary['cancelled']['orders']);
    }

    public function test_a_failing_fetch_is_recorded_on_the_log_rather_than_thrown(): void
    {
        $this->app->instance(NcmClient::class, new class implements NcmClient {
            public function fetchOrder(NcmConfig $config, string $orderId): ?\App\Services\Ncm\NcmOrderRecord
            {
                return null;
            }

            public function fetchOrders(NcmConfig $config, string $from, string $to): array
            {
                throw new \RuntimeException('NCM orders request failed: HTTP 401.');
            }

            public function testConnection(NcmConfig $config): array
            {
                return ['ok' => false, 'status' => 401, 'message' => 'nope', 'sample' => null];
            }
        });

        $log = $this->sync();

        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('401', $log->error_message);
        $this->assertSame(0, NcmOrder::count());
    }

    public function test_the_api_token_is_encrypted_at_rest_and_never_returned(): void
    {
        $raw = $this->config->getRawOriginal('api_token');
        $this->assertNotSame('test-token', $raw);
        $this->assertSame('test-token', $this->config->api_token);
        $this->assertArrayNotHasKey('api_token', $this->config->toArray());
    }
}
