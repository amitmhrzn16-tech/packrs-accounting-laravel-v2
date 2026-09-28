<?php

namespace Tests\Feature;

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
 * The outstanding advance cap: per staff member, per company, 7,000 until a
 * company sets its own figure or switches the control off.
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
    private const CAP = Company::DEFAULT_ADVANCE_LIMIT;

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

    /** The default figure itself, so a change to it is a deliberate edit here too. */
    public function test_the_default_cap_is_seven_thousand_per_staff(): void
    {
        $this->assertSame(7000.0, Company::DEFAULT_ADVANCE_LIMIT);
        $this->assertSame(7000.0, $this->company->fresh()->advanceOutstandingCap());
    }

    /** A company that sets its own figure is held to that one, not the default. */
    public function test_a_company_may_set_its_own_limit(): void
    {
        $this->company->forceFill(['advance_limit_amount' => 1000])->save();

        $this->give($this->clerk, 1000)->assertCreated();

        $res = $this->give($this->clerk, 0.01)->assertStatus(422);
        $this->assertEqualsWithDelta(1000.0, $res->json('cap'), 0.01);
    }

    /** Switched off, nothing needs an override however large. */
    public function test_switching_the_limit_off_lets_any_amount_through(): void
    {
        $this->company->forceFill(['advance_limit_enabled' => false])->save();

        $this->give($this->clerk, self::CAP * 10)->assertCreated();

        $this->assertNull($this->company->fresh()->advanceOutstandingCap());
    }

    /** And switching it back on starts refusing again, counting what is owed. */
    public function test_switching_the_limit_back_on_resumes_refusing(): void
    {
        $this->company->forceFill(['advance_limit_enabled' => false])->save();
        $this->give($this->clerk, self::CAP + 1000)->assertCreated();

        $this->company->forceFill(['advance_limit_enabled' => true])->save();

        $this->give($this->clerk, 1)->assertStatus(422);
    }

    /**
     * The limit is moved by whoever could approve an advance past it: the
     * company_admin role AND the advances:approve grant. A company admin
     * without that grant cannot approve an over-limit advance, so they cannot
     * quietly raise the limit instead.
     */
    public function test_a_company_admin_without_the_approve_grant_cannot_change_the_limit(): void
    {
        $manager = User::create([
            'name' => 'Branch manager', 'email' => 'cap-manager@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $manager->id,
            'role' => 'company_admin',
        ]);
        foreach (['view', 'add', 'edit'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $manager->id,
                'module_key' => 'advances',
                'action' => $action,
            ]);
        }

        $this->actingAs($manager)->putJson("/api/companies/{$this->company->id}", [
            'advance_limit_amount' => 50000,
        ])->assertStatus(422);

        $this->assertEqualsWithDelta(
            self::CAP,
            (float) $this->company->fresh()->advance_limit_amount,
            0.01,
        );

        // Granted approval on advances, the same person may set it.
        CompanyUserModule::create([
            'company_id' => $this->company->id,
            'user_id' => $manager->id,
            'module_key' => 'advances',
            'action' => 'approve',
        ]);

        $this->actingAs($manager)->putJson("/api/companies/{$this->company->id}", [
            'advance_limit_amount' => 50000,
        ])->assertOk();

        $this->assertEqualsWithDelta(
            50000.0,
            (float) $this->company->fresh()->advance_limit_amount,
            0.01,
        );
    }

    /** Everything else about their settings still saves; only the pair is refused. */
    public function test_the_rest_of_the_settings_still_save_for_everyone_else(): void
    {
        $this->actingAs($this->clerk)->putJson("/api/companies/{$this->company->id}", [
            'notification_email' => 'books@example.test',
        ])->assertOk();

        $this->assertSame('books@example.test', $this->company->fresh()->notification_email);
    }

    /** An admin sets the limit from company settings; an accountant may not. */
    public function test_only_an_admin_may_change_the_limit(): void
    {
        $this->actingAs($this->admin)->putJson("/api/companies/{$this->company->id}", [
            'advance_limit_enabled' => false,
            'advance_limit_amount' => 12345,
        ])->assertOk();

        $this->company->refresh();
        $this->assertFalse((bool) $this->company->advance_limit_enabled);
        $this->assertEqualsWithDelta(12345.0, (float) $this->company->advance_limit_amount, 0.01);

        $this->actingAs($this->clerk)->putJson("/api/companies/{$this->company->id}", [
            'advance_limit_amount' => 1,
        ])->assertStatus(422);

        $this->assertEqualsWithDelta(12345.0, (float) $this->company->fresh()->advance_limit_amount, 0.01);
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
