<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\NcmConfig;
use App\Services\Ncm\PortalNcmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ResponseSequence;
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
    private function loginSequence(): ResponseSequence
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

    /**
     * The pending page leads with an unrelated invoice-header table, so taking
     * "the first table" reads the wrong one. Rows are matched by header text.
     *
     * Net goes negative per order — an RTV parcel still owes its delivery
     * charge — so the total is a sum, not a sum of positives.
     */
    public function test_pending_cod_is_summed_from_the_right_table(): void
    {
        $invoiceHeader = '<table><tbody><tr><td>NEPAL CAN GROUP</td><td>Pending Payment Invoice</td></tr></tbody></table>';
        $pending = '<table><thead><tr><th>Order ID</th><th>COD</th><th>Returned</th><th>Charge</th><th>Net</th></tr></thead><tbody>'
            .'<tr><td>#24065478</td><td>0.00</td><td>0</td><td>220.00</td><td>-220.00</td></tr>'
            .'<tr><td>#24065479</td><td>1500.00</td><td>0</td><td>150.00</td><td>1350.00</td></tr>'
            .'<tr><td>#23626106-RTV</td><td>3380.00</td><td>3380.00</td><td>144.50</td><td>-144.50</td></tr>'
            .'</tbody></table>';

        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codPending*' => Http::response('<html><body>'.$invoiceHeader.$pending.'</body></html>', 200),
        ]);

        $totals = app(PortalNcmClient::class)->fetchPendingCod($this->config());

        $this->assertSame(3, $totals['orders']);
        $this->assertSame(4880.0, $totals['cod']);
        $this->assertSame(514.5, $totals['charge']);
        // -220 + 1350 - 144.50
        $this->assertSame(985.5, $totals['net']);
    }

    /** COD transfers are the settlements NCM has actually paid. */
    public function test_cod_transfers_are_read_and_paginated(): void
    {
        $page = fn (array $rows) => '<html><body><table><thead><tr>'
            .'<th>COD ID</th><th>Transfer Date</th><th>Orders Count</th><th>Amount</th><th>Action</th>'
            .'</tr></thead><tbody>'
            .implode('', array_map(fn ($r) => "<tr><td>{$r[0]}</td><td>{$r[1]}</td><td>{$r[2]}</td><td>{$r[3]}</td><td>|</td></tr>", $rows))
            .'</tbody></table></body></html>';

        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codtransfer*' => Http::sequence()
                ->push($page([['COD811485', 'July 26, 2026', '122', '78448.00']]), 200)
                ->push($page([['COD811484', 'July 26, 2026', '200', '158457.50']]), 200)
                ->push($page([]), 200),
        ]);

        $rows = app(PortalNcmClient::class)->fetchCodTransfers($this->config(), '2026-07-01', '2026-07-31');

        $this->assertCount(2, $rows);
        $this->assertSame('COD811485', $rows[0]['cod_id']);
        // "July 26, 2026" on the page, ISO in the record.
        $this->assertSame('2026-07-26', $rows[0]['transfer_date']);
        $this->assertSame(122, $rows[0]['orders_count']);
        $this->assertSame(78448.0, $rows[0]['amount']);
    }

    /**
     * The portal shortens most month names and puts a dot on them. The dot was
     * not read, so every transfer from August 2026 on was dropped in silence.
     */
    public function test_shortened_month_names_are_read(): void
    {
        $dates = [
            'July 30, 2026' => '2026-07-30', 'Aug. 2, 2026' => '2026-08-02', 'Sept. 5, 2026' => '2026-09-05',
            'Oct. 11, 2026' => '2026-10-11', 'Nov. 1, 2026' => '2026-11-01', 'Dec. 22, 2026' => '2026-12-22',
            'May 3, 2026' => '2026-05-03',
        ];
        $rows = '';
        foreach (array_keys($dates) as $i => $shown) {
            $rows .= "<tr><td>COD{$i}</td><td>{$shown}</td><td>5</td><td>100.00</td></tr>";
        }
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codtransfer*' => Http::response($this->transferPage($rows), 200),
        ]);

        $read = app(PortalNcmClient::class)->fetchCodTransfers($this->config());

        $this->assertSame(array_values($dates), array_column($read, 'transfer_date'));
    }

    /** A date nobody taught it is an error with the transfer's name on it. */
    public function test_a_date_that_cannot_be_read_is_reported_not_skipped(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codtransfer*' => Http::response(
                $this->transferPage('<tr><td>COD9</td><td>7 Poush 2083</td><td>5</td><td>100.00</td></tr>'), 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/COD9.*7 Poush 2083/');

        app(PortalNcmClient::class)->fetchCodTransfers($this->config());
    }

    private function transferPage(string $rows): string
    {
        return '<html><body><table><thead><tr>'
            .'<th>COD ID</th><th>Transfer Date</th><th>Orders Count</th><th>Amount</th>'
            .'</tr></thead><tbody>'.$rows.'</tbody></table></body></html>';
    }

    /** Descriptions are typed by vendors and some hold a line break. */
    public function test_a_line_break_in_a_description_does_not_lose_the_order(): void
    {
        $csv = "SN,Order ID,Customer Name,Weight,Description,Reference ID,COD,Charge,Net\r\n"
            ."1,#101,Asha,1.00,\"two shirts\r\nblue, large\",R1,1300.00,170.00,1130.00\r\n"
            ."2,#102,Bina,1.00,,R2,0.00,-500.25,500.25\r\n"
            .",,,,,Total,1300.00,-330.25,1630.25\r\n";

        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codExport/*' => Http::response($csv, 200),
        ]);

        $rows = app(PortalNcmClient::class)->fetchTransferOrders($this->config(), 'COD1');

        $this->assertSame(['101', '102'], array_column($rows, 'order_id'));
        $this->assertSame([1300.0, 0.0], array_column($rows, 'cod'));
        $this->assertSame([170.0, -500.25], array_column($rows, 'charge'));
    }

    /** A month is dozens of statements: one sign-in for them, not one each. */
    public function test_statements_share_one_sign_in(): void
    {
        $csv = "SN,Order ID,Customer Name,Weight,Description,Reference ID,COD,Charge,Net\n"
            ."1,#101,Asha,1.00,x,R1,1300.00,170.00,1130.00\n";
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codExport/*' => Http::response($csv, 200),
        ]);

        $client = app(PortalNcmClient::class);
        $client->fetchTransferOrders($this->config(), 'COD1');
        $client->fetchTransferOrders($this->config(), 'COD2');

        // The form and its submission, once.
        $this->assertCount(2, Http::recorded(fn ($r) => str_contains($r->url(), '/login/')));
    }

    /** Asking past the last page repeats it; that must not loop. */
    public function test_repeated_transfer_pages_stop_the_walk(): void
    {
        $page = '<html><body><table><thead><tr>'
            .'<th>COD ID</th><th>Transfer Date</th><th>Orders Count</th><th>Amount</th>'
            .'</tr></thead><tbody><tr><td>COD1</td><td>July 1, 2026</td><td>5</td><td>100.00</td></tr>'
            .'</tbody></table></body></html>';

        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codtransfer*' => Http::response($page, 200),
        ]);

        $this->assertCount(1, app(PortalNcmClient::class)->fetchCodTransfers($this->config()));
    }

    /** A layout change must fail loudly, not report zero owed. */
    public function test_missing_pending_table_raises(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codPending*' => Http::response('<html><body><table><tbody><tr><td>redesigned</td></tr></tbody></table></body></html>', 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not find the COD pending table/i');

        app(PortalNcmClient::class)->fetchPendingCod($this->config());
    }

    /**
     * The per-settlement breakdown is offered as a print view and a CSV export.
     * The CSV is used because it is already structured — no PDF or HTML
     * parsing — and its columns are named rather than positional.
     */
    public function test_transfer_orders_are_read_from_the_csv_export(): void
    {
        $csv = "SN,Order ID,Customer Name,Weight,Description,Reference ID,COD,Charge,Net\n"
            ."1,#23948982,Samjhana ji ,1.00,MEGYJUHU,MEGYJUHU,1300.00,170.00,1130.00\n"
            ."2,#23949203,Ganga giri,3.60,3TVPIG8Q,3TVPIG8Q,6000.00,312.00,5688.00\n";

        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codExport/*' => Http::response($csv, 200),
        ]);

        $rows = app(PortalNcmClient::class)->fetchTransferOrders($this->config(), 'COD811485');

        $this->assertCount(2, $rows);
        // The '#' prefix is stripped so it matches the id the order list carries.
        $this->assertSame('23948982', $rows[0]['order_id']);
        $this->assertSame('MEGYJUHU', $rows[0]['reference']);
        $this->assertSame(1300.0, $rows[0]['cod']);
        $this->assertSame(1130.0, $rows[0]['net']);
        $this->assertSame('23949203', $rows[1]['order_id']);
    }

    private function orderPage(string $id, string $state, string $steps): string
    {
        return "<html><head><style>.x{}</style></head><body><h4>#{$id} <span>{$state}</span></h4>"
            .'<small>Nov. 27, 2026, 3:56 p.m.</small> &bull; CHABAHIL &rarr; LAHAN'
            .'<table><tr><th>COD Charge</th><td>Rs. 1,290.00</td></tr></table>'
            ."<h5>Order Status</h5><ul>{$steps}</ul></body></html>";
    }

    /**
     * The state at the top of the page is what matters: a cancelled order's
     * last step still reads "Sent for Pickup".
     */
    public function test_an_order_page_gives_its_state_and_last_step(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/order/28360215' => Http::response(
                $this->orderPage('28360215', 'Cancelled', '<li>Sent for Pickup <i>Nov. 23, 2026</i></li>'), 200),
            'portal.nepalcanmove.com/accounts/vendor/order/28513714' => Http::response(
                $this->orderPage('28513714', 'Returned', '<li>Delivered <i>Dec. 11, 2026</i></li><li>Sent to Vendor</li>'), 200),
            'portal.nepalcanmove.com/accounts/vendor/order/1' => Http::response('Not found', 404),
        ]);

        $client = app(PortalNcmClient::class);
        $config = $this->config();

        $this->assertSame(['state' => 'Cancelled', 'status' => 'Sent for Pickup'],
            $client->fetchOrderState($config, '28360215'));
        // A return is read on the page of the number it started with.
        $this->assertSame(['state' => 'Returned', 'status' => 'Delivered'],
            $client->fetchOrderState($config, '28513714-RTV'));
        $this->assertNull($client->fetchOrderState($config, '1'));
    }

    /** The login page of a lapsed session says nothing about the order. */
    public function test_an_order_page_without_a_state_is_an_error(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/order/*' => Http::response($this->loginPage(), 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/does not show its state/i');

        app(PortalNcmClient::class)->fetchOrderState($this->config(), '28360215');
    }

    /** A lapsed session returns the login page with a 200 and text/html. */
    public function test_html_instead_of_csv_is_reported_not_parsed(): void
    {
        Http::fake([
            'portal.nepalcanmove.com/login/' => $this->loginSequence(),
            'portal.nepalcanmove.com/accounts/vendor/codExport/*' => Http::response('<!doctype html><html><body>Sign in</body></html>', 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/returned a page rather than CSV/i');

        app(PortalNcmClient::class)->fetchTransferOrders($this->config(), 'COD811485');
    }

    public function test_portal_password_is_encrypted_at_rest(): void
    {
        $company = Company::factory()->create();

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
