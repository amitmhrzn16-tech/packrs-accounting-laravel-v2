<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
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
 * Company module access management: list modules and toggle optional ones on
 * or off after the company exists. Backs the Settings → Modules tab.
 */
class CompanyModuleAccessTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Owner', 'email' => 'mod-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Modules Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', [], $this->user,
        );
        $this->user->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        Sanctum::actingAs($this->user);
    }

    public function test_lists_modules_with_core_and_optional(): void
    {
        $res = $this->getJson("/api/companies/{$this->company->id}/modules");
        $res->assertOk();

        $keys = collect($res->json('data'))->pluck('key');
        $this->assertTrue($keys->contains('gl'));        // core
        $this->assertTrue($keys->contains('inventory')); // optional
    }

    public function test_enable_and_disable_optional_module(): void
    {
        $this->putJson("/api/companies/{$this->company->id}/modules/inventory", ['enabled' => true])
            ->assertOk();
        $this->assertDatabaseHas('company_modules', [
            'company_id' => $this->company->id, 'module_key' => 'inventory', 'enabled' => true,
        ]);

        $this->putJson("/api/companies/{$this->company->id}/modules/inventory", ['enabled' => false])
            ->assertOk();
        $this->assertDatabaseHas('company_modules', [
            'company_id' => $this->company->id, 'module_key' => 'inventory', 'enabled' => false,
        ]);
    }

    public function test_core_module_cannot_be_disabled(): void
    {
        $this->putJson("/api/companies/{$this->company->id}/modules/gl", ['enabled' => false])
            ->assertStatus(422);
    }

    public function test_company_admin_can_toggle_modules(): void
    {
        // A plain company_admin (not super_admin) manages their own company's modules.
        $admin = User::create([
            'name' => 'Co Admin', 'email' => 'mod-admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $admin->id,
            'role' => 'company_admin',
        ]);
        Sanctum::actingAs($admin);

        $this->getJson("/api/companies/{$this->company->id}/modules")->assertOk();
        $this->putJson("/api/companies/{$this->company->id}/modules/inventory", ['enabled' => true])
            ->assertOk();
        $this->assertDatabaseHas('company_modules', [
            'company_id' => $this->company->id, 'module_key' => 'inventory', 'enabled' => true,
        ]);
    }

    public function test_unknown_module_is_rejected(): void
    {
        $this->putJson("/api/companies/{$this->company->id}/modules/not_a_module", ['enabled' => true])
            ->assertStatus(422);
    }

    /**
     * The toggle must actually gate the module's routes end-to-end: a route
     * behind module:banking is 404 when banking is off and reachable once on.
     */
    public function test_toggling_a_module_gates_its_routes(): void
    {
        $base = "/api/companies/{$this->company->id}";

        // Not provisioned → banking off → gated route is hidden.
        $this->getJson("{$base}/bank-accounts")->assertNotFound();

        $this->putJson("{$base}/modules/banking", ['enabled' => true])->assertOk();
        $this->getJson("{$base}/bank-accounts")->assertOk();

        $this->putJson("{$base}/modules/banking", ['enabled' => false])->assertOk();
        $this->getJson("{$base}/bank-accounts")->assertNotFound();
    }
}
