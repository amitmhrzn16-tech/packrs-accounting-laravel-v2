<?php

namespace Tests\Feature;

use App\Models\NcmConfig;
use App\Services\Ncm\PortalNcmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The vendor-portal client. NCM's API can't list orders, so this is the only
 * route to history — it drives the Django portal's login form and reads the
 * orders table.
 *
 * Fixtures mirror the live portal: a csrfmiddlewaretoken login form, and an
 * orders table whose columns are S.N., ID, Ref ID, Order, Created (d/m/Y),
 * Branch, Receiver, Phone, Address, COD, Desc., Status, Track Id.
 */
class NcmPortalClientTest extends TestCase
{
    use RefreshDatabase;

    private function config(): NcmConfig
    {
        return new NcmConfig([
            'environment' => 'production',
            'base_url' => 'https://portal.nepalcanmove.com',
            'portal_base_url' => 'https://portal.nepalcanmove.com',
            'portal_email' => 'vendor@example.test',
            'portal_password' => 'p4ss',
        ]);
    }

    /** GET returns the form; POST returns the dashboard on success. */
    private function loginSequence(): \Illuminate\Http\Client\ResponseSequence
    {
        return Http::sequence()
            ->push($this->loginPage(), 200)
            ->push('<html><body>Vendor dashboard</body></html>', 200);
    }

    private function loginPage(): string
    {
        return '<html><body><form action="/login/" method="post">'
            .'<input type="hidden" name="csrfmiddlewaretoken" value="csrf-abc">'
            .'<input name="email"><input type="password" name="password">'
            .'</form></body></html>';
    }

    /** @param array<int, array<int, string>> $rows */
    private function ordersPage(array $rows): string
    {
        $body = '';
        foreach ($rows as $i => $r) {
            [$id, $ref, $created, $branch, $receiver, $cod, $status] = $r;
            $n = $i + 1;
            $body .= "<tr><td>{$n}</td><td>{$id}</td><td>{$ref}</td><td>Non-Fragile</td>"
                ."<td>{$created}</td><td>{$branch}</td><td>{$receiver}</td><td>9800000000</td>"
                ."<td>Some address</td><td>{$cod}</td><td>{$ref}</td><td>{$status}</td><td></td></tr>";
        }

        return '<html><body><table><thead><tr>'
            .'<th>S.N.</th><th>ID</th><th>Ref ID</th><th>Order</th><th>Created</th><th>Branch</th>'
            .'<th>Receiver</th><th>Phone</th><th>Address</th><th>COD</th><th>Desc.</th>'
            .'<th>Status</th><th>Track Id</th></tr></thead><tbody>'.$body.'</tbody></table></body></html>';
    }

    public function test_logs_in_and_maps_orders(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/orders*' => Http::sequence()
                ->push($this->ordersPage([
                    ['24103199', 'BODUJ8A9', '28/07/2026', 'LEKHNATH', 'JOYA MAGAR', '1150.00', 'Delivered'],
                ]), 200)
                ->push($this->ordersPage([]), 200),
        ]);

        $records = app(PortalNcmClient::class)->fetchOrders($this->config(), '2026-07-28', '2026-07-28');

        $this->assertCount(1, $records);
        $this->assertSame('24103199', $records[0]->orderId);
        $this->assertSame('BODUJ8A9', $records[0]->vendorRef);
        $this->assertSame('JOYA MAGAR', $records[0]->customerName);
        $this->assertSame(1150.0, $records[0]->codAmount);
        $this->assertSame('Delivered', $records[0]->status);
        // d/m/Y on the page, Y-m-d in the record.
        $this->assertSame('2026-07-28', $records[0]->orderDate);
        $this->assertSame('LEKHNATH', $records[0]->destinationBranch);
    }

    /**
     * The filter is silently ignored unless every field is present — sending
     * from/to alone returns the unfiltered set, which on this account is ~92,000
     * orders. Getting this wrong wouldn't error, it would import the wrong data.
     */
    public function test_the_full_filter_parameter_set_is_always_sent(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/orders*' => Http::response($this->ordersPage([]), 200),
        ]);

        app(PortalNcmClient::class)->fetchOrders($this->config(), '2026-07-01', '2026-07-05');

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/accounts/vendor/orders')) {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $q);
            foreach (['branch', 'status', 'from', 'to', 'flag', 'orderType', 'page'] as $key) {
                $this->assertArrayHasKey($key, $q, "Missing filter field: {$key}");
            }
            $this->assertSame('2026-07-01', $q['from']);
            $this->assertSame('2026-07-05', $q['to']);
            $this->assertSame('ALL', $q['orderType']);

            return true;
        });
    }

    /** The CSRF token from the login page is posted back, with a Referer. */
    public function test_login_posts_the_csrf_token_and_referer(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/orders*' => Http::response($this->ordersPage([]), 200),
        ]);

        app(PortalNcmClient::class)->fetchOrders($this->config(), '2026-07-01', '2026-07-01');

        Http::assertSent(fn ($r) => str_contains($r->url(), '/login/')
            && $r->method() === 'POST'
            && $r['csrfmiddlewaretoken'] === 'csrf-abc'
            && $r['email'] === 'vendor@example.test'
            && $r['password'] === 'p4ss'
            && $r->hasHeader('Referer'));
    }

    /**
     * Asking past the last page repeats it. Without de-duplication a wide range
     * would spin to the page cap and import the same rows over and over.
     */
    public function test_repeated_pages_stop_the_walk(): void
    {
        $page = $this->ordersPage([
            ['1', 'A', '01/07/2026', 'B', 'R', '10', 'Delivered'],
        ]);

        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/orders*' => Http::response($page, 200),
        ]);

        $records = app(PortalNcmClient::class)->fetchOrders($this->config(), '2026-07-01', '2026-07-01');

        $this->assertCount(1, $records);
    }

    public function test_rejected_login_is_reported(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => Http::sequence()
                ->push($this->loginPage(), 200)
                ->push($this->loginPage(), 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/login was rejected/i');

        app(PortalNcmClient::class)->fetchOrders($this->config(), '2026-07-01', '2026-07-01');
    }

    public function test_missing_credentials_fail_before_any_request(): void
    {
        Http::fake();

        $config = $this->config();
        $config->portal_email = null;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/portal credentials are not configured/i');

        app(PortalNcmClient::class)->fetchOrders($config, '2026-07-01', '2026-07-01');
    }

    /** A redesign must fail loudly rather than reporting zero orders. */
    public function test_missing_table_raises(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/orders*' => Http::response('<html><body>Redesigned</body></html>', 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not find the orders table/i');

        app(PortalNcmClient::class)->fetchOrders($this->config(), '2026-07-01', '2026-07-01');
    }

    public function test_portal_password_is_encrypted_at_rest(): void
    {
        $company = \App\Models\Company::factory()->create();

        $config = NcmConfig::create([
            'company_id' => $company->id,
            'environment' => 'production',
            'base_url' => 'https://portal.nepalcanmove.com',
            'api_token' => 'tok',
            'portal_email' => 'vendor@example.test',
            'portal_password' => 'p4ss',
            'sync_enabled' => true,
        ]);

        $this->assertNotSame('p4ss', $config->getRawOriginal('portal_password'));
        $this->assertSame('p4ss', $config->fresh()->portal_password);
        $this->assertArrayNotHasKey('portal_password', $config->fresh()->toArray());
    }
}
