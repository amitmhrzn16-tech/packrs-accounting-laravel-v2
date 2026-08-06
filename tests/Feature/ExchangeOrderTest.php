<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\ExchangeOrder;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Exchange orders: a rider logs one in the field, the office verifies it.
 */
class ExchangeOrderTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $admin;
    private Staff $rider;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'exo-admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Exchange Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', [], $this->admin);
        $this->admin->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin',
        ]);

        $this->rider = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Rider',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $this->base = "/api/companies/{$this->company->id}";
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_name' => 'Sita Sharma',
            'customer_phone' => '9800000000',
            'customer_address' => 'Baneshwor, Kathmandu',
            'vendor_name' => 'Shoesmandu',
            'notes' => 'Wrong size, exchanging for L',
        ], $overrides);
    }

    public function test_a_rider_logs_an_exchange_and_gets_a_code_back(): void
    {
        Sanctum::actingAs($this->rider, ['*'], 'staff');

        $res = $this->postJson('/api/rider/exchange-orders', $this->payload());

        $res->assertStatus(201);
        $this->assertSame('pending', $res->json('status'));
        // Quotable to the customer immediately, without waiting for verification.
        $this->assertMatchesRegularExpression('/^EXO-[2-9A-HJ-NP-TV-Z]{8}$/', $res->json('code'));
        $this->assertSame($this->company->id, $res->json('company_id'));
        $this->assertSame($this->rider->id, $res->json('staff_id'));
    }

    /** Codes are read aloud and handwritten, so ambiguous glyphs are excluded. */
    public function test_codes_avoid_confusable_characters_and_do_not_collide(): void
    {
        Sanctum::actingAs($this->rider, ['*'], 'staff');

        $codes = [];
        for ($i = 0; $i < 25; $i++) {
            $codes[] = $this->postJson('/api/rider/exchange-orders', $this->payload())->json('code');
        }

        $this->assertCount(25, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertDoesNotMatchRegularExpression('/[01OILU]/', substr($code, 4));
        }
    }

    /** Riders pick from the company's vendor list; the name is taken from it. */
    public function test_picking_a_vendor_links_it_and_uses_its_name(): void
    {
        $vendor = \App\Models\Vendor::create([
            'company_id' => $this->company->id, 'name' => 'Shoesmandu',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        Sanctum::actingAs($this->rider, ['*'], 'staff');

        $res = $this->postJson('/api/rider/exchange-orders', $this->payload([
            'vendor_id' => $vendor->id,
            // Deliberately disagreeing: the picked vendor's real name must win.
            'vendor_name' => 'whatever the field said',
        ]));

        $res->assertStatus(201);
        $this->assertSame($vendor->id, $res->json('vendor_id'));
        $this->assertSame('Shoesmandu', $res->json('vendor_name'));
    }

    /**
     * Some companies have no vendor records at all, and a rider may collect for
     * one not yet on file — so a typed name still works, with no link.
     */
    public function test_a_typed_vendor_is_accepted_without_a_link(): void
    {
        Sanctum::actingAs($this->rider, ['*'], 'staff');

        $res = $this->postJson('/api/rider/exchange-orders', $this->payload([
            'vendor_name' => 'Brand New Shop',
        ]));

        $res->assertStatus(201);
        $this->assertNull($res->json('vendor_id'));
        $this->assertSame('Brand New Shop', $res->json('vendor_name'));
    }

    /** A vendor id from another company must not attach. */
    public function test_a_vendor_from_another_company_is_rejected(): void
    {
        $other = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $foreign = \App\Models\Vendor::create([
            'company_id' => $other->id, 'name' => 'Not Ours',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        Sanctum::actingAs($this->rider, ['*'], 'staff');

        $this->postJson('/api/rider/exchange-orders', $this->payload(['vendor_id' => $foreign->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('vendor_id');
    }

    /** The picker lists only this company's active vendors. */
    public function test_the_rider_vendor_list_is_scoped_and_active_only(): void
    {
        \App\Models\Vendor::create([
            'company_id' => $this->company->id, 'name' => 'Active Vendor',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);
        \App\Models\Vendor::create([
            'company_id' => $this->company->id, 'name' => 'Retired Vendor',
            'is_active' => false, 'created_by' => $this->admin->id,
        ]);

        Sanctum::actingAs($this->rider, ['*'], 'staff');

        $names = collect($this->getJson('/api/rider/vendors')->json('data'))->pluck('name');

        $this->assertTrue($names->contains('Active Vendor'));
        $this->assertFalse($names->contains('Retired Vendor'));
    }

    public function test_required_fields_are_enforced(): void
    {
        Sanctum::actingAs($this->rider, ['*'], 'staff');

        $this->postJson('/api/rider/exchange-orders', ['notes' => 'nothing else'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_name', 'customer_phone', 'customer_address', 'vendor_name']);
    }

    /** A rider sees their own submissions, not a colleague's. */
    public function test_a_rider_only_sees_their_own_entries(): void
    {
        $other = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Other Rider',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
        ExchangeOrder::create($this->payload() + [
            'company_id' => $this->company->id, 'staff_id' => $other->id,
            'code' => 'EXO-AAAAAAAA', 'status' => 'pending',
        ]);

        Sanctum::actingAs($this->rider, ['*'], 'staff');
        $this->postJson('/api/rider/exchange-orders', $this->payload())->assertStatus(201);

        $rows = $this->getJson('/api/rider/exchange-orders')->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame($this->rider->id, $rows[0]['staff_id']);
    }

    public function test_the_company_sees_entries_and_can_verify_one(): void
    {
        Sanctum::actingAs($this->rider, ['*'], 'staff');
        $code = $this->postJson('/api/rider/exchange-orders', $this->payload())->json('code');
        $id = ExchangeOrder::where('code', $code)->firstOrFail()->id;

        Sanctum::actingAs($this->admin);

        $list = $this->getJson("{$this->base}/exchange-orders");
        $list->assertOk();
        $this->assertSame($code, $list->json('data.0.code'));
        $this->assertSame('Ram Rider', $list->json('data.0.staff.name'));

        $this->postJson("{$this->base}/exchange-orders/{$id}/verify", ['review_comment' => 'Checked photo'])
            ->assertOk()
            ->assertJsonPath('status', 'verified');

        $fresh = ExchangeOrder::find($id);
        $this->assertSame($this->admin->id, $fresh->verified_by);
        $this->assertNotNull($fresh->verified_at);
    }

    public function test_an_entry_can_be_rejected_with_a_reason(): void
    {
        $order = ExchangeOrder::create($this->payload() + [
            'company_id' => $this->company->id, 'staff_id' => $this->rider->id,
            'code' => 'EXO-BBBBBBBB', 'status' => 'pending',
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->base}/exchange-orders/{$order->id}/reject", ['review_comment' => 'Photo unreadable'])
            ->assertOk()
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('review_comment', 'Photo unreadable');
    }

    /** Re-verifying would overwrite who checked it and when. */
    public function test_an_already_reviewed_entry_cannot_be_reviewed_again(): void
    {
        $order = ExchangeOrder::create($this->payload() + [
            'company_id' => $this->company->id, 'staff_id' => $this->rider->id,
            'code' => 'EXO-CCCCCCCC', 'status' => 'verified',
            'verified_by' => $this->admin->id, 'verified_at' => now()->subDay(),
        ]);
        $originalAt = $order->verified_at;

        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->base}/exchange-orders/{$order->id}/verify")
            ->assertStatus(422);

        $this->assertEquals($originalAt->timestamp, $order->fresh()->verified_at->timestamp);
    }

    /** Another company's entry must not be reachable or reviewable. */
    public function test_another_companys_entry_is_not_reachable(): void
    {
        $other = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $foreign = ExchangeOrder::create($this->payload() + [
            'company_id' => $other->id, 'staff_id' => null,
            'code' => 'EXO-DDDDDDDD', 'status' => 'pending',
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->base}/exchange-orders/{$foreign->id}/verify")->assertNotFound();
        $this->assertSame('pending', $foreign->fresh()->status);
    }

    public function test_the_list_can_be_filtered_by_status_and_searched(): void
    {
        ExchangeOrder::create($this->payload(['customer_name' => 'Findme Person']) + [
            'company_id' => $this->company->id, 'staff_id' => $this->rider->id,
            'code' => 'EXO-EEEEEEEE', 'status' => 'pending',
        ]);
        ExchangeOrder::create($this->payload() + [
            'company_id' => $this->company->id, 'staff_id' => $this->rider->id,
            'code' => 'EXO-FFFFFFFF', 'status' => 'verified',
        ]);

        Sanctum::actingAs($this->admin);

        $this->assertCount(1, $this->getJson("{$this->base}/exchange-orders?status=pending")->json('data'));
        $this->assertSame(
            'EXO-EEEEEEEE',
            $this->getJson("{$this->base}/exchange-orders?search=Findme")->json('data.0.code'),
        );
    }

    public function test_entries_can_be_filtered_by_vendor_rider_and_date(): void
    {
        $otherRider = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Shyam Rider',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $mine = ExchangeOrder::create($this->payload(['vendor_name' => 'Shoesmandu']) + [
            'company_id' => $this->company->id, 'staff_id' => $this->rider->id,
            'code' => 'EXO-VENDOR01', 'status' => 'pending',
        ]);
        $mine->forceFill(['created_at' => '2026-07-10 10:00:00'])->save();

        $theirs = ExchangeOrder::create($this->payload(['vendor_name' => 'Zurifemme']) + [
            'company_id' => $this->company->id, 'staff_id' => $otherRider->id,
            'code' => 'EXO-VENDOR02', 'status' => 'pending',
        ]);
        $theirs->forceFill(['created_at' => '2026-08-01 10:00:00'])->save();

        Sanctum::actingAs($this->admin);

        // Vendor — by name, so entries whose vendor wasn't on file still filter.
        $byVendor = $this->getJson("{$this->base}/exchange-orders?vendor=Shoesmandu")->json('data');
        $this->assertCount(1, $byVendor);
        $this->assertSame('EXO-VENDOR01', $byVendor[0]['code']);

        // Rider
        $byRider = $this->getJson("{$this->base}/exchange-orders?staff_id={$otherRider->id}")->json('data');
        $this->assertCount(1, $byRider);
        $this->assertSame('EXO-VENDOR02', $byRider[0]['code']);

        // Date range
        $byDate = $this->getJson("{$this->base}/exchange-orders?from=2026-07-01&to=2026-07-31")->json('data');
        $this->assertCount(1, $byDate);
        $this->assertSame('EXO-VENDOR01', $byDate[0]['code']);

        // Combined, matching nothing
        $this->assertCount(0, $this->getJson(
            "{$this->base}/exchange-orders?vendor=Shoesmandu&staff_id={$otherRider->id}"
        )->json('data'));
    }

    /**
     * Filter options come from the entries, not the vendor and staff modules —
     * those are switched off on several companies, and listing 686 vendors when
     * four have been used would be worse than listing the four.
     */
    public function test_filter_options_list_only_what_has_been_used(): void
    {
        $unusedVendor = \App\Models\Vendor::create([
            'company_id' => $this->company->id, 'name' => 'Never Used Vendor',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        ExchangeOrder::create($this->payload(['vendor_name' => 'Shoesmandu']) + [
            'company_id' => $this->company->id, 'staff_id' => $this->rider->id,
            'code' => 'EXO-OPTIONS1', 'status' => 'pending',
        ]);

        Sanctum::actingAs($this->admin);

        $res = $this->getJson("{$this->base}/exchange-orders/filters");
        $res->assertOk();

        $this->assertSame(['Shoesmandu'], $res->json('vendors'));
        $this->assertSame($unusedVendor->name, 'Never Used Vendor');
        $this->assertNotContains('Never Used Vendor', $res->json('vendors'));

        $riders = collect($res->json('riders'));
        $this->assertCount(1, $riders);
        $this->assertSame('Ram Rider', $riders[0]['name']);
    }

    /** The company view is gated by the module like every other feature. */
    public function test_the_list_is_gated_by_the_module(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson("{$this->base}/exchange-orders")->assertOk();

        $this->putJson("{$this->base}/modules/exchange_orders", ['enabled' => false])->assertOk();

        $this->getJson("{$this->base}/exchange-orders")->assertNotFound();
    }
}
