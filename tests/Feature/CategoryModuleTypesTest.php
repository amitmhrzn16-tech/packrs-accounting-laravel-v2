<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Categories used to be hard-locked to income/expense via a SQL enum, which
 * meant the Settings UI couldn't manage taxonomies for staff/salary/etc.
 * The 2026_04_29_000007 migration widened the column and CategoryController
 * now accepts every CompanyFeature::GRANTABLE module key in addition to
 * income/expense. These tests pin that contract.
 */
class CategoryModuleTypesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Owner',
            'email' => 'owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Categories Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        // CategoryController re-checks hasCompanyAccess() at the controller
        // layer (in addition to the company.access middleware), so even a
        // super_admin needs an explicit company_users row to hit /categories.
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);
    }

    public function test_meta_returns_income_expense_plus_module_keys(): void
    {
        $this->actingAs($this->user);

        $resp = $this->getJson("/api/companies/{$this->company->id}/categories/meta")
            ->assertOk();

        $keys = collect($resp->json('types'))->pluck('key')->all();

        $this->assertContains('income', $keys);
        $this->assertContains('expense', $keys);
        $this->assertContains('staff', $keys);
        $this->assertContains('salary', $keys);
        $this->assertContains('vendors', $keys);
    }

    public function test_can_create_category_for_module_key(): void
    {
        $this->actingAs($this->user);

        $resp = $this->postJson("/api/companies/{$this->company->id}/categories", [
            'name' => 'Driver',
            'type' => 'staff',
        ])->assertCreated();

        $this->assertSame('staff', $resp->json('type'));
        $this->assertDatabaseHas('categories', [
            'company_id' => $this->company->id,
            'name' => 'Driver',
            'type' => 'staff',
        ]);
    }

    public function test_invalid_type_is_rejected(): void
    {
        $this->actingAs($this->user);

        $this->postJson("/api/companies/{$this->company->id}/categories", [
            'name' => 'Bogus',
            'type' => 'not-a-real-module',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('type');
    }

    public function test_index_returns_all_types_when_unfiltered(): void
    {
        $this->actingAs($this->user);

        Category::create([
            'company_id' => $this->company->id,
            'name' => 'Sales',
            'type' => 'income',
        ]);
        Category::create([
            'company_id' => $this->company->id,
            'name' => 'Driver',
            'type' => 'staff',
        ]);
        Category::create([
            'company_id' => $this->company->id,
            'name' => 'Bonus',
            'type' => 'salary',
        ]);

        $resp = $this->getJson("/api/companies/{$this->company->id}/categories")
            ->assertOk();

        $types = collect($resp->json())->pluck('type')->unique()->sort()->values()->all();
        $this->assertSame(['income', 'salary', 'staff'], $types);
    }

    public function test_index_filters_by_type(): void
    {
        $this->actingAs($this->user);

        Category::create([
            'company_id' => $this->company->id,
            'name' => 'Sales',
            'type' => 'income',
        ]);
        Category::create([
            'company_id' => $this->company->id,
            'name' => 'Driver',
            'type' => 'staff',
        ]);

        $resp = $this->getJson("/api/companies/{$this->company->id}/categories?type=staff")
            ->assertOk();

        $names = collect($resp->json())->pluck('name')->all();
        $this->assertSame(['Driver'], $names);
    }
}
