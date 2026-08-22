<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * What a shop has spent with each supplier.
 *
 * The same word means opposite things on the two sides: to a courier a vendor
 * is the shop it delivers for and the useful figure is COD settled to them; to
 * a shop it is whoever they buy stock from and the figure is what they paid.
 * The list and the statement both used to answer only the courier's question,
 * so on a shop they showed nothing.
 */
class SupplierSpendTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'spend@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
    }

    private function company(string $name, string $profile): Company
    {
        $company = Company::create([
            'name' => $name, 'profile' => $profile,
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $company->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );

        CompanyModule::withoutCompanyScope()->updateOrCreate(
            ['company_id' => $company->id, 'module_key' => 'banking'],
            ['enabled' => true, 'enabled_at' => now(), 'enabled_by' => $this->admin->id],
        );

        return $company;
    }

    private function supplier(Company $company, string $name): Vendor
    {
        return Vendor::create([
            'company_id' => $company->id, 'name' => $name,
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    private function expense(Company $company, ?Vendor $vendor, float $amount, string $what): Transaction
    {
        return Transaction::create([
            'company_id' => $company->id,
            'vendor_id' => $vendor?->id,
            'type' => 'expense',
            'amount' => $amount,
            'date' => now()->toDateString(),
            'particulars' => $what,
            'payment_method' => 'bank',
            'created_by_id' => $this->admin->id,
            'status' => 'approved',
        ]);
    }

    public function test_a_shop_sees_what_it_has_spent_with_each_supplier(): void
    {
        $shop = $this->company('Girliyapa Clothing', 'clothing');
        $mills = $this->supplier($shop, 'Fabric Mills');
        $buttons = $this->supplier($shop, 'Button Co');

        $this->expense($shop, $mills, 12000, 'Cotton roll');
        $this->expense($shop, $mills, 8000, 'Linen');
        $this->expense($shop, $buttons, 1500, 'Brass buttons');
        // Untagged spend belongs to nobody in particular.
        $this->expense($shop, null, 5000, 'Electricity');

        $rows = collect($this->actingAs($this->admin)
            ->getJson("/api/companies/{$shop->id}/vendors")
            ->assertOk()
            ->json('data'))
            ->keyBy('name');

        $this->assertEqualsWithDelta(20000, $rows['Fabric Mills']['expense_total'], 0.01);
        $this->assertSame(2, $rows['Fabric Mills']['expense_entries']);
        $this->assertEqualsWithDelta(1500, $rows['Button Co']['expense_total'], 0.01);
    }

    /**
     * A supplier they have never paid must read as zero, not as "this company
     * doesn't buy from vendors" — those are different facts.
     */
    public function test_an_unpaid_supplier_reads_as_zero_not_absent(): void
    {
        $shop = $this->company('Amit Store', 'retail');
        $this->supplier($shop, 'New Supplier');

        $row = collect($this->actingAs($this->admin)
            ->getJson("/api/companies/{$shop->id}/vendors")->json('data'))->first();

        // assertEquals, not assertSame: a whole number round-trips through
        // JSON as an int, and the type is not what this is about.
        $this->assertEquals(0, $row['expense_total']);
        $this->assertNotNull($row['expense_total'], 'Zero spent is not the same as not applicable.');
        $this->assertSame(0, $row['expense_entries']);
    }

    /** On a courier's books a vendor is a customer; the column means nothing. */
    public function test_a_courier_gets_no_supplier_spend_column(): void
    {
        $courier = $this->company('Kumari Express', 'logistics');
        $vendor = $this->supplier($courier, 'ABC Company');
        $this->expense($courier, $vendor, 900, 'Something');

        $row = collect($this->actingAs($this->admin)
            ->getJson("/api/companies/{$courier->id}/vendors")->json('data'))->first();

        $this->assertNull($row['expense_total'], 'Not applicable reads as null, not 0.');
    }

    public function test_the_statement_lists_a_suppliers_expenses(): void
    {
        $shop = $this->company('Girliyapa Clothing', 'clothing');
        $mills = $this->supplier($shop, 'Fabric Mills');

        $fabric = Category::create(['company_id' => $shop->id, 'name' => 'Fabric', 'type' => 'expense']);
        $this->expense($shop, $mills, 12000, 'Cotton roll')->update(['category_id' => $fabric->id]);
        $this->expense($shop, $mills, 8000, 'Linen');
        $this->expense($shop, null, 5000, 'Electricity');

        $body = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$shop->id}/vendors/{$mills->id}/statement")
            ->assertOk()
            ->json();

        $this->assertSame('supplier', $body['kind'], 'The page must know which shape it got.');
        $this->assertCount(2, $body['lines'], "Only this supplier's spend.");
        $this->assertEqualsWithDelta(20000, $body['totals']['spent'], 0.01);
        $this->assertSame('Fabric', collect($body['lines'])->firstWhere('amount', 12000.0)['category']);
    }

    public function test_a_couriers_statement_is_unchanged(): void
    {
        $courier = $this->company('Kumari Express', 'logistics');
        $vendor = $this->supplier($courier, 'ABC Company');

        $body = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$courier->id}/vendors/{$vendor->id}/statement")
            ->assertOk()
            ->json();

        // The COD-cashout shape, which the courier's own screens expect.
        $this->assertArrayNotHasKey('kind', $body);
    }
}
