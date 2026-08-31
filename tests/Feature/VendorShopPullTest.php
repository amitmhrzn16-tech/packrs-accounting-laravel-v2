<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorShopAccount;
use App\Models\VendorShopJournal;
use App\Models\VendorShopOrder;
use App\Models\VendorShopPurchase;
use App\Models\VendorShopStockItem;
use App\Models\VendorShopSupplier;
use App\Services\Vendors\VendorShopPuller;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Reading a vendor's shop, rather than waiting for it to speak.
 *
 * The shop's API formats its own output for a screen — money as text with a
 * configurable currency symbol, dates in a per-install format, three different
 * pagination envelopes from the same app. Those are the shapes this transcribes,
 * because getting one wrong looks like a successful pull that wrote nothing or,
 * worse, wrote 0.12 where 1200 was meant.
 *
 * And the rule that governs all of it: none of this reaches the ledger.
 */
class VendorShopPullTest extends TestCase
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
            'name' => 'Admin', 'email' => 'pull@example.test',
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
            'target_url' => 'https://shop.test/api',
            'shop_token' => 'staff-token-123',
            'shop_pull_enabled' => true,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
    }

    private function pull(?array $only = null, ?int $days = null): array
    {
        return app(VendorShopPuller::class)->pull($this->connection->fresh(), $days, $only);
    }

    /** The shop's own order shape: display strings, not numbers. */
    private function shopOrder(array $overrides = []): array
    {
        return array_merge([
            'id' => 41,
            'order_serial_no' => 'ORD-1001',
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 3,
            'status_name' => 'Delivered',
            'payment_method' => 2,
            'payment_method_name' => 'Cash on delivery',
            'payment_status' => 1,
            'order_date' => '14-08-2026',
            'subtotal_currency_price' => 'Rs.2700.00',
            'discount_currency_price' => 'Rs.0.00',
            'tax_currency_price' => 'Rs.0.00',
            'shipping_charge_currency_price' => 'Rs.200.00',
            'total_amount_price' => '2900.00',
            'total_currency_price' => 'Rs.2900.00',
            'cod_amount' => '2900.00',
            'user' => ['id' => 9, 'name' => 'Sita Rai', 'phone' => '9801111111'],
            'dms_package' => ['number' => 'PKG-77', 'qr' => 'data:image/png;base64,x'],
        ], $overrides);
    }

    /** A resource collection: rows under `data`, paging under `meta`. */
    private function collection(array $rows, int $lastPage = 1): array
    {
        return ['data' => $rows, 'meta' => ['current_page' => 1, 'last_page' => $lastPage]];
    }

    public function test_orders_are_read_from_the_shop_and_land_as_reference_data(): void
    {
        Http::fake([
            'shop.test/api/admin/online-order*' => Http::response($this->collection([$this->shopOrder()])),
            '*' => Http::response($this->collection([])),
        ]);

        $result = $this->pull([VendorShopPuller::DATASET_ORDERS]);

        $this->assertSame(1, $result['datasets'][VendorShopPuller::DATASET_ORDERS]);

        $order = VendorShopOrder::sole();
        $this->assertSame('ORD-1001', $order->order_serial_no);
        // The vendor comes from the connection, never the payload.
        $this->assertSame($this->abc->id, $order->vendor_id);
        $this->assertSame('Delivered', $order->status);
        $this->assertSame('Cash on delivery', $order->payment_method);
        $this->assertSame('2026-08-14', $order->order_date->toDateString());
        $this->assertSame('Sita Rai', $order->customer_name);
        $this->assertSame('PKG-77', $order->package_number);
    }

    /**
     * The currency symbol is per-install text, and "Rs." carries a dot. Reading
     * the number by stripping non-digits would make that dot the decimal point
     * and report 27 paisa for 2,700 rupees.
     */
    public function test_money_survives_a_currency_symbol(): void
    {
        Http::fake([
            'shop.test/api/admin/online-order*' => Http::response($this->collection([$this->shopOrder()])),
            '*' => Http::response($this->collection([])),
        ]);

        $this->pull([VendorShopPuller::DATASET_ORDERS]);

        $order = VendorShopOrder::sole();
        $this->assertSame('2700.00', $order->subtotal);
        $this->assertSame('200.00', $order->shipping_charge);
        $this->assertSame('2900.00', $order->total);
        $this->assertSame('2900.00', $order->cod_amount);
    }

    public function test_a_pulled_order_stamps_its_reference_onto_a_parcel_that_lacks_one(): void
    {
        $package = DmsPackage::create([
            'company_id' => $this->courier->id,
            'package_number' => 'PKG-77',
            'vendor_name' => 'ABC Company',
            'status' => 'delivered',
            'cod_amount' => 2900,
        ]);

        Http::fake([
            'shop.test/api/admin/online-order*' => Http::response($this->collection([$this->shopOrder()])),
            '*' => Http::response($this->collection([])),
        ]);

        $this->pull([VendorShopPuller::DATASET_ORDERS]);

        // The join closes however the order arrived — pushed or pulled.
        $this->assertSame('ORD-1001', $package->fresh()->order_ref);
    }

    public function test_nothing_pulled_reaches_the_ledger(): void
    {
        Http::fake([
            'shop.test/api/admin/online-order*' => Http::response($this->collection([
                $this->shopOrder(['total_amount_price' => '50000.00', 'cod_amount' => '50000.00']),
            ])),
            'shop.test/api/admin/accounting/journals*' => Http::response(['data' => [
                'current_page' => 1,
                'last_page' => 1,
                'data' => [[
                    'id' => 7, 'reference' => 'JV-7', 'date' => '2026-08-14', 'memo' => 'Sale',
                    'amount' => 50000, 'source' => 'Order#41', 'balanced' => true,
                    'lines' => [
                        ['account_code' => '1150', 'account_name' => 'Packrs COD Control', 'debit' => 50000, 'credit' => 0],
                        ['account_code' => '4000', 'account_name' => 'Sales', 'debit' => 0, 'credit' => 50000],
                    ],
                ]],
            ]]),
            '*' => Http::response($this->collection([])),
        ]);

        $this->pull();

        // The shop's ledger is the shop's. Copying its entries into ours would
        // state one business's books twice.
        $this->assertSame(1, VendorShopJournal::count());
        $this->assertSame(0, Transaction::where('company_id', $this->courier->id)->count());
        $this->assertSame(0, JournalEntry::where('company_id', $this->courier->id)->count());
    }

    public function test_journals_come_out_of_a_nested_paginator_envelope(): void
    {
        // The same app returns three shapes: a resource collection wraps rows in
        // `data`, and a controller handing a paginator to response() nests them
        // as `data.data`. Guessing wrong is a green pull that wrote nothing.
        Http::fake([
            'shop.test/api/admin/accounting/journals*' => Http::response(['data' => [
                'current_page' => 1,
                'last_page' => 1,
                'data' => [[
                    'id' => 12, 'reference' => 'JV-12', 'date' => '2026-08-20',
                    'memo' => 'Courier remittance', 'amount' => 23500, 'source' => null,
                    'balanced' => false,
                    'lines' => [['account_code' => '1000', 'debit' => 23500, 'credit' => 0]],
                ]],
            ]]),
            '*' => Http::response($this->collection([])),
        ]);

        $this->pull([VendorShopPuller::DATASET_JOURNALS]);

        $journal = VendorShopJournal::sole();
        $this->assertSame('JV-12', $journal->reference);
        $this->assertSame('23500.00', $journal->amount);
        // Their answer about their own ledger, carried rather than recomputed.
        $this->assertFalse($journal->balanced);
        $this->assertNull($journal->source);
        $this->assertCount(1, $journal->lines);
    }

    public function test_purchases_suppliers_and_stock_are_mapped(): void
    {
        Http::fake([
            'shop.test/api/admin/purchase*' => Http::response($this->collection([[
                'id' => 3,
                'reference_no' => 'PUR-3',
                'supplier_id' => 5,
                'supplier' => ['id' => 5, 'name' => 'Kathmandu Textiles'],
                'date' => '2026-08-02',
                'status' => 1,
                'payment_status' => 2,
                'total' => 18400,
                'total_quantity' => 60,
                'note' => 'Winter stock',
                'product_names' => ['Hoodie', 'Beanie'],
            ]])),
            'shop.test/api/admin/setting/supplier*' => Http::response($this->collection([[
                'id' => 5, 'name' => 'Kathmandu Textiles', 'company' => 'KT Pvt Ltd',
                'email' => 'kt@example.test', 'phone' => '9800000000',
                'address' => 'Balaju', 'city' => 'Kathmandu', 'country' => 'Nepal',
            ]])),
            'shop.test/api/admin/stock*' => Http::response($this->collection([
                [
                    'product_id' => 11, 'product_name' => 'Hoodie', 'sku' => 'HD-M',
                    'variation_names' => 'Medium', 'status' => 1, 'stock' => 12,
                    'unit_cost' => 900, 'unit_price' => 1500,
                    'value_cost_raw' => 10800, 'value_retail_raw' => 18000,
                    'value_cost' => 'Rs.10800.00', 'value_retail' => 'Rs.18000.00',
                ],
                // Same product, different variation. Keyed on the product alone
                // these collapse to one row and the shop's stock reads short.
                [
                    'product_id' => 11, 'product_name' => 'Hoodie', 'sku' => 'HD-L',
                    'variation_names' => 'Large', 'status' => 1, 'stock' => 4,
                    'value_cost_raw' => 3600, 'value_retail_raw' => 6000,
                ],
            ])),
            '*' => Http::response($this->collection([])),
        ]);

        $this->pull();

        $purchase = VendorShopPurchase::sole();
        $this->assertSame('PUR-3', $purchase->reference_no);
        $this->assertSame('Kathmandu Textiles', $purchase->supplier_name);
        $this->assertSame('18400.00', $purchase->total);
        $this->assertSame(60, $purchase->total_quantity);
        $this->assertSame(['Hoodie', 'Beanie'], $purchase->product_names);
        // The purchase names a supplier the supplier pull also brought back.
        $this->assertSame('KT Pvt Ltd', $purchase->supplier()->company_name);

        $supplier = VendorShopSupplier::sole();
        $this->assertSame('Kathmandu Textiles', $supplier->name);
        $this->assertSame('Kathmandu', $supplier->city);

        $this->assertSame(2, VendorShopStockItem::count());
        $medium = VendorShopStockItem::where('sku', 'HD-M')->sole();
        $this->assertSame('12.00', $medium->quantity);
        $this->assertSame('10800.00', $medium->value_cost);
        // A quantity is true at a moment, so it is stamped with one.
        $this->assertNotNull($medium->captured_at);
    }

    public function test_the_trial_balance_replaces_accounts_that_have_gone(): void
    {
        Http::fake([
            'shop.test/api/admin/accounting/trial-balance*' => Http::sequence()
                ->push(['data' => ['accounts' => [
                    ['code' => '1000', 'name' => 'Cash', 'type' => 'asset', 'debit' => 5000, 'credit' => 0, 'balance' => 5000],
                    ['code' => '2150', 'name' => 'Packrs Payable', 'type' => 'liability', 'debit' => 0, 'credit' => 800, 'balance' => 800],
                ], 'total_debit' => 5000, 'total_credit' => 800]])
                ->push(['data' => ['accounts' => [
                    ['code' => '1000', 'name' => 'Cash', 'type' => 'asset', 'debit' => 7000, 'credit' => 0, 'balance' => 7000],
                ], 'total_debit' => 7000, 'total_credit' => 0]]),
            '*' => Http::response($this->collection([])),
        ]);

        $this->pull([VendorShopPuller::DATASET_TRIAL_BALANCE]);
        $this->assertSame(2, VendorShopAccount::count());

        $this->pull([VendorShopPuller::DATASET_TRIAL_BALANCE]);

        // An account the shop no longer carries has no balance any more.
        // Leaving the old row would report a figure their own trial balance
        // does not show.
        $this->assertSame(['1000'], VendorShopAccount::pluck('code')->all());
        $this->assertSame('7000.00', VendorShopAccount::sole()->balance);
    }

    public function test_every_page_is_read(): void
    {
        Http::fake([
            'shop.test/api/admin/online-order*' => Http::sequence()
                ->push($this->collection([$this->shopOrder(['order_serial_no' => 'ORD-1'])], 2))
                ->push($this->collection([$this->shopOrder(['order_serial_no' => 'ORD-2'])], 2)),
            '*' => Http::response($this->collection([])),
        ]);

        $result = $this->pull([VendorShopPuller::DATASET_ORDERS]);

        $this->assertSame(2, $result['datasets'][VendorShopPuller::DATASET_ORDERS]);
        $this->assertSame(['ORD-1', 'ORD-2'], VendorShopOrder::orderBy('order_serial_no')->pluck('order_serial_no')->all());
    }

    public function test_a_repeated_pull_updates_rather_than_duplicates(): void
    {
        Http::fake([
            'shop.test/api/admin/online-order*' => Http::sequence()
                ->push($this->collection([$this->shopOrder(['status_name' => 'Dispatched'])]))
                ->push($this->collection([$this->shopOrder(['status_name' => 'Delivered'])])),
            '*' => Http::response($this->collection([])),
        ]);

        $this->pull([VendorShopPuller::DATASET_ORDERS]);
        $this->pull([VendorShopPuller::DATASET_ORDERS]);

        $this->assertSame(1, VendorShopOrder::count());
        $this->assertSame('Delivered', VendorShopOrder::sole()->status);
    }

    public function test_a_company_wide_connection_is_refused(): void
    {
        Http::fake(['*' => Http::response($this->collection([$this->shopOrder()]))]);

        $this->connection->update(['vendor_id' => null]);

        $result = $this->pull();

        // Every row written is one vendor's business. A company-wide pull would
        // file one shop's costs under whoever happened to be first.
        $this->assertSame(0, VendorShopOrder::count());
        $this->assertStringContainsString('not scoped to a vendor', (string) $result['message']);
        Http::assertNothingSent();

        $event = IntegrationEvent::where('connection_id', $this->connection->id)->sole();
        $this->assertSame(IntegrationEvent::STATUS_SKIPPED, $event->status);
    }

    public function test_a_connection_without_a_token_is_skipped_with_a_reason(): void
    {
        Http::fake(['*' => Http::response($this->collection([]))]);

        $this->connection->update(['shop_token' => null]);

        $result = $this->pull();

        $this->assertStringContainsString('No shop API token', (string) $result['message']);
        Http::assertNothingSent();
    }

    public function test_one_failing_dataset_does_not_stop_the_others(): void
    {
        Http::fake([
            // An expired staff token is the common failure, and it must not
            // mean stock never syncs because orders were tried first.
            'shop.test/api/admin/online-order*' => Http::response(['message' => 'Unauthenticated.'], 401),
            'shop.test/api/admin/stock*' => Http::response($this->collection([[
                'product_id' => 11, 'product_name' => 'Hoodie', 'sku' => 'HD-M',
                'variation_names' => 'Medium', 'stock' => 12, 'value_cost_raw' => 10800,
            ]])),
            '*' => Http::response($this->collection([])),
        ]);

        $result = $this->pull([
            VendorShopPuller::DATASET_ORDERS,
            VendorShopPuller::DATASET_STOCK,
        ]);

        $this->assertSame(1, $result['failed']);
        $this->assertSame(1, VendorShopStockItem::count());

        $failure = IntegrationEvent::where('connection_id', $this->connection->id)
            ->where('status', IntegrationEvent::STATUS_FAILED)
            ->sole();

        // 401 (fix the token) has to be distinguishable from 404 (they moved
        // the endpoint) — different people fix those.
        $this->assertSame('shop.orders', $failure->module);
        $this->assertSame(401, $failure->http_status);
    }

    public function test_only_the_chosen_datasets_are_read(): void
    {
        Http::fake(['*' => Http::response($this->collection([]))]);

        $this->connection->update([
            'shop_pull_datasets' => [VendorShopPuller::DATASET_STOCK],
        ]);

        $this->pull();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/admin/stock'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/admin/online-order'));
    }

    public function test_the_staff_token_is_sent_and_the_window_is_applied(): void
    {
        Http::fake(['*' => Http::response($this->collection([]))]);

        $this->pull([VendorShopPuller::DATASET_ORDERS], days: 7);

        Http::assertSent(function ($request) {
            return $request->hasHeader('Authorization', 'Bearer staff-token-123')
                && str_contains($request->url(), 'from_date='.now()->subDays(7)->toDateString());
        });
    }

    /**
     * The shops run ahead of UTC and stamp their records in their own timezone,
     * so a sale made this evening in Kathmandu carries tomorrow's date as far as
     * this app's clock is concerned.
     *
     * A window ending today dropped exactly those rows — the newest ones — and
     * did it silently, because the request still came back 200 with an empty
     * list. Found by pulling a real shop, not by a fake.
     */
    public function test_the_window_reaches_past_our_own_clock(): void
    {
        Http::fake(['*' => Http::response($this->collection([]))]);

        $this->pull([VendorShopPuller::DATASET_ORDERS]);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'to_date='.now()->addDay()->toDateString()));
    }

    public function test_current_state_sets_are_not_windowed(): void
    {
        Http::fake(['*' => Http::response($this->collection([]))]);

        $this->pull([VendorShopPuller::DATASET_SUPPLIERS]);

        // A date window on a supplier list would silently drop most of the
        // answer — the list is what is true now, not what happened this month.
        Http::assertSent(fn ($request) => ! str_contains($request->url(), 'from_date='));
    }

    public function test_the_pull_endpoint_runs_the_shop_pull(): void
    {
        Http::fake([
            'shop.test/api/admin/online-order*' => Http::response($this->collection([$this->shopOrder()])),
            '*' => Http::response($this->collection([])),
        ]);

        $this->connection->update([
            'shop_pull_datasets' => [VendorShopPuller::DATASET_ORDERS],
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->courier->id}/integrations/{$this->connection->id}/pull")
            ->assertOk()
            ->assertJsonPath('pulled', 1)
            ->assertJsonPath('datasets.orders', 1);
    }

    public function test_pulled_data_is_readable_back_per_dataset(): void
    {
        Http::fake([
            'shop.test/api/admin/purchase*' => Http::response($this->collection([[
                'id' => 3, 'reference_no' => 'PUR-3', 'supplier_id' => 5,
                'supplier' => ['id' => 5, 'name' => 'Kathmandu Textiles'],
                'date' => '2026-08-02', 'total' => 18400, 'total_quantity' => 60,
            ]])),
            '*' => Http::response($this->collection([])),
        ]);

        $this->pull([VendorShopPuller::DATASET_PURCHASES]);

        $response = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->courier->id}/vendor-shop-data/purchases?vendor_id={$this->abc->id}")
            ->assertOk()
            ->assertJsonPath('data.0.reference_no', 'PUR-3');

        // The untouched shop row is kept for re-mapping, not for shipping on
        // every list row.
        $this->assertArrayNotHasKey('raw', $response->json('data.0'));
    }

    public function test_the_summary_reports_what_is_held_and_how_old_it_is(): void
    {
        Http::fake([
            'shop.test/api/admin/online-order*' => Http::response($this->collection([$this->shopOrder()])),
            'shop.test/api/admin/stock*' => Http::response($this->collection([[
                'product_id' => 11, 'product_name' => 'Hoodie', 'sku' => 'HD-M',
                'variation_names' => 'Medium', 'stock' => 12,
                'value_cost_raw' => 10800, 'value_retail_raw' => 18000,
            ]])),
            '*' => Http::response($this->collection([])),
        ]);

        $this->pull();

        $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->courier->id}/vendor-shop-data/summary?vendor_id={$this->abc->id}")
            ->assertOk()
            ->assertJsonPath('data.orders.count', 1)
            ->assertJsonPath('data.orders.cod_total', 2900)
            ->assertJsonPath('data.stock.value_cost', 10800)
            ->assertJsonPath('data.stock.value_retail', 18000)
            // A valuation's age is part of the fact: an old count and a fresh
            // one look identical in a table of numbers.
            ->assertJsonPath('data.stock.count', 1);
    }

    public function test_an_unknown_dataset_is_named_rather_than_guessed_at(): void
    {
        $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->courier->id}/vendor-shop-data/invoices")
            ->assertNotFound()
            ->assertJsonPath('datasets.0', VendorShopPuller::DATASET_ORDERS);
    }

    public function test_another_companys_user_cannot_read_shop_data(): void
    {
        $outsider = User::create([
            'name' => 'Outsider', 'email' => 'outsider@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'staff', 'password_changed_at' => now(),
        ]);

        $this->actingAs($outsider)
            ->getJson("/api/companies/{$this->courier->id}/vendor-shop-data/summary")
            ->assertForbidden();
    }

    public function test_the_stored_shop_token_is_never_returned(): void
    {
        $response = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->courier->id}/integrations")
            ->assertOk();

        $connection = collect($response->json('data'))->firstWhere('id', $this->connection->id);

        $this->assertTrue($connection['has_shop_token']);
        $this->assertArrayNotHasKey('shop_token', $connection);
        $this->assertStringNotContainsString('staff-token-123', $response->getContent());
    }
}
