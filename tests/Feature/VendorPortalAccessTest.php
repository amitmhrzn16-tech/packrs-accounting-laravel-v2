<?php

namespace Tests\Feature;

use App\Models\Company;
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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A vendor's own way into its portal.
 *
 * Provisioning builds the whole workspace and attaches the courier admin who
 * pressed the button — so the vendor had a company, a chart of accounts and a
 * backfilled history, and no door.
 */
class VendorPortalAccessTest extends TestCase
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
        // hasCompanyAccess() is membership, not role — a super_admin with no
        // CompanyUser row is refused like anyone else, and the endpoints check
        // it before validating anything. An admin operating a company has this
        // row in reality; without it the HTTP tests 403 before reaching the
        // behaviour under test.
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
    }

    private function provisionPortal(): Company
    {
        return app(VendorPortalService::class)
            ->provision($this->vendor, 'retail', [], $this->admin);
    }

    private function service(): VendorPortalService
    {
        return app(VendorPortalService::class);
    }

    public function test_a_portal_starts_with_no_vendor_login(): void
    {
        $this->provisionPortal();

        $this->assertTrue($this->vendor->fresh()->hasPortal());
        $this->assertFalse($this->vendor->fresh()->hasPortalLogin());
    }

    public function test_granting_access_creates_a_user_linked_to_the_portal(): void
    {
        $portal = $this->provisionPortal();

        $result = $this->service()->grantAccess($this->vendor, 'ABC@Example.test', 'VendorPass!234');

        $this->assertTrue($result['created']);
        // Emails are matched case-insensitively elsewhere, so they are stored
        // lowercased rather than as typed.
        $this->assertSame('abc@example.test', $result['user']->email);
        $this->assertSame($result['user']->id, $this->vendor->fresh()->portal_user_id);

        $this->assertDatabaseHas('company_users', [
            'company_id' => $portal->id,
            'user_id' => $result['user']->id,
            'role' => 'company_admin',
        ]);
    }

    /**
     * The trap this feature would otherwise walk into: hasFeatureAccess() reads
     * company_user_modules, not the role, so a member with no grant rows signs
     * in successfully and lands on a completely empty sidebar.
     */
    public function test_the_login_is_granted_the_portal_modules_not_just_a_role(): void
    {
        $portal = $this->provisionPortal();

        $user = $this->service()->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234')['user'];

        $granted = CompanyUserModule::where('company_id', $portal->id)
            ->where('user_id', $user->id)
            ->pluck('action', 'module_key');

        $this->assertNotEmpty($granted, 'A vendor login with no grants sees an empty sidebar.');

        // Transactions is switched on for every portal at provision time.
        $this->assertTrue(
            $user->hasFeatureAccess($portal->id, 'transactions', 'view'),
            'The vendor cannot view the module their portal exists for.'
        );
        $this->assertTrue($user->hasFeatureAccess($portal->id, 'transactions', 'edit'));
    }

    /** A module the portal has switched off must not be granted. */
    public function test_modules_the_portal_does_not_have_are_not_granted(): void
    {
        $portal = $this->provisionPortal();

        $user = $this->service()->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234')['user'];

        // NCM is the courier's relationship with another courier; provisioning
        // switches it off for vendor portals.
        $this->assertFalse($user->hasFeatureAccess($portal->id, 'ncm', 'view'));
    }

    /**
     * Whether a settlement goes ahead is the courier's decision on the
     * courier's record. The vendor's COD Cashout row is a copy of it, rewritten
     * on every save — so approving or rejecting there decides nothing and is
     * overwritten, while looking to the vendor like they acted on a payment.
     */
    public function test_the_vendor_cannot_approve_or_reject_a_cod_cashout(): void
    {
        $portal = $this->provisionPortal();

        $user = $this->service()->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234')['user'];

        $this->assertFalse(
            $user->hasFeatureAccess($portal->id, 'cod_cashout', 'approve'),
            'A vendor can approve or reject the courier\'s settlement on a copy of it.'
        );

        // Seeing the settlement is the point of mirroring it, and stays.
        $this->assertTrue($user->hasFeatureAccess($portal->id, 'cod_cashout', 'view'));
    }

    /** Editing and deleting a mirrored row promise control that doesn't exist. */
    public function test_the_vendor_cannot_edit_or_delete_a_mirrored_cashout(): void
    {
        $portal = $this->provisionPortal();

        $user = $this->service()->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234')['user'];

        $this->assertFalse($user->hasFeatureAccess($portal->id, 'cod_cashout', 'edit'));
        $this->assertFalse($user->hasFeatureAccess($portal->id, 'cod_cashout', 'delete'));
    }

    /** The withholding is scoped to cashouts, not a blanket loss of approval. */
    public function test_the_vendor_can_still_approve_their_own_entries(): void
    {
        $portal = $this->provisionPortal();

        $user = $this->service()->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234')['user'];

        $this->assertTrue($user->hasFeatureAccess($portal->id, 'transactions', 'approve'));
    }

    public function test_the_vendor_cannot_reach_the_couriers_own_company(): void
    {
        $this->provisionPortal();

        $user = $this->service()->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234')['user'];

        $this->assertFalse($user->hasCompanyAccess($this->courier->id));
        $this->assertFalse($user->hasFeatureAccess($this->courier->id, 'transactions', 'view'));
    }

    public function test_an_existing_account_is_linked_rather_than_duplicated(): void
    {
        $portal = $this->provisionPortal();

        $existing = User::create([
            'name' => 'Already Here', 'email' => 'shared@example.test',
            'password_hash' => Hash::make('OriginalPass!234'),
            'role' => 'viewer', 'password_changed_at' => now(),
        ]);

        // No password supplied: linking an account must not reset its password.
        $result = $this->service()->grantAccess($this->vendor, 'shared@example.test', null);

        $this->assertFalse($result['created']);
        $this->assertSame($existing->id, $result['user']->id);
        $this->assertSame(1, User::where('email', 'shared@example.test')->count());
        $this->assertTrue(Hash::check('OriginalPass!234', $existing->fresh()->password_hash));
        $this->assertDatabaseHas('company_users', [
            'company_id' => $portal->id, 'user_id' => $existing->id,
        ]);
    }

    public function test_a_new_login_without_a_password_is_refused(): void
    {
        $this->provisionPortal();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('A password is required');

        $this->service()->grantAccess($this->vendor, 'nobody@example.test', null);
    }

    public function test_access_cannot_be_granted_before_a_portal_exists(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no portal yet');

        $this->service()->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234');
    }

    public function test_a_supplied_password_replaces_the_old_one(): void
    {
        $this->provisionPortal();
        $this->service()->grantAccess($this->vendor, 'abc@example.test', 'FirstPass!234');

        $this->service()->grantAccess($this->vendor, 'abc@example.test', 'SecondPass!234');

        $user = $this->vendor->fresh()->portalUser;
        $this->assertTrue(Hash::check('SecondPass!234', $user->password_hash));
    }

    /**
     * Revoking closes the door without demolishing the house: the account may
     * be the vendor's identity elsewhere, and deleting it would orphan whatever
     * it created.
     */
    public function test_revoking_removes_access_but_keeps_the_account(): void
    {
        $portal = $this->provisionPortal();
        $user = $this->service()->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234')['user'];

        $this->service()->revokeAccess($this->vendor->fresh());

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertNull($this->vendor->fresh()->portal_user_id);
        $this->assertFalse($user->fresh()->hasCompanyAccess($portal->id));
        $this->assertSame(0, CompanyUserModule::where('company_id', $portal->id)
            ->where('user_id', $user->id)->count());
    }

    public function test_access_can_be_granted_again_after_a_revoke(): void
    {
        $portal = $this->provisionPortal();
        $this->service()->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234');
        $this->service()->revokeAccess($this->vendor->fresh());

        $user = $this->service()->grantAccess($this->vendor->fresh(), 'abc@example.test', null)['user'];

        $this->assertTrue($user->fresh()->hasFeatureAccess($portal->id, 'transactions', 'view'));
    }

    public function test_the_endpoint_never_returns_a_password_hash(): void
    {
        $this->provisionPortal();

        Sanctum::actingAs($this->admin);
        app()->instance('currentCompany', $this->courier);
        setPermissionsTeamId($this->courier->id);

        $res = $this->postJson(
            "/api/companies/{$this->courier->id}/vendors/{$this->vendor->id}/portal/access",
            ['email' => 'abc@example.test', 'password' => 'VendorPass!234'],
        );

        $res->assertStatus(201);
        $res->assertJsonPath('portal_access.has_login', true);
        $res->assertJsonPath('portal_access.email', 'abc@example.test');
        $this->assertStringNotContainsString('password_hash', $res->getContent());
    }

    public function test_the_endpoint_refuses_a_vendor_with_no_portal(): void
    {
        Sanctum::actingAs($this->admin);
        app()->instance('currentCompany', $this->courier);
        setPermissionsTeamId($this->courier->id);

        $this->postJson(
            "/api/companies/{$this->courier->id}/vendors/{$this->vendor->id}/portal/access",
            ['email' => 'abc@example.test', 'password' => 'VendorPass!234'],
        )->assertStatus(422);
    }

    public function test_a_short_password_is_refused(): void
    {
        $this->provisionPortal();

        Sanctum::actingAs($this->admin);
        app()->instance('currentCompany', $this->courier);
        setPermissionsTeamId($this->courier->id);

        $this->postJson(
            "/api/companies/{$this->courier->id}/vendors/{$this->vendor->id}/portal/access",
            ['email' => 'abc@example.test', 'password' => 'short'],
        )->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
