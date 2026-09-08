<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AdvancePaymentController;
use App\Models\AdvancePayment;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The outstanding advance cap: 3,000 per staff member, per company.
 *
 * A soft cap, not a wall. Over it the request is refused and an admin may
 * approve it through — and the approval is stamped on the record rather than
 * being invisible afterwards.
 *
 * It had no coverage at all, which for a control on money going out of the
 * business is the wrong amount.
 */
class AdvanceOutstandingCapTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every case below is expressed against the cap rather than a figure, so
     * moving it is one edit in the controller, one in the page, and the
     * assertion that names it.
     */
    private const CAP = AdvancePaymentController::OUTSTANDING_CAP_PER_STAFF;

    private Company $company;

    private User $admin;

    private User $clerk;

    private Staff $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'cap-admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'advances', 'staff'], $this->admin,
        );

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);

        $this->clerk = User::create([
            'name' => 'Clerk', 'email' => 'cap-clerk@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->clerk->id,
            'role' => 'accountant',
        ]);

        // Two module gates, both answering 404 when off: the advances routes
        // live inside the payroll group.
        foreach (['payroll', 'advances'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        // And the per-user grant, which the clerk needs and the super admin
        // bypasses.
        foreach (['view', 'add', 'edit'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $this->clerk->id,
                'module_key' => 'advances',
                'action' => $action,
            ]);
        }

        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 500_000, 'is_active' => true,
        ]);

        $this->staff = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Ram Bahadur',
            'created_by' => $this->admin->id,
        ]);
    }

    private function give(User $as, float $amount, array $extra = [])
    {
        return $this->actingAs($as)->postJson(
            "/api/companies/{$this->company->id}/advance-payments",
            $extra + [
                'staff_id' => $this->staff->id,
                'amount' => $amount,
                'date' => '2026-09-08',
                'payment_method' => 'cash',
            ],
        );
    }

    /** The figure itself, so a change to it is a deliberate edit here too. */
    public function test_the_cap_is_seven_thousand_per_staff(): void
    {
        $this->assertSame(7000.0, AdvancePaymentController::OUTSTANDING_CAP_PER_STAFF);
    }

    /** Exactly at the cap is under it: the test is `>`, not `>=`. */
    public function test_landing_exactly_on_the_cap_is_allowed(): void
    {
        $this->give($this->clerk, self::CAP)->assertCreated();
    }

    public function test_going_over_is_refused_and_says_by_how_much(): void
    {
        $this->give($this->clerk, self::CAP - 500)->assertCreated();

        $res = $this->give($this->clerk, 600)->assertStatus(422);

        $this->assertTrue($res->json('requires_override'));
        $this->assertEqualsWithDelta(self::CAP - 500, $res->json('outstanding'), 0.01);
        $this->assertEqualsWithDelta(self::CAP, $res->json('cap'), 0.01);
        $this->assertStringContainsString(number_format(self::CAP + 100, 2), $res->json('message'));
    }

    /** The override is an admin's to give; asking for it is not enough. */
    public function test_a_clerk_cannot_approve_their_own_way_past_it(): void
    {
        $this->give($this->clerk, self::CAP - 500)->assertCreated();

        $this->give($this->clerk, 600, ['override_approved' => true])->assertStatus(422);
    }

    /** An admin may, and the approval is recorded on the advance. */
    public function test_an_admin_may_approve_going_over(): void
    {
        $this->give($this->clerk, self::CAP - 500)->assertCreated();

        $res = $this->give($this->admin, 600, ['override_approved' => true])->assertCreated();

        $advance = AdvancePayment::findOrFail($res->json('id'));
        $this->assertSame($this->admin->id, $advance->approved_by);
        $this->assertNotNull($advance->approved_at);
    }

    /** An admin who does not tick the box is refused like anybody else. */
    public function test_an_admin_who_does_not_approve_is_still_refused(): void
    {
        $this->give($this->clerk, self::CAP - 500)->assertCreated();

        $this->give($this->admin, 600)->assertStatus(422);
    }

    /**
     * The cap measures what is still owed, not what was ever given. Repaying
     * frees the headroom back up.
     */
    public function test_recovering_an_advance_frees_the_headroom(): void
    {
        $first = $this->give($this->clerk, self::CAP - 500)->assertCreated();

        AdvancePayment::findOrFail($first->json('id'))
            ->forceFill(['recovered_amount' => self::CAP - 1000])->save();

        // 500 still owed, so the cap less 500 lands exactly on it again.
        $this->give($this->clerk, self::CAP - 500)->assertCreated();
    }

    /** A cancelled advance is owed by nobody. */
    public function test_a_cancelled_advance_does_not_count_against_the_cap(): void
    {
        $first = $this->give($this->clerk, self::CAP - 500)->assertCreated();

        AdvancePayment::findOrFail($first->json('id'))
            ->forceFill(['status' => 'cancelled'])->save();

        $this->give($this->clerk, self::CAP)->assertCreated();
    }

    /** It is per staff member: one person's advances do not limit another's. */
    public function test_the_cap_is_counted_per_staff_member(): void
    {
        $this->give($this->clerk, self::CAP)->assertCreated();

        $other = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Sita Rai',
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->clerk)->postJson(
            "/api/companies/{$this->company->id}/advance-payments",
            [
                'staff_id' => $other->id,
                'amount' => self::CAP,
                'date' => '2026-09-08',
                'payment_method' => 'cash',
            ],
        )->assertCreated();
    }
}
