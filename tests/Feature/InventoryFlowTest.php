<?php

namespace Tests\Feature;

use App\Exceptions\Accounting\PostingException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\StockMovementService;
use App\Services\Accounting\StockValuationService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InventoryFlowTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Tester', 'email' => 'tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Inventory',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'is_vat_registered' => true,
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company, 'retail', ['inventory', 'ar', 'ap'], $this->user,
        );
        $this->user->assignRole('Owner');

        $inventoryAcc = Account::where('code', '1170')->firstOrFail();
        $cogsAcc = Account::where('code', '5000')->firstOrFail();

        $this->item = Item::create([
            'company_id' => $this->company->id,
            'code' => 'SKU-001',
            'name' => 'Gadget',
            'type' => 'inventory',
            'unit_of_measure' => 'pc',
            'inventory_account_id' => $inventoryAcc->id,
            'cogs_account_id' => $cogsAcc->id,
            'is_active' => true,
        ]);
    }

    public function test_weighted_average_is_correct_after_mixed_inbounds(): void
    {
        app(StockMovementService::class)->inbound(
            company: $this->company, item: $this->item,
            qty: '10', unitCost: '100',
            date: CarbonImmutable::create(2026, 6, 1),
            postJournal: true, by: $this->user,
        );

        $this->item->refresh();
        $this->assertEquals('10.0000', (string) $this->item->current_stock);
        $this->assertEquals('100.0000', (string) $this->item->current_avg_cost);

        // 20 more at 130 each -> avg = (10*100 + 20*130) / 30 = 120
        app(StockMovementService::class)->inbound(
            company: $this->company, item: $this->item,
            qty: '20', unitCost: '130',
            date: CarbonImmutable::create(2026, 6, 5),
            postJournal: true, by: $this->user,
        );

        $this->item->refresh();
        $this->assertEquals('30.0000', (string) $this->item->current_stock);
        $this->assertEquals('120.0000', (string) $this->item->current_avg_cost);
    }

    public function test_outbound_uses_current_avg_and_does_not_change_cost(): void
    {
        app(StockMovementService::class)->inbound(
            company: $this->company, item: $this->item,
            qty: '10', unitCost: '100',
            date: CarbonImmutable::create(2026, 6, 1),
            postJournal: true, by: $this->user,
        );

        $movement = app(StockMovementService::class)->outbound(
            company: $this->company, item: $this->item,
            qty: '3',
            date: CarbonImmutable::create(2026, 6, 2),
            postJournal: true, by: $this->user,
        );

        $this->assertEquals('-3.0000', (string) $movement->qty);
        $this->assertEquals('100.0000', (string) $movement->unit_cost);

        $this->item->refresh();
        $this->assertEquals('7.0000', (string) $this->item->current_stock);
        $this->assertEquals('100.0000', (string) $this->item->current_avg_cost);
    }

    public function test_outbound_when_insufficient_stock_rejects(): void
    {
        $this->expectException(PostingException::class);
        $this->expectExceptionMessage('Insufficient stock');

        app(StockMovementService::class)->outbound(
            company: $this->company, item: $this->item,
            qty: '5',
            date: CarbonImmutable::create(2026, 6, 2),
            by: $this->user,
        );
    }

    public function test_stock_valuation_totals_match_running_values(): void
    {
        app(StockMovementService::class)->inbound(
            company: $this->company, item: $this->item,
            qty: '10', unitCost: '100',
            date: CarbonImmutable::create(2026, 6, 1),
            postJournal: false, by: $this->user,
        );

        $valuation = app(StockValuationService::class)->generate($this->company);
        $this->assertEquals('1000.0000', $valuation['total_value']);
        $this->assertCount(1, $valuation['lines']);
        $this->assertEquals('SKU-001', $valuation['lines'][0]['code']);
    }

    public function test_outbound_posts_cogs_je(): void
    {
        app(StockMovementService::class)->inbound(
            company: $this->company, item: $this->item,
            qty: '5', unitCost: '200',
            date: CarbonImmutable::create(2026, 6, 1),
            postJournal: true, by: $this->user,
        );

        $outbound = app(StockMovementService::class)->outbound(
            company: $this->company, item: $this->item,
            qty: '2',
            date: CarbonImmutable::create(2026, 6, 3),
            postJournal: true, by: $this->user,
        );

        $this->assertNotNull($outbound->journal_entry_id);
        $entry = JournalEntry::find($outbound->journal_entry_id)->load('lines.account');
        $this->assertTrue($entry->isBalanced());

        // Should be DR COGS 400 / CR Inventory 400.
        $cogs = $entry->lines->first(fn ($l) => $l->account->code === '5000');
        $inventory = $entry->lines->first(fn ($l) => $l->account->code === '1170');
        $this->assertEquals('400.0000', (string) $cogs->debit);
        $this->assertEquals('400.0000', (string) $inventory->credit);
    }
}
