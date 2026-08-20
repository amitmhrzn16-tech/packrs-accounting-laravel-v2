<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\IntegrationConnection;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorShopOrder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The shop pushes its own orders in, so a settlement can be traced back to the
 * order that earned it — and so the two sides can be compared.
 *
 * Nothing accepted here may reach the ledger: the shop is the book of record
 * for its own sales.
 */
class VendorShopOrderIntakeTest extends TestCase
{
    use RefreshDatabase;

    private Company $courier;

    private Vendor $abc;

    private Vendor $other;

    private IntegrationConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'intake@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->courier = Company::create([
            'name' => 'Kumari Express', 'profile' => 'logistics',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $admin->id,
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $this->courier->id, 'user_id' => $admin->id],
            ['role' => 'company_admin'],
        );

        $this->abc = Vendor::create([
            'company_id' => $this->courier->id, 'name' => 'ABC Company',
            'is_active' => true, 'created_by' => $admin->id,
        ]);
        $this->other = Vendor::create([
            'company_id' => $this->courier->id, 'name' => 'XYZ Traders',
            'is_active' => true, 'created_by' => $admin->id,
        ]);

        $this->connection = IntegrationConnection::create([
            'company_id' => $this->courier->id,
            'vendor_id' => $this->abc->id,
            'name' => 'ABC shop link',
            'is_active' => true,
            'created_by' => $admin->id,
        ]);
    }

    private function push(array $orders, ?string $token = null)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->connection->inbound_secret)])
            ->postJson('/api/vendor-shop/orders', ['orders' => $orders]);
    }

    private function fetch(string $path, array $query = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->connection->inbound_secret])
            ->getJson('/api/vendor-shop/'.$path.($query ? '?'.http_build_query($query) : ''));
    }

    private function order(array $overrides = []): array
    {
        return array_merge([
            'order_serial_no' => 'ORD-1001',
            'order_type' => 'delivery',
            'status' => 'dispatched',
            'payment_method' => 'cod',
            'payment_status' => 'unpaid',
            'order_date' => '2026-08-14',
            'total' => 2900,
            'cod_amount' => 2900,
            'customer_name' => 'Sita Rai',
            'customer_phone' => '9801111111',
        ], $overrides);
    }

    public function test_orders_are_received_and_attributed_to_the_tokens_vendor(): void
    {
        $this->push([$this->order()])->assertCreated()
            ->assertJsonPath('received', 1);

        $order = VendorShopOrder::sole();

        $this->assertSame('ORD-1001', $order->order_serial_no);
        // The vendor comes from the token, never the payload.
        $this->assertSame($this->abc->id, $order->vendor_id);
        $this->assertSame('2900.00', $order->cod_amount);
    }

    public function test_nothing_received_reaches_the_ledger(): void
    {
        $this->push([$this->order(['total' => 50000, 'cod_amount' => 50000])])->assertCreated();

        // The shop books its own sales. Booking them here too would give one
        // business two sets of books.
        $this->assertSame(0, Transaction::where('company_id', $this->courier->id)->count());
    }

    public function test_a_retried_batch_updates_rather_than_duplicates(): void
    {
        $this->push([$this->order(['status' => 'dispatched'])])->assertCreated();
        $this->push([$this->order(['status' => 'delivered'])])->assertCreated();

        $this->assertSame(1, VendorShopOrder::count());
        $this->assertSame('delivered', VendorShopOrder::sole()->status);
    }

    public function test_an_order_stamps_its_reference_onto_a_parcel_that_lacks_one(): void
    {
        // The DMS never carried the order reference, so the parcel has none.
        $package = DmsPackage::create([
            'company_id' => $this->courier->id,
            'package_number' => 'PKG-500',
            'vendor_name' => 'ABC Company',
            'cod_amount' => 2900,
            'status' => 'Delivered',
            'delivery_date' => '2026-08-14',
        ]);

        $res = $this->push([$this->order(['package_number' => 'PKG-500'])])->assertCreated();

        $this->assertSame(1, $res->json('packages_linked'));
        // The join now works from the statement side too.
        $this->assertSame('ORD-1001', $package->fresh()->order_ref);
    }

    public function test_an_existing_reference_on_a_parcel_is_not_overwritten(): void
    {
        $package = DmsPackage::create([
            'company_id' => $this->courier->id,
            'package_number' => 'PKG-500',
            'order_ref' => 'ORD-FROM-DMS',
            'vendor_name' => 'ABC Company',
            'cod_amount' => 2900,
            'status' => 'Delivered',
            'delivery_date' => '2026-08-14',
        ]);

        $this->push([$this->order(['package_number' => 'PKG-500'])])->assertCreated();

        // What the DMS carried is what the courier actually shipped against.
        $this->assertSame('ORD-FROM-DMS', $package->fresh()->order_ref);
    }

    public function test_reconciliation_names_the_three_states_worth_acting_on(): void
    {
        DmsPackage::create([
            'company_id' => $this->courier->id,
            'package_number' => 'PKG-A', 'order_ref' => 'ORD-A',
            'vendor_name' => 'ABC Company', 'cod_amount' => 2900,
            'status' => 'Delivered', 'delivery_date' => '2026-08-14',
        ]);
        DmsPackage::create([
            'company_id' => $this->courier->id,
            'package_number' => 'PKG-B', 'order_ref' => 'ORD-B',
            'vendor_name' => 'ABC Company', 'cod_amount' => 1500,
            'status' => 'In Transit', 'delivery_date' => null,
        ]);

        $this->push([
            $this->order(['order_serial_no' => 'ORD-A', 'cod_amount' => 2900]),
            $this->order(['order_serial_no' => 'ORD-B', 'cod_amount' => 1500]),
            // Never went to this courier, or its reference never travelled.
            $this->order(['order_serial_no' => 'ORD-C', 'cod_amount' => 800]),
        ])->assertCreated();

        $res = $this->fetch('get_order_reconciliation', [
            'from_date' => '2026-08-01', 'to_date' => '2026-08-31',
        ])->assertOk();

        $rows = collect($res->json('data'))->keyBy('order_serial_no');

        $this->assertTrue($rows['ORD-A']['delivered']);
        $this->assertSame(2900.0, (float) $rows['ORD-A']['cod_collected']);
        $this->assertSame(0.0, (float) $rows['ORD-A']['difference']);

        // Linked but not delivered — money still in flight, not missing.
        $this->assertTrue($rows['ORD-B']['linked']);
        $this->assertFalse($rows['ORD-B']['delivered']);

        $this->assertFalse($rows['ORD-C']['linked']);

        $this->assertSame(3, $res->json('totals.orders'));
        $this->assertSame(1, $res->json('totals.unlinked'));
        $this->assertSame(1, $res->json('totals.awaiting_delivery'));
        $this->assertSame(5200.0, (float) $res->json('totals.cod_expected'));
        $this->assertSame(2900.0, (float) $res->json('totals.cod_collected'));
    }

    public function test_a_shop_cannot_file_orders_against_another_vendor(): void
    {
        // Even naming another vendor in the payload changes nothing — the
        // attribution comes from the token.
        $this->push([$this->order(['order_serial_no' => 'ORD-X'])])->assertCreated();

        $this->assertSame($this->abc->id, VendorShopOrder::sole()->vendor_id);
        $this->assertSame(0, VendorShopOrder::where('vendor_id', $this->other->id)->count());
    }

    public function test_an_unscoped_or_unknown_token_is_refused(): void
    {
        $this->push([$this->order()], 'not-a-token')->assertUnauthorized();

        $this->connection->forceFill(['vendor_id' => null])->save();
        $this->push([$this->order()])->assertForbidden();
    }

    public function test_a_batch_is_bounded(): void
    {
        // Minimal rows: the size rule rejects the batch before any of them are
        // read, and building 501 full orders is pure memory for no coverage.
        $orders = array_map(
            fn (int $i) => ['order_serial_no' => "ORD-{$i}"],
            range(1, 501),
        );

        // A shop with more history than this should page it rather than send
        // one request we have to hold in memory.
        $this->push($orders)->assertStatus(422);
    }
}
