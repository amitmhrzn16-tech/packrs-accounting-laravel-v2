<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyRole;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A company_admin on an ordinary company — not a vendor portal, not a super
 * admin — approves and rejects COD cashouts.
 *
 * The page draws Approve / Reject from the member's role, the route asks for a
 * `cod_cashout` + `approve` row in company_user_modules. Where hand-ticked
 * grants left that row out, the admin got the buttons and a 403 on pressing
 * them; the 2026_08_27_000002 migration writes the row for the members who
 * already hold the module.
 */
class CodCashoutAdminApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $super;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->super = User::create([
            'name' => 'Super Admin',
            'email' => 'super@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs COD Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->super->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company,
            'logistics',
            ['banking', 'cod_cashout'],
            $this->super,
        );

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->super->id,
            'role' => 'company_admin',
        ]);

        $this->admin = User::create([
            'name' => 'Company Admin',
            'email' => 'admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user',
            'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);

        // The shape that broke: COD Cashout ticked in Settings → Permissions,
        // Approve left unticked.
        foreach (['view', 'add', 'edit', 'delete', 'comments'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $this->admin->id,
                'module_key' => 'cod_cashout',
                'action' => $action,
            ]);
        }

        PaymentMethod::create([
            'company_id' => $this->company->id,
            'key' => 'laxmi_sunrise_bank',
            'label' => 'Laxmi Sunrise Bank',
            'opening_balance' => 50_000,
            'is_active' => true,
        ]);
        Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Acme Vendor',
            'phone' => '9811111111',
            'created_by' => $this->super->id,
        ]);
    }

    private function backfill(): void
    {
        (require base_path('database/migrations/2026_08_27_000002_grant_cod_cashout_approve_to_company_admins.php'))->up();
    }

    private function createPendingCashout(): CodCashout
    {
        $reference = 'COD-'.uniqid();
        $this->actingAs($this->super)
            ->postJson("/api/companies/{$this->company->id}/cod-cashouts", [
                'vendor_name' => 'Acme Vendor',
                'date' => '2026-05-01',
                'collection_amount' => 10_000,
                'cashout_amount' => 9_300,
                'commission' => 500,
                'inside_valley_charges' => 100,
                'payment_method' => 'laxmi_sunrise_bank',
                'reference_no' => $reference,
            ])->assertCreated();

        return CodCashout::where('reference_no', $reference)->firstOrFail();
    }

    public function test_an_admin_who_sees_the_buttons_can_approve(): void
    {
        $this->backfill();
        $cashout = $this->createPendingCashout();

        $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->company->id}/cod-cashouts/{$cashout->id}/approve")
            ->assertOk();

        $this->assertSame('completed', $cashout->fresh()->status);
    }

    public function test_an_admin_who_sees_the_buttons_can_reject(): void
    {
        $this->backfill();
        $cashout = $this->createPendingCashout();

        $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->company->id}/cod-cashouts/{$cashout->id}/reject", [
                'reason' => 'Amount disputed',
            ])->assertOk();

        $this->assertSame('cancelled', $cashout->fresh()->status);
    }

    /**
     * What the page reads and what the route enforces now say the same thing,
     * so a visible Approve button means an approval that goes through.
     */
    public function test_my_features_and_the_route_agree(): void
    {
        $this->backfill();

        $res = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->company->id}/my-features")
            ->assertOk();

        $this->assertSame('company_admin', $res->json('company_role'));
        $this->assertContains('approve', $res->json('modules.cod_cashout'));
    }

    /** Running it twice adds nothing and breaks nothing. */
    public function test_the_backfill_is_idempotent(): void
    {
        $this->backfill();
        $this->backfill();

        $this->assertSame(1, CompanyUserModule::where('company_id', $this->company->id)
            ->where('user_id', $this->admin->id)
            ->where('module_key', 'cod_cashout')
            ->where('action', 'approve')
            ->count());
    }

    /**
     * A role the company defined itself.
     *
     * `company_roles` lets a super admin add one — "Branch Manager" and the
     * like — and `CompanyFeature::actionsForRole` gives a non-system role the
     * full action set, so Settings → Permissions can tick Approve for them and
     * the route's `feature:cod_cashout,approve` check lets them through. The
     * endpoint then asked `canApprove()`, which names company_admin and
     * accountant and nothing else, and refused. The permission screen said yes
     * and the endpoint said no.
     */
    public function test_a_company_defined_role_holding_the_grant_can_approve(): void
    {
        CompanyRole::create([
            'company_id' => $this->company->id,
            'key' => 'branch_manager',
            'label' => 'Branch Manager',
            'is_system' => false,
        ]);

        $manager = User::create([
            'name' => 'Branch Manager',
            'email' => 'branch@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user',
            'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $manager->id,
            'role' => 'branch_manager',
        ]);
        foreach (['view', 'add', 'edit', 'approve'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $manager->id,
                'module_key' => 'cod_cashout',
                'action' => $action,
            ]);
        }

        // What the permissions screen shows them, and what the page reads.
        $res = $this->actingAs($manager)
            ->getJson("/api/companies/{$this->company->id}/my-features")
            ->assertOk();
        $this->assertContains('approve', $res->json('modules.cod_cashout'));

        $cashout = $this->createPendingCashout();

        $this->actingAs($manager)
            ->postJson("/api/companies/{$this->company->id}/cod-cashouts/{$cashout->id}/approve")
            ->assertOk();

        $this->assertSame('completed', $cashout->fresh()->status);
    }

    /** The same role without the tick is refused, so the grant is doing the work. */
    public function test_the_same_role_without_the_grant_is_refused(): void
    {
        CompanyRole::create([
            'company_id' => $this->company->id,
            'key' => 'branch_manager',
            'label' => 'Branch Manager',
            'is_system' => false,
        ]);

        $manager = User::create([
            'name' => 'Branch Manager',
            'email' => 'branch2@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user',
            'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $manager->id,
            'role' => 'branch_manager',
        ]);
        foreach (['view', 'add', 'edit'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $manager->id,
                'module_key' => 'cod_cashout',
                'action' => $action,
            ]);
        }

        $cashout = $this->createPendingCashout();

        $this->actingAs($manager)
            ->postJson("/api/companies/{$this->company->id}/cod-cashouts/{$cashout->id}/approve")
            ->assertStatus(403);

        $this->assertSame('pending', $cashout->fresh()->status);
    }

    /**
     * The cap still rules: an accountant's role cannot hold `approve`, so the
     * backfill writes them nothing rather than a row that authorizes nothing.
     */
    public function test_the_backfill_skips_roles_that_cannot_approve(): void
    {
        $accountant = User::create([
            'name' => 'Book Keeper',
            'email' => 'books@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user',
            'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $accountant->id,
            'role' => 'accountant',
        ]);
        CompanyUserModule::create([
            'company_id' => $this->company->id,
            'user_id' => $accountant->id,
            'module_key' => 'cod_cashout',
            'action' => 'view',
        ]);

        $this->backfill();

        $this->assertDatabaseMissing('company_user_modules', [
            'company_id' => $this->company->id,
            'user_id' => $accountant->id,
            'module_key' => 'cod_cashout',
            'action' => 'approve',
        ]);
    }

    /** Nobody gains COD Cashout who did not already have it. */
    public function test_the_backfill_does_not_hand_the_module_to_outsiders(): void
    {
        $other = User::create([
            'name' => 'HR Only',
            'email' => 'hr@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user',
            'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $other->id,
            'role' => 'company_admin',
        ]);

        $this->backfill();

        $this->assertDatabaseMissing('company_user_modules', [
            'company_id' => $this->company->id,
            'user_id' => $other->id,
            'module_key' => 'cod_cashout',
        ]);
    }
}
