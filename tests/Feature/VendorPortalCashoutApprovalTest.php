<?php

namespace Tests\Feature;

use App\Models\CodCashout;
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
use Tests\TestCase;

/**
 * A vendor does not approve the courier's settlement row.
 *
 * The copy in a portal is the courier's record, and CashoutMirror carries the
 * courier's status onto it on every save — so a vendor's approval lasted until
 * the courier's next edit and then read `pending` again with `approved_by`
 * still stamped on it. It promised a control that does not hold, the same way
 * `edit` and `delete` did before they were withheld.
 *
 * The sign-off the vendor keeps is the money-in Transaction in their own books.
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
            'profile' => 'logistics',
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
            'phone' => '9801111111',
            'created_by' => $this->admin->id,
        ]);
    }

    /** @return array{0: Company, 1: User} */
    private function portalWithLogin(): array
    {
        $portal = app(VendorPortalService::class)
            // `banking` is what puts the cod-cashout routes on the portal at
            // all — without it they 404 before any grant is consulted.
            ->provision($this->vendor, 'retail', ['ar', 'ap', 'banking'], $this->admin);

        $result = app(VendorPortalService::class)
            ->grantAccess($this->vendor, 'abc@example.test', 'VendorPass!234');

        return [$portal, $result['user']];
    }

    private function holds(Company $portal, User $user, string $module, string $action): bool
    {
        return CompanyUserModule::where('company_id', $portal->id)
            ->where('user_id', $user->id)
            ->where('module_key', $module)
            ->where('action', $action)
            ->exists();
    }

    public function test_a_new_portal_login_cannot_approve_a_cashout(): void
    {
        [$portal, $user] = $this->portalWithLogin();

        $this->assertFalse($this->holds($portal, $user, 'cod_cashout', 'approve'));
    }

    /** The settlement itself is still theirs to read. */
    public function test_a_portal_login_still_sees_its_settlements(): void
    {
        [$portal, $user] = $this->portalWithLogin();

        $this->assertTrue($this->holds($portal, $user, 'cod_cashout', 'view'));
    }

    /**
     * The sign-off that survives the courier's next edit. Withholding the
     * cashout approval must not touch it.
     */
    public function test_a_portal_login_still_approves_the_receipt_in_its_own_books(): void
    {
        [$portal, $user] = $this->portalWithLogin();

        $this->assertTrue($this->holds($portal, $user, 'transactions', 'approve'));
    }

    /** The route refuses it, not just the page. */
    public function test_the_route_refuses_a_vendors_cashout_approval(): void
    {
        [$portal, $user] = $this->portalWithLogin();

        $copy = CodCashout::create([
            'company_id' => $portal->id,
            'vendor_name' => 'Kumari Express',
            'date' => '2026-05-01',
            'collection_amount' => 10_000,
            'cashout_amount' => 9_300,
            'status' => 'pending',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->postJson("/api/companies/{$portal->id}/cod-cashouts/{$copy->id}/approve")
            ->assertForbidden();

        $this->assertSame('pending', $copy->fresh()->status);
    }

    /** Logins handed out before this shipped lose the row too. */
    public function test_the_migration_takes_it_off_an_existing_portal(): void
    {
        [$portal, $user] = $this->portalWithLogin();

        // Put back the grant those logins were created with.
        CompanyUserModule::create([
            'company_id' => $portal->id,
            'user_id' => $user->id,
            'module_key' => 'cod_cashout',
            'action' => 'approve',
        ]);
        $this->assertTrue($this->holds($portal, $user, 'cod_cashout', 'approve'));

        (require base_path('database/migrations/2026_08_28_000001_withdraw_cod_cashout_approve_from_vendor_portals.php'))->up();

        $this->assertFalse($this->holds($portal, $user, 'cod_cashout', 'approve'));
        // And nothing else went with it.
        $this->assertTrue($this->holds($portal, $user, 'cod_cashout', 'view'));
        $this->assertTrue($this->holds($portal, $user, 'transactions', 'approve'));
    }
}
