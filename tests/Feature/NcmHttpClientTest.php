<?php

namespace Tests\Feature;

use App\Models\NcmConfig;
use App\Services\Ncm\HttpNcmClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The NCM contract could not be verified against live docs, so HttpNcmClient is
 * deliberately forgiving. These lock in that forgiveness: whichever envelope,
 * key spelling or auth scheme the account uses, the same normalised record
 * comes out — and a rejected token still surfaces as a clear failure.
 */
class NcmHttpClientTest extends TestCase
{
    private function config(): NcmConfig
    {
        // Not persisted: the client only reads configuration off the model.
        return new NcmConfig([
            'environment' => 'demo',
            'base_url' => 'https://demo.nepalcanmove.com',
            'api_token' => 'demo-token',
        ]);
    }

    /**
     * The live account answered HTTP 400 and the message was "check the base
     * URL, orders path and API token" — three guesses and no answer, because
     * NCM's own explanation was thrown away. DRF replies {"detail": "..."}.
     */
    public function test_api_error_detail_is_surfaced_in_the_message(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'Invalid date format. Use YYYY-MM-DD.'], 400)]);

        try {
            app(HttpNcmClient::class)->fetchOrders($this->config(), '2026-07-01', '2026-07-31');
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 400', $e->getMessage());
            $this->assertStringContainsString('Invalid date format', $e->getMessage());
            // And which path/params were used, so the fix is obvious.
            $this->assertStringContainsString('api/v1/order', $e->getMessage());
        }
    }

    /**
     * The live account's actual reply. "ID parameter missing" means the path is
     * a single-order lookup — NCM publishes no bulk list endpoint, so no
     * combination of paths and date params makes a range pull work. The error
     * has to say that instead of implying another setting to try.
     */
    public function test_single_order_endpoint_is_called_out_as_unfixable_by_config(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'ID parameter missing'], 400)]);

        try {
            app(HttpNcmClient::class)->fetchOrders($this->config(), '2026-07-01', '2026-07-31');
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ID parameter missing', $e->getMessage());
            $this->assertStringContainsString('single order id, not a date range', $e->getMessage());
            $this->assertStringContainsString('no bulk order-list endpoint', $e->getMessage());
        }
    }

    /** DRF per-field errors are just as useful as `detail`. */
    public function test_field_errors_are_surfaced(): void
    {
        Http::fake(['*' => Http::response(['from' => ['This field is required.']], 400)]);

        try {
            app(HttpNcmClient::class)->fetchOrders($this->config(), '2026-07-01', '2026-07-31');
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('from: This field is required.', $e->getMessage());
        }
    }

    /**
     * Six date parameters used to be sent at once on the assumption unknown
     * ones are ignored. NCM is Django REST Framework and is strict about it —
     * a plausible cause of the 400. Exactly one pair goes out now.
     */
    public function test_only_one_date_parameter_pair_is_sent(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 200)]);

        app(HttpNcmClient::class)->fetchOrders($this->config(), '2026-07-01', '2026-07-31');

        Http::assertSent(function ($request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $q);
            $this->assertSame(['from', 'to'], array_keys($q));
            $this->assertSame('2026-07-01', $q['from']);
            $this->assertSame('2026-07-31', $q['to']);

            return true;
        });
    }

    /** The names are configurable, so a wrong guess is fixable without a deploy. */
    public function test_date_parameter_names_can_be_overridden(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 200)]);

        $config = $this->config();
        $config->orders_from_param = 'start_date';
        $config->orders_to_param = 'end_date';

        app(HttpNcmClient::class)->fetchOrders($config, '2026-07-01', '2026-07-31');

        Http::assertSent(function ($request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $q);
            $this->assertSame(['start_date', 'end_date'], array_keys($q));

            return true;
        });
    }

    /** A wrong path often lands on an HTML page; that itself is the clue. */
    public function test_html_error_body_is_summarised(): void
    {
        Http::fake(['*' => Http::response('<html><body><h1>404 Not Found</h1></body></html>', 404)]);

        $result = app(HttpNcmClient::class)->testConnection($this->config());

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('404 Not Found', $result['message']);
    }

    public function test_orders_are_read_from_a_wrapped_envelope(): void
    {
        Http::fake([
            '*' => Http::response(['data' => [[
                'orderid' => 'NCM-9',
                'cname' => 'Ram',
                'cphone' => '9800000000',
                'cod_charge' => '1,500.50',
                'delivery_charge' => 'Rs 100',
                'last_delivery_status' => 'Delivered',
                'added_time' => '2026-07-04 11:02:00',
            ]]], 200),
        ]);

        $orders = (new HttpNcmClient)->fetchOrders($this->config(), '2026-07-01', '2026-07-31');

        $this->assertCount(1, $orders);
        $this->assertSame('NCM-9', $orders[0]->orderId);
        $this->assertSame('Ram', $orders[0]->customerName);
        // "1,500.50" and "Rs 100" both parse.
        $this->assertEqualsWithDelta(1500.50, $orders[0]->codAmount, 0.001);
        $this->assertEqualsWithDelta(100.0, $orders[0]->deliveryCharge, 0.001);
        $this->assertEqualsWithDelta(1400.50, $orders[0]->payableAmount(), 0.001);
        $this->assertSame('2026-07-04', $orders[0]->orderDate);
    }

    public function test_a_bare_list_response_is_read_too(): void
    {
        Http::fake([
            '*' => Http::response([['order_id' => 'NCM-1', 'cod_amount' => 200]], 200),
        ]);

        $orders = (new HttpNcmClient)->fetchOrders($this->config(), '2026-07-01', '2026-07-31');

        $this->assertCount(1, $orders);
        $this->assertSame('NCM-1', $orders[0]->orderId);
    }

    public function test_rows_without_an_order_id_are_dropped(): void
    {
        Http::fake([
            '*' => Http::response(['results' => [
                ['cod_amount' => 100],
                ['orderid' => 'NCM-2', 'cod_amount' => 100],
            ]], 200),
        ]);

        $orders = (new HttpNcmClient)->fetchOrders($this->config(), '2026-07-01', '2026-07-31');

        // An order with no id can't be stored idempotently, so it is skipped
        // rather than duplicated on every sync.
        $this->assertCount(1, $orders);
        $this->assertSame('NCM-2', $orders[0]->orderId);
    }

    public function test_the_token_scheme_is_sent_and_bearer_is_retried_on_rejection(): void
    {
        $seen = [];

        Http::fake(function ($request) use (&$seen) {
            $seen[] = $request->header('Authorization')[0] ?? '';

            return count($seen) === 1
                ? Http::response(['detail' => 'Invalid token'], 401)
                : Http::response(['data' => []], 200);
        });

        (new HttpNcmClient)->fetchOrders($this->config(), '2026-07-01', '2026-07-31');

        $this->assertSame('Token demo-token', $seen[0]);
        $this->assertSame('Bearer demo-token', $seen[1]);
    }

    public function test_a_persistent_rejection_raises_a_readable_error(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'Invalid token'], 401)]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/HTTP 401/');

        (new HttpNcmClient)->fetchOrders($this->config(), '2026-07-01', '2026-07-31');
    }

    public function test_missing_token_fails_before_any_request_is_made(): void
    {
        Http::fake();

        $config = new NcmConfig(['base_url' => 'https://demo.nepalcanmove.com']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('NCM API token is not configured.');

        (new HttpNcmClient)->fetchOrders($config, '2026-07-01', '2026-07-31');
    }

    public function test_test_connection_reports_a_bad_token_without_throwing(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'Invalid token'], 403)]);

        $result = (new HttpNcmClient)->testConnection($this->config());

        $this->assertFalse($result['ok']);
        $this->assertSame(403, $result['status']);
        $this->assertStringContainsString('token', strtolower($result['message']));
    }

    public function test_test_connection_reports_success_with_a_sample(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 1, 'name' => 'TINKUNE'],
            ['id' => 2, 'name' => 'POKHARA'],
        ]], 200)]);

        $result = (new HttpNcmClient)->testConnection($this->config());

        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('2 branch', $result['message']);
        $this->assertCount(2, $result['sample']);
    }
}
