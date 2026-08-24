<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The inventory endpoints shipped without a frontend and without coverage.
 * These pin the paths the Inventory page actually calls: items CRUD,
 * warehouses, stock adjustments, movements, and the valuation report.
 */
class InventoryApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Inv Owner', 'email' => 'inv-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Inventory Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['inventory'], $this->user,
        );
        $this->user->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        Sanctum::actingAs($this->user);
        $this->base = "/api/companies/{$this->company->id}";
    }

    public function test_item_can_be_created_listed_and_updated(): void
    {
        $res = $this->postJson("{$this->base}/items", [
            'code' => 'ITM-001',
            'name' => 'Packing box',
            'type' => 'inventory',
            'unit_of_measure' => 'pcs',
            'reorder_level' => 50,
        ]);
        $res->assertStatus(201);
        $itemId = $res->json('id');

        $list = $this->getJson("{$this->base}/items");
        $list->assertOk();
        $this->assertSame('ITM-001', $list->json('data.0.code'));

        $this->putJson("{$this->base}/items/{$itemId}", [
            'code' => 'ITM-001',
            'name' => 'Packing box (large)',
            'type' => 'inventory',
        ])->assertOk();

        $this->assertDatabaseHas('items', [
            'id' => $itemId, 'name' => 'Packing box (large)',
        ]);
    }

    public function test_duplicate_item_code_is_rejected(): void
    {
        $payload = ['code' => 'DUP-1', 'name' => 'First', 'type' => 'inventory'];
        $this->postJson("{$this->base}/items", $payload)->assertStatus(201);
        $this->postJson("{$this->base}/items", $payload + ['name' => 'Second'])
            ->assertStatus(422);
    }

    public function test_warehouse_can_be_created_and_listed(): void
    {
        $this->postJson("{$this->base}/warehouses", [
            'code' => 'WH-1', 'name' => 'Main store', 'is_default' => true,
        ])->assertStatus(201);

        $res = $this->getJson("{$this->base}/warehouses");
        $res->assertOk();
        $this->assertSame('Main store', $res->json('data.0.name'));
    }

    /**
     * The page's core flow: inbound adjustment raises stock, the movement is
     * listed, and the valuation picks it up at weighted average cost.
     */
    public function test_inbound_adjustment_moves_stock_and_shows_in_valuation(): void
    {
        $itemId = $this->postJson("{$this->base}/items", [
            'code' => 'ITM-VAL', 'name' => 'Courier bag', 'type' => 'inventory',
        ])->json('id');

        $this->postJson("{$this->base}/stock-adjustments", [
            'item_id' => $itemId,
            'direction' => 'inbound',
            'qty' => 10,
            'unit_cost' => 25,
            'date' => now()->toDateString(),
            'memo' => 'Opening stock',
        ])->assertSuccessful();

        $movements = $this->getJson("{$this->base}/stock-movements");
        $movements->assertOk();
        $this->assertSame(1, $movements->json('total'));

        $valuation = $this->getJson("{$this->base}/reports/stock-valuation");
        $valuation->assertOk();
        $this->assertSame('ITM-VAL', $valuation->json('lines.0.code'));
        $this->assertSame(10.0, (float) $valuation->json('lines.0.qty_on_hand'));
        $this->assertSame(250.0, (float) $valuation->json('total_value'));
    }

    public function test_outbound_adjustment_reduces_stock(): void
    {
        $itemId = $this->postJson("{$this->base}/items", [
            'code' => 'ITM-OUT', 'name' => 'Tape roll', 'type' => 'inventory',
        ])->json('id');

        $this->postJson("{$this->base}/stock-adjustments", [
            'item_id' => $itemId, 'direction' => 'inbound', 'qty' => 10,
            'unit_cost' => 5, 'date' => now()->toDateString(),
        ])->assertSuccessful();

        $this->postJson("{$this->base}/stock-adjustments", [
            'item_id' => $itemId, 'direction' => 'outbound', 'qty' => 4,
            'date' => now()->toDateString(),
        ])->assertSuccessful();

        $valuation = $this->getJson("{$this->base}/reports/stock-valuation");
        $this->assertSame(6.0, (float) $valuation->json('lines.0.qty_on_hand'));
    }

    /**
     * The API refuses to delete an item that already has movements and tells
     * you to deactivate instead — the page surfaces that message verbatim.
     */
    public function test_item_with_movements_cannot_be_deleted(): void
    {
        $itemId = $this->postJson("{$this->base}/items", [
            'code' => 'ITM-DEL', 'name' => 'Sticker', 'type' => 'inventory',
        ])->json('id');

        $this->deleteJson("{$this->base}/items/{$itemId}")->assertOk();

        $keepId = $this->postJson("{$this->base}/items", [
            'code' => 'ITM-KEEP', 'name' => 'Label', 'type' => 'inventory',
        ])->json('id');

        $this->postJson("{$this->base}/stock-adjustments", [
            'item_id' => $keepId, 'direction' => 'inbound', 'qty' => 1,
            'unit_cost' => 1, 'date' => now()->toDateString(),
        ])->assertSuccessful();

        $this->deleteJson("{$this->base}/items/{$keepId}")
            ->assertStatus(422)
            ->assertJsonPath('error', 'Item has stock movements; deactivate instead.');
    }

    /**
     * Regression: postStockJournal() returned 0 (not null) when there was no
     * inventory account to post against, and that 0 was written straight into
     * journal_entry_id — blowing up on the foreign key and 422-ing every single
     * adjustment. The movement must still be recorded, just without a journal
     * entry attached.
     */
    public function test_adjustment_succeeds_when_no_journal_entry_can_be_posted(): void
    {
        $itemId = $this->postJson("{$this->base}/items", [
            'code' => 'ITM-NOJE', 'name' => 'Untracked', 'type' => 'inventory',
        ])->json('id');

        // Zero unit cost => nothing to post, so the JE is skipped.
        $this->postJson("{$this->base}/stock-adjustments", [
            'item_id' => $itemId, 'direction' => 'inbound', 'qty' => 3,
            'unit_cost' => 0, 'date' => now()->toDateString(),
            'post_journal' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $itemId,
            'journal_entry_id' => null,
        ]);

        $valuation = $this->getJson("{$this->base}/reports/stock-valuation");
        $this->assertSame(3.0, (float) $valuation->json('lines.0.qty_on_hand'));
    }

    /** The whole page must disappear when the company switches inventory off. */
    public function test_endpoints_are_gated_by_the_inventory_module(): void
    {
        $this->getJson("{$this->base}/items")->assertOk();

        $this->putJson("{$this->base}/modules/inventory", ['enabled' => false])->assertOk();

        $this->getJson("{$this->base}/items")->assertNotFound();
        $this->getJson("{$this->base}/warehouses")->assertNotFound();
        $this->getJson("{$this->base}/stock-movements")->assertNotFound();
        $this->getJson("{$this->base}/reports/stock-valuation")->assertNotFound();

        // And the sidebar link goes with it.
        $this->assertArrayNotHasKey(
            'inventory',
            $this->getJson("{$this->base}/my-features")->json('modules'),
        );
    }
}
