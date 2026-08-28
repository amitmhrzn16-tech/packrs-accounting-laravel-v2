<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Vendors\VendorPortalService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A vendor portal login does not approve or reject the courier's settlements
 * unless an admin says so.
 *
 * The row on a portal's COD Cashout page is a copy of the courier's, restamped
 * with the courier's status on every mirror pass. Approving it marked the
 * vendor's own books completed until the next sync undid that, and rejecting it
 * cancelled — on the vendor's side alone — a payment the courier was still
 * making. So it is not seeded, and the earlier bulk grant is cleared.
 *
 * It is a default, not a rule: the route asks for the grant, so a member the
 * admin ticks Approve for in Settings → Permissions can approve, portal or not.
 */
class VendorPortalCashoutApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $courier;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Courier Admin', 'email' => 'courier@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->courier = Company::create([
            'name' => 'Kumari Express',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        CompanyUser::create([
            'company_id' => $this->courier->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        $this->vendor = Vendor::create([
            'company_id' => $this->courier->id,
            'name' => 'ABC Company',
            'email' => 'abc@example.test',
            'created_by' => $this->admin->id,
        ]);
        $this->enableBanking($this->courier);
    }

    private function service(): VendorPortalService
    {
        return app(VendorPortalService::class);
    }

    /**
     * The cod-cashout routes sit behind `module:banking`, which 404s a company
     * that has not subscribed to it. Both sides of this test settle COD, so
     * both have it.
     */
    private function enableBanking(Company $company): void
    {
        CompanyModule::withoutCompanyScope()->updateOrCreate(
            ['company_id' => $company->id, 'module_key' => 'banking'],
            ['enabled' => true, 'enabled_at' => now(), 'enabled_by' => $this->admin->id],
        );
    }

    /** @return array{0: Company, 1: User} */
    private function portalWithLogin(): array
    {
        $portal = $this->service()->provision($this->vendor, 'retail', ['banking'], $this->admin);
        $this->enableBanking($portal);
        $user = $this->service()->grantAccess($this->vendor->fresh(), 'abc@example.test', 'VendorPass!234')['user'];

        return [$portal, $user->fresh()];
    }

    private function mirroredCashout(Company $portal): CodCashout
    {
        return CodCashout::create([
            'company_id' => $portal->id,
            'vendor_name' => $this->courier->name,
            'date' => '2026-05-01',
            'collection_amount' => 10_000,
            'cashout_amount' => 9_300,
            'total_cod_payment' => 10_000,
            'reference_no' => 'courier:copy-1',
            'status' => 'pending',
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_a_portal_login_is_not_granted_approve_on_cod_cashout(): void
    {
        [$portal, $user] = $this->portalWithLogin();

        $this->assertFalse(
            $user->hasFeatureAccess($portal->id, 'cod_cashout', 'approve'),
            'A vendor cannot decide whether the courier has paid them.'
        );
        $this->assertSame(0, CompanyUserModule::where('company_id', $portal->id)
            ->where('user_id', $user->id)
            ->where('module_key', 'cod_cashout')
            ->where('action', 'approve')
            ->count());
    }

    /**
     * Withholding approve must not cost them the page. Seeing what the courier
     * settled is the reason the module is on a portal at all.
     */
    public function test_the_portal_login_still_sees_its_settlements(): void
    {
        [$portal, $user] = $this->portalWithLogin();

        $this->assertTrue($user->hasFeatureAccess($portal->id, 'cod_cashout', 'view'));
    }

    /**
     * Their own books stay theirs: the narrowing is one action on one module,
     * not a demotion out of being the admin of their own company.
     */
    public function test_the_portal_login_still_approves_its_own_modules(): void
    {
        [$portal, $user] = $this->portalWithLogin();

        $this->assertTrue($user->hasFeatureAccess($portal->id, 'expenses', 'approve'));
        $this->assertTrue($user->hasFeatureAccess($portal->id, 'transactions', 'approve'));
    }

    /** Without the grant the route refuses, so the page must not offer it. */
    public function test_the_endpoint_refuses_a_portal_login_without_the_grant(): void
    {
        [$portal, $user] = $this->portalWithLogin();
        $cashout = $this->mirroredCashout($portal);

        $this->actingAs($user)
            ->postJson("/api/companies/{$portal->id}/cod-cashouts/{$cashout->id}/approve")
            ->assertStatus(403);

        $this->assertSame('pending', $cashout->fresh()->status);
    }

    /**
     * The exception the default leaves room for: an admin ticks Approve for
     * this member in Settings → Permissions, and it works from then on. The
     * seed decides the starting point, the grant decides the answer.
     */
    public function test_a_portal_login_granted_approve_in_settings_can_approve(): void
    {
        [$portal, $user] = $this->portalWithLogin();
        $cashout = $this->mirroredCashout($portal);

        CompanyUserModule::create([
            'company_id' => $portal->id,
            'user_id' => $user->id,
            'module_key' => 'cod_cashout',
            'action' => 'approve',
        ]);

        $this->actingAs($user)
            ->postJson("/api/companies/{$portal->id}/cod-cashouts/{$cashout->id}/approve")
            ->assertOk();

        $this->assertSame('completed', $cashout->fresh()->status);
    }

    /** Rejecting rides on the same grant — one tick covers both buttons. */
    public function test_the_same_grant_covers_reject(): void
    {
        [$portal, $user] = $this->portalWithLogin();
        $cashout = $this->mirroredCashout($portal);

        CompanyUserModule::create([
            'company_id' => $portal->id,
            'user_id' => $user->id,
            'module_key' => 'cod_cashout',
            'action' => 'approve',
        ]);

        $this->actingAs($user)
            ->postJson("/api/companies/{$portal->id}/cod-cashouts/{$cashout->id}/reject", [
                'reason' => 'Not the amount we agreed',
            ])->assertOk();

        $this->assertSame('cancelled', $cashout->fresh()->status);
    }

    /**
     * The backfill that handed `approve` to every company_admin holding the
     * module reached portal logins too — they are the admin of their own
     * company. Running the pair in order leaves them without it, and leaves the
     * tick in Settings → Permissions as the only way in.
     */
    public function test_the_company_admin_backfill_does_not_leave_it_behind(): void
    {
        [$portal, $user] = $this->portalWithLogin();

        (require base_path('database/migrations/2026_08_27_000002_grant_cod_cashout_approve_to_company_admins.php'))->up();
        (require base_path('database/migrations/2026_08_27_000003_revoke_cod_cashout_approve_from_vendor_portals.php'))->up();

        $this->assertFalse($user->fresh()->hasFeatureAccess($portal->id, 'cod_cashout', 'approve'));
        // The rest of the module is untouched — this took one action, not the page.
        $this->assertTrue($user->fresh()->hasFeatureAccess($portal->id, 'cod_cashout', 'view'));
    }

    /** The courier's own company is not a portal, and keeps the buttons. */
    public function test_the_courier_can_still_approve_on_their_own_books(): void
    {
        $this->portalWithLogin();

        $cashout = CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => $this->vendor->name,
            'date' => '2026-05-01',
            'collection_amount' => 10_000,
            'cashout_amount' => 9_300,
            'total_cod_payment' => 10_000,
            'reference_no' => 'COD-own-1',
            'status' => 'pending',
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/companies/{$this->courier->id}/cod-cashouts/{$cashout->id}/approve")
            ->assertOk();

        $this->assertSame('completed', $cashout->fresh()->status);
    }
}
