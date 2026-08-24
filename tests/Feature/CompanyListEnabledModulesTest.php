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
 * The company list carries each company's enabled module keys so callers that
 * fan out across companies (the dashboard switcher) can skip module-gated
 * endpoints instead of firing them and swallowing a 404.
 */
class CompanyListEnabledModulesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Owner', 'email' => 'cl-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'List Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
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

    public function test_list_reports_enabled_modules(): void
    {
        $res = $this->getJson('/api/companies');
        $res->assertOk();

        $modules = $res->json('data.0.enabled_modules');
        $this->assertIsArray($modules);

        // Sidebar features are opt-out, so they're on with no rows written.
        $this->assertContains('cod_cashout', $modules);
        $this->assertContains('vendors', $modules);
        // Core is always on; accounting modules are opt-in and weren't requested.
        $this->assertContains('gl', $modules);
        $this->assertNotContains('inventory', $modules);
    }

    public function test_disabled_module_drops_out_of_the_list(): void
    {
        $this->putJson("/api/companies/{$this->company->id}/modules/cod_cashout", ['enabled' => false])
            ->assertOk();

        $modules = $this->getJson('/api/companies')->json('data.0.enabled_modules');

        $this->assertNotContains('cod_cashout', $modules);
        // The switcher would now skip the call that was 404ing.
        $this->getJson("/api/companies/{$this->company->id}/cod-cashouts")->assertNotFound();
    }

    /** The raw modules relation must not leak into the payload. */
    public function test_modules_relation_is_not_serialised(): void
    {
        $row = $this->getJson('/api/companies')->json('data.0');

        $this->assertArrayHasKey('enabled_modules', $row);
        $this->assertArrayNotHasKey('modules', $row);
    }
}
