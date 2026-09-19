<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\ExchangeOrder;
use App\Models\IntegrationConnection;
use App\Models\Staff;
use App\Models\User;
use App\Models\Vendor;
use Carbon\Carbon;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The API a vendor's shop system calls to pull its settlement statements.
 *
 * The shop already ships the client for this (PackrsClient / remittance import),
 * so the shape below is a contract, not a preference — these tests pin the key
 * names its importer reads first.
 */
class VendorShopApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $courier;

    private Vendor $abc;

    private Vendor $other;

    private IntegrationConnection $connection;

    private string $date = '2026-08-14';

    protected function setUp(): void
    {
        parent::setUp();

        // Every fixture below is dated in August 2026, and the statements
        // endpoint defaults to the last 31 days when the caller names no
        // range. Without a fixed clock these tests passed only while the suite
        // was run within a month of those dates and then began failing on a
        // date nobody changed anything on. Laravel resets this in tearDown().
        Carbon::setTestNow('2026-08-31 12:00:00');

        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'shopapi@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->courier = Company::create([
            'name' => 'Kumari Express',
            'profile' => 'logistics',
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

        // One settled statement for ABC, and its packages.
        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => $this->date,
            'collection_amount' => 12200,
            'commission' => 610,
            'total_cod_payment' => 11590,
            'payment_method' => 'bank',
            'reference_no' => 'KUM-2026-08-14-abc',
            'status' => 'completed',
            'created_by' => $admin->id,
        ]);

        foreach ([['PKG-1', 7000, 100], ['PKG-2', 5200, 150]] as [$no, $cod, $fee]) {
            DmsPackage::create([
                'company_id' => $this->courier->id,
                'package_number' => $no,
                // The shop's own order number, carried on the parcel.
                'order_ref' => 'ORD-'.substr($no, 4),
                'vendor_name' => 'ABC Company',
                'customer_name' => 'Sita Rai',
                'cod_amount' => $cod,
                'delivery_charge' => $fee,
                'status' => 'Delivered',
                'delivery_date' => $this->date,
            ]);
        }
    }

    private function pull(string $path, ?string $token = null, array $query = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->connection->inbound_secret)])
            ->getJson('/api/vendor-shop/'.$path.($query ? '?'.http_build_query($query) : ''));
    }

    /**
     * The vendor link must be visible and settable through the app. It was
     * neither: `present()` dropped vendor_id and `rules()` rejected it, so a
     * live shop token showed in the UI with no sign of whose data it could
     * read — indistinguishable from an unlinked one.
     */
    public function test_a_connection_can_be_scoped_to_a_vendor_through_the_api(): void
    {
        $admin = User::where('email', 'shopapi@example.test')->firstOrFail();
        Sanctum::actingAs($admin);
        app()->instance('currentCompany', $this->courier);
        setPermissionsTeamId($this->courier->id);

        $created = $this->postJson("/api/companies/{$this->courier->id}/integrations", [
            'name' => 'ABC shop',
            'vendor_id' => $this->abc->id,
            'is_active' => true,
        ])->assertCreated();

        $this->assertSame($this->abc->id, $created->json('vendor_id'));
        $this->assertSame('ABC Company', $created->json('vendor_name'));

        // And it comes back on the list, so the UI can show what it is linked to.
        $row = collect($this->getJson("/api/companies/{$this->courier->id}/integrations")->json('data'))
            ->firstWhere('name', 'ABC shop');
        $this->assertSame('ABC Company', $row['vendor_name']);
    }

    public function test_a_vendor_from_another_company_cannot_be_linked(): void
    {
        $admin = User::where('email', 'shopapi@example.test')->firstOrFail();
        Sanctum::actingAs($admin);
        app()->instance('currentCompany', $this->courier);
        setPermissionsTeamId($this->courier->id);

        $otherCompany = Company::create([
            'name' => 'Other Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $admin->id,
        ]);
        $foreign = Vendor::create([
            'company_id' => $otherCompany->id, 'name' => 'Not Ours',
            'is_active' => true, 'created_by' => $admin->id,
        ]);

        // Otherwise a courier could mint a token reading another courier's
        // vendor's money.
        $this->postJson("/api/companies/{$this->courier->id}/integrations", [
            'name' => 'Bad link',
            'vendor_id' => $foreign->id,
        ])->assertStatus(422);
    }

    public function test_the_token_identifies_the_vendor(): void
    {
        $res = $this->pull('get_user_details_by_access_token')->assertOk();

        $this->assertTrue($res->json('status'));
        $this->assertSame('ABC Company', $res->json('data.vendor_name'));
        $this->assertSame('Kumari Express', $res->json('data.courier'));
    }

    public function test_statements_carry_the_keys_the_shop_importer_reads(): void
    {
        $res = $this->pull('get_payment_statements', null, [
            'from_date' => '2026-08-01', 'to_date' => '2026-08-31',
        ])->assertOk();

        $this->assertCount(1, $res->json('data'));

        $s = $res->json('data.0');
        $this->assertSame('KUM-2026-08-14-abc', $s['reference']);
        $this->assertSame($this->date, $s['date']);
        $this->assertSame(12200.0, (float) $s['gross_amount']);
        $this->assertSame(610.0, (float) $s['total_charge']);
        $this->assertSame(11590.0, (float) $s['net_amount']);

        // Lines are the delivered packages behind the settlement.
        $this->assertCount(2, $s['items']);
        $this->assertSame('PKG-1', $s['items'][0]['package_id']);
        // The join back to the shop's order — null on every line before this.
        $this->assertSame('ORD-1', $s['items'][0]['ref_id']);
        $this->assertSame('ORD-1', $s['items'][0]['order_serial_no']);
        $this->assertSame(7000.0, (float) $s['items'][0]['package_amount']);
        $this->assertSame(100.0, (float) $s['items'][0]['delivery_charge']);
    }

    public function test_every_settlement_carries_a_sequential_invoice_number(): void
    {
        $s = $this->pull('get_payment_statements')->json('data.0');

        // Quotable, stable, and per-company sequential — unlike reference_no,
        // which is free text.
        $this->assertMatchesRegularExpression('/^CO-\d{4}-\d{5}$/', $s['invoice_no']);
        $this->assertSame($s['invoice_no'], $s['invoice_number']);

        $second = CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => $this->date,
            'collection_amount' => 500,
            'total_cod_payment' => 500,
            'reference_no' => 'KUM-2',
            'status' => 'completed',
            'created_by' => $this->courier->created_by_id,
        ]);

        // Runs on from the first rather than restarting or colliding.
        $this->assertNotSame($s['invoice_no'], $second->fresh()->invoice_no);
        $this->assertGreaterThan(
            (int) substr($s['invoice_no'], -5),
            (int) substr($second->fresh()->invoice_no, -5),
        );
    }

    public function test_the_daily_summary_reconciles_packages_against_settlements(): void
    {
        $res = $this->pull('get_daily_summary', null, [
            'from_date' => '2026-08-01', 'to_date' => '2026-08-31',
        ])->assertOk();

        $day = collect($res->json('data'))->firstWhere('date', $this->date);

        $this->assertNotNull($day, 'expected a row for the delivery date');
        $this->assertSame(2, $day['cod_packages']);
        $this->assertSame(12200.0, (float) $day['cod_total']);
        $this->assertSame(250.0, (float) $day['delivery_charges']);

        // Settled exactly, so nothing is outstanding for that day.
        $this->assertSame(12200.0, (float) $day['settled_amount']);
        $this->assertSame(0.0, (float) $day['unsettled']);
        $this->assertTrue($day['matched']);
        $this->assertNotEmpty($day['invoice_numbers']);
    }

    public function test_an_unsettled_day_is_visible_as_a_gap(): void
    {
        // Delivered, but no cashout covers it.
        DmsPackage::create([
            'company_id' => $this->courier->id,
            'package_number' => 'PKG-99',
            'vendor_name' => 'ABC Company',
            'cod_amount' => 3000,
            'delivery_charge' => 120,
            'status' => 'Delivered',
            'delivery_date' => '2026-08-20',
        ]);

        $day = collect($this->pull('get_daily_summary', null, [
            'from_date' => '2026-08-01', 'to_date' => '2026-08-31',
        ])->json('data'))->firstWhere('date', '2026-08-20');

        $this->assertSame(3000.0, (float) $day['cod_total']);
        $this->assertSame(0.0, (float) $day['settled_amount']);
        // Money collected that nobody has paid over — the point of the endpoint.
        $this->assertSame(3000.0, (float) $day['unsettled']);
        $this->assertFalse($day['matched']);
    }

    public function test_packages_added_counts_the_day_they_were_booked(): void
    {
        DmsPackage::create([
            'company_id' => $this->courier->id,
            'package_number' => 'PKG-NEW',
            'vendor_name' => 'ABC Company',
            'cod_amount' => 800,
            'status' => 'In Transit',
            'created_date' => '2026-08-19',
            'delivery_date' => null,
        ]);

        $day = collect($this->pull('get_daily_summary', null, [
            'from_date' => '2026-08-01', 'to_date' => '2026-08-31',
        ])->json('data'))->firstWhere('date', '2026-08-19');

        // Handed over that day, not delivered — counted as added, not as COD.
        $this->assertSame(1, $day['packages_added']);
        $this->assertSame(0, $day['cod_packages']);
        $this->assertSame(0.0, (float) $day['cod_total']);
    }

    /** @return array{0: Staff, 1: User} */
    private function riderAndChecker(): array
    {
        $rider = Staff::create([
            'company_id' => $this->courier->id,
            'name' => 'Ram Bahadur',
            'phone' => '9805555555',
            'position' => 'rider',
            'is_active' => true,
            'created_by' => $this->courier->created_by_id,
        ]);

        return [$rider, User::find($this->courier->created_by_id)];
    }

    public function test_exchange_orders_carry_the_rider_and_who_verified_them(): void
    {
        [$rider, $checker] = $this->riderAndChecker();

        ExchangeOrder::create([
            'company_id' => $this->courier->id,
            'code' => 'EXO-VERIFIED',
            'vendor_id' => $this->abc->id,
            'vendor_name' => 'ABC Company',
            'staff_id' => $rider->id,
            'customer_name' => 'Sita Rai',
            'customer_phone' => '9801111111',
            'customer_address' => 'Baneshwor',
            'status' => 'completed',
            'verified_by' => $checker->id,
            'verified_at' => now(),
            'review_comment' => 'Goods checked back in',
        ]);

        $row = collect($this->pull('get_exchange_orders')->assertOk()->json('data'))
            ->firstWhere('code', 'EXO-VERIFIED');

        // The rider data the shop matches its own return record against.
        $this->assertSame('Ram Bahadur', $row['rider_name']);
        $this->assertSame('9805555555', $row['rider_phone']);

        $this->assertTrue($row['verified']);
        $this->assertSame($checker->name, $row['verified_by']);
        $this->assertSame('Goods checked back in', $row['review_comment']);
    }

    public function test_unverified_exchanges_are_withheld_unless_asked_for(): void
    {
        [$rider] = $this->riderAndChecker();

        ExchangeOrder::create([
            'company_id' => $this->courier->id,
            'code' => 'EXO-CLAIMED',
            'vendor_id' => $this->abc->id,
            'vendor_name' => 'ABC Company',
            'staff_id' => $rider->id,
            'customer_name' => 'Sita Rai',
            'customer_phone' => '9801111111',
            'customer_address' => 'Baneshwor',
            'status' => 'pending',
        ]);

        $res = $this->pull('get_exchange_orders')->assertOk();

        // A rider's unchecked claim must not reach a shop that would reverse a
        // perfectly good sale on the strength of it.
        $this->assertTrue($res->json('verified_only'));
        $this->assertNotContains('EXO-CLAIMED', collect($res->json('data'))->pluck('code'));

        $all = $this->pull('get_exchange_orders', null, ['include_unverified' => 1])->assertOk();
        $claimed = collect($all->json('data'))->firstWhere('code', 'EXO-CLAIMED');

        $this->assertNotNull($claimed);
        $this->assertFalse($claimed['verified']);
    }

    public function test_exchange_orders_can_be_narrowed_to_one_rider(): void
    {
        [$ram] = $this->riderAndChecker();

        $sita = Staff::create([
            'company_id' => $this->courier->id, 'name' => 'Sita Gurung',
            'position' => 'rider', 'is_active' => true,
            'created_by' => $this->courier->created_by_id,
        ]);

        foreach ([[$ram, 'EXO-RAM'], [$sita, 'EXO-SITA']] as [$staff, $code]) {
            ExchangeOrder::create([
                'company_id' => $this->courier->id,
                'code' => $code,
                'vendor_id' => $this->abc->id,
                'vendor_name' => 'ABC Company',
                'staff_id' => $staff->id,
                'customer_name' => 'Sita Rai',
                'customer_phone' => '9801111111',
                'customer_address' => 'Baneshwor',
                'status' => 'completed',
                'verified_at' => now(),
            ]);
        }

        $codes = collect($this->pull('get_exchange_orders', null, ['rider' => 'Ram Bahadur'])
            ->json('data'))->pluck('code');

        $this->assertContains('EXO-RAM', $codes);
        $this->assertNotContains('EXO-SITA', $codes);
    }

    public function test_cod_cashouts_show_paid_and_queued_separately(): void
    {
        // A draft alongside the settled one from setUp.
        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => $this->date,
            'collection_amount' => 4000,
            'reference_no' => 'DRAFT-2',
            'status' => 'pending',
            'created_by' => $this->courier->created_by_id,
        ]);

        $res = $this->pull('get_cod_cashouts', null, [
            'from_date' => '2026-08-01', 'to_date' => '2026-08-31',
        ])->assertOk();

        // Unlike the remittance feed, this shows the whole picture.
        $this->assertCount(2, $res->json('data'));
        $this->assertSame(16200.0, (float) $res->json('totals.collected'));
        $this->assertSame(11590.0, (float) $res->json('totals.paid_out'));
        $this->assertSame(4000.0, (float) $res->json('totals.awaiting_payment'));
    }

    public function test_exchange_orders_are_scoped_to_the_vendor(): void
    {
        ExchangeOrder::create([
            'company_id' => $this->courier->id,
            'code' => 'EX-1',
            'vendor_id' => $this->abc->id,
            'vendor_name' => 'ABC Company',
            'customer_name' => 'Sita Rai',
            'customer_phone' => '9801111111',
            'customer_address' => 'Baneshwor',
            'status' => 'pending',
            'verified_at' => now(),
        ]);
        ExchangeOrder::create([
            'company_id' => $this->courier->id,
            'code' => 'EX-2',
            'vendor_id' => $this->other->id,
            'vendor_name' => 'XYZ Traders',
            'customer_name' => 'Someone Else',
            'customer_phone' => '9802222222',
            'customer_address' => 'Patan',
            'status' => 'pending',
            'verified_at' => now(),
        ]);

        $codes = collect($this->pull('get_exchange_orders')->assertOk()->json('data'))->pluck('code');

        $this->assertContains('EX-1', $codes);
        $this->assertNotContains('EX-2', $codes);
    }

    public function test_a_single_statement_is_fetched_by_reference(): void
    {
        $res = $this->pull('get_payment_statement/KUM-2026-08-14-abc')->assertOk();

        $this->assertSame('KUM-2026-08-14-abc', $res->json('data.reference'));
        $this->assertCount(2, $res->json('data.items'));
    }

    public function test_a_draft_cashout_is_not_a_statement(): void
    {
        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => $this->date,
            'collection_amount' => 9999,
            'reference_no' => 'DRAFT-1',
            'status' => 'pending',
            'created_by' => $this->courier->created_by_id,
        ]);

        $refs = collect($this->pull('get_payment_statements')->json('data'))->pluck('reference');

        // A draft is a plan, not money — a shop booking it would record a
        // payment nobody made.
        $this->assertNotContains('DRAFT-1', $refs);
    }

    public function test_a_vendor_cannot_see_another_vendors_money(): void
    {
        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'XYZ Traders',
            'date' => $this->date,
            'collection_amount' => 50000,
            'total_cod_payment' => 50000,
            'reference_no' => 'KUM-XYZ-1',
            'status' => 'completed',
            'created_by' => $this->courier->created_by_id,
        ]);

        $refs = collect($this->pull('get_payment_statements')->json('data'))->pluck('reference');
        $this->assertNotContains('KUM-XYZ-1', $refs);

        // And not by guessing the reference either — same answer as not found.
        $this->pull('get_payment_statement/KUM-XYZ-1')->assertNotFound();
    }

    public function test_an_unknown_or_inactive_token_is_refused(): void
    {
        $this->pull('get_payment_statements', 'not-a-real-token')->assertUnauthorized();

        $this->connection->update(['is_active' => false]);
        // Same 401 as an unknown token, so live connections can't be enumerated.
        $this->pull('get_payment_statements')->assertUnauthorized();
    }

    public function test_a_missing_token_is_refused(): void
    {
        $this->getJson('/api/vendor-shop/get_payment_statements')->assertUnauthorized();
    }

    public function test_a_company_wide_token_cannot_read_vendor_money(): void
    {
        $this->connection->forceFill(['vendor_id' => null])->save();

        // Every response here is one vendor's money; there is no safe default
        // for "which vendor", so an unscoped token is refused outright.
        $this->pull('get_payment_statements')->assertForbidden();
    }

    public function test_the_default_window_is_recent_rather_than_everything(): void
    {
        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => '2020-01-01',
            'collection_amount' => 100,
            'total_cod_payment' => 100,
            'reference_no' => 'ANCIENT-1',
            'status' => 'completed',
            'created_by' => $this->courier->created_by_id,
        ]);

        $refs = collect($this->pull('get_payment_statements')->json('data'))->pluck('reference');
        $this->assertNotContains('ANCIENT-1', $refs);

        // Still reachable when asked for explicitly.
        $explicit = collect($this->pull('get_payment_statements', null, [
            'from_date' => '2019-01-01', 'to_date' => '2026-12-31',
        ])->json('data'))->pluck('reference');
        $this->assertContains('ANCIENT-1', $explicit);
    }
}
