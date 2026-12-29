<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Support\CompanyFeature;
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

    /**
     * Every sidebar feature must have a company toggle — that's the whole point
     * of FEATURE_MODULES. Guards against someone adding a feature to
     * CompanyFeature::GRANTABLE and forgetting the module registry.
     */
    public function test_every_grantable_feature_has_a_company_toggle(): void
    {
        // A page under another module follows that module's toggle.
        $missing = array_diff(array_map(CompanyFeature::switchFor(...), CompanyFeature::GRANTABLE), CompanyModule::allKeys());
        $this->assertSame([], array_values($missing),
            'Sidebar features with no company-level toggle: '.implode(', ', $missing));

        // Always-on features must NOT be toggleable, or you could hide the
        // Settings tab that turns things back on.
        foreach (CompanyFeature::ALWAYS_ON as $key) {
            $this->assertNotContains($key, CompanyModule::allKeys(),
                "Always-on feature '{$key}' must not be disableable.");
        }

        $this->assertSame(array_unique(CompanyModule::allKeys()), CompanyModule::allKeys(),
            'Duplicate module keys in the registry.');
    }

    /**
     * A sidebar feature toggled off is gone for everyone — the routes 404 and
     * it disappears from /my-features (which the sidebar renders from), even
     * for a super_admin who otherwise bypasses every per-user grant.
     */
    public function test_disabling_a_sidebar_feature_hides_it_from_routes_and_sidebar(): void
    {
        $base = "/api/companies/{$this->company->id}";

        // Provisioned with the logistics template → sidebar features are on.
        $this->getJson("{$base}/vendors")->assertOk();
        $this->assertArrayHasKey('vendors', $this->getJson("{$base}/my-features")->json('modules'));

        $this->putJson("{$base}/modules/vendors", ['enabled' => false])->assertOk();

        $this->getJson("{$base}/vendors")->assertNotFound();
        $this->assertArrayNotHasKey('vendors', $this->getJson("{$base}/my-features")->json('modules'));

        $this->putJson("{$base}/modules/vendors", ['enabled' => true])->assertOk();
        $this->getJson("{$base}/vendors")->assertOk();
    }

    /**
     * Disabling modules must never strip dashboard/settings, or an admin could
     * lock themselves out of the tab that re-enables everything.
     */
    public function test_always_on_features_survive_module_toggles(): void
    {
        $base = "/api/companies/{$this->company->id}";

        foreach (CompanyModule::FEATURE_MODULES as $key) {
            $this->putJson("{$base}/modules/{$key}", ['enabled' => false])->assertOk();
        }

        $modules = $this->getJson("{$base}/my-features")->json('modules');
        foreach (CompanyFeature::ALWAYS_ON as $key) {
            $this->assertArrayHasKey($key, $modules);
        }

        // And the Modules tab itself is still reachable to undo the damage.
        $this->getJson("{$base}/modules")->assertOk();
    }

    /**
     * Sidebar features are opt-out. A company provisioned with no optional
     * modules at all still reports every sidebar feature as on, so making them
     * toggleable can't retroactively empty anyone's sidebar.
     */
    public function test_feature_modules_default_on_without_any_rows(): void
    {
        // setUp() provisioned with an explicit empty module list.
        $this->assertDatabaseMissing('company_modules', [
            'company_id' => $this->company->id, 'module_key' => 'vendors',
        ]);

        $modules = collect($this->getJson("/api/companies/{$this->company->id}/modules")->json('data'))
            ->keyBy('key');

        foreach (CompanyModule::FEATURE_MODULES as $key) {
            $this->assertTrue($modules[$key]['enabled'] ?? false,
                "Feature module '{$key}' should default on when no row exists.");
        }

        // Accounting modules keep the old opt-in default.
        $this->assertFalse($modules['inventory']['enabled']);
    }

    /**
     * fixed_assets is both an accounting module and a sidebar link. Its routes
     * were already gated by module:fixed_assets, but /my-features used to list
     * it regardless — leaving an Assets link in the sidebar that 404s. The
     * sidebar payload must track the module state too.
     */
    public function test_accounting_module_that_is_also_a_sidebar_link_is_hidden_when_off(): void
    {
        $base = "/api/companies/{$this->company->id}";

        // Opt-in and unprovisioned → off.
        $this->assertArrayNotHasKey('fixed_assets', $this->getJson("{$base}/my-features")->json('modules'));

        $this->putJson("{$base}/modules/fixed_assets", ['enabled' => true])->assertOk();
        $this->assertArrayHasKey('fixed_assets', $this->getJson("{$base}/my-features")->json('modules'));
    }

    /**
     * Complaints / Audit Log / Deleted Entries are admin-only sidebar entries
     * with no per-user grant, so they need their own company toggle. They
     * default on, disappear from /my-features when switched off, and their
     * routes 404.
     */
    public function test_admin_only_entries_are_toggleable(): void
    {
        $base = "/api/companies/{$this->company->id}";

        $modules = $this->getJson("{$base}/my-features")->json('modules');
        foreach (CompanyModule::ADMIN_MODULES as $key) {
            $this->assertArrayHasKey($key, $modules, "'{$key}' should default on.");
        }

        // Complaints sits inside the module:payroll route group, so payroll has
        // to be on before the complaints toggle is the thing being observed.
        $this->putJson("{$base}/modules/payroll", ['enabled' => true])->assertOk();

        $this->getJson("{$base}/complaints")->assertOk();
        $this->putJson("{$base}/modules/complaints", ['enabled' => false])->assertOk();

        $this->getJson("{$base}/complaints")->assertNotFound();
        $this->assertArrayNotHasKey('complaints', $this->getJson("{$base}/my-features")->json('modules'));

        $this->putJson("{$base}/modules/deleted_entries", ['enabled' => false])->assertOk();
        $this->getJson("{$base}/deleted-entries")->assertNotFound();
    }

    /**
     * /entry-logs backs the per-entry history dialog shown on every
     * transaction, so disabling the Audit Log module must not blind it. Only
     * the page-specific facets endpoint is gated.
     */
    public function test_disabling_audit_log_keeps_per_entry_history_working(): void
    {
        $base = "/api/companies/{$this->company->id}";

        $this->putJson("{$base}/modules/audit_log", ['enabled' => false])->assertOk();

        $this->getJson("{$base}/entry-logs")->assertOk();
        $this->getJson("{$base}/entry-logs/facets")->assertNotFound();
        $this->assertArrayNotHasKey('audit_log', $this->getJson("{$base}/my-features")->json('modules'));
    }

    /**
     * Every sidebar destination must map to a company toggle. This is the
     * check that catches "you forgot one" — the sidebar's own feature keys,
     * enumerated from the two registries the frontend mirrors.
     */
    public function test_no_sidebar_entry_lacks_a_toggle(): void
    {
        $sidebarKeys = array_merge(CompanyFeature::GRANTABLE, CompanyModule::ADMIN_MODULES);
        $missing = array_diff(array_map(CompanyFeature::switchFor(...), $sidebarKeys), CompanyModule::allKeys());

        $this->assertSame([], array_values($missing),
            'Sidebar entries with no company toggle: '.implode(', ', $missing));
    }
}
