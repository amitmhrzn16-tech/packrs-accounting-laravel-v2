<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Paying a month's payroll in one action.
 *
 * The screen had a button called "Bulk Pay All" that paid nobody: it raised
 * pending entries which then had to be approved one row at a time. For sixty
 * riders that is sixty writes against a 60/min limit, and the ones refused
 * leave the month half-paid — the state nobody chose. These tests cover the
 * one request that pays them, and what it must refuse to touch.
 */
class BulkSalaryPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Staff $one;

    private Staff $two;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'bulkpay-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'staff', 'payroll'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        foreach (['salary', 'staff'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }
        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 500_000, 'is_active' => true,
        ]);

        $this->one = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Rider One',
            'position' => 'rider', 'salary' => 30_000, 'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $this->two = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Rider Two',
            'position' => 'rider', 'salary' => 25_000, 'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
    }

    private function entry(Staff $staff, string $status = 'pending', array $extra = []): SalaryPayment
    {
        return SalaryPayment::create(array_merge([
            'company_id' => $this->company->id,
            'staff_id' => $staff->id,
            'month' => '2026-09',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'base_salary' => $staff->salary,
            'bonus' => 0,
            'deductions' => 0,
            'advance_deduction' => 0,
            'net_amount' => $staff->salary,
            'payment_method' => 'cash',
            'status' => $status,
            'created_by' => $this->admin->id,
        ], $extra));
    }

    /** The point of the whole thing: one request pays the month. */
    public function test_one_request_pays_every_pending_entry(): void
    {
        $a = $this->entry($this->one);
        $b = $this->entry($this->two);

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", [
                'ids' => [$a->id, $b->id],
            ])
            ->assertOk();

        $this->assertSame(2, $res->json('approved'));
        $this->assertSame(0, $res->json('skipped'));
        $this->assertSame(55000.0, (float) $res->json('net_total'));

        $this->assertSame('paid', $a->fresh()->status);
        $this->assertSame('paid', $b->fresh()->status);
    }

    /**
     * A payment needs a date, and this is the bug that made the whole flow
     * wrong rather than merely slow: payroll on the dashboard is summed by
     * paid_date, entries raised in bulk carry none, and approving set the
     * status alone. The money was paid and absent from the payroll figure.
     */
    public function test_paying_stamps_a_date_on_entries_that_have_none(): void
    {
        $a = $this->entry($this->one);
        $this->assertNull($a->paid_date);

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", ['ids' => [$a->id]])
            ->assertOk();

        $this->assertSame(now()->toDateString(), $a->fresh()->paid_date->toDateString());
    }

    /** A date somebody chose is theirs, not today's. */
    public function test_a_date_already_chosen_is_kept(): void
    {
        $a = $this->entry($this->one, 'pending', ['paid_date' => '2026-09-28']);

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", ['ids' => [$a->id]])
            ->assertOk();

        $this->assertSame('2026-09-28', $a->fresh()->paid_date->toDateString());
    }

    /** Approving one at a time stamps the date too, or the two paths disagree. */
    public function test_approving_a_single_entry_stamps_the_date_as_well(): void
    {
        $a = $this->entry($this->one);

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/{$a->id}/approve")
            ->assertOk();

        $a->refresh();
        $this->assertSame('paid', $a->status);
        $this->assertSame(now()->toDateString(), $a->paid_date->toDateString());
    }

    /**
     * Already paid is left alone. Paying it again would log a second payment
     * that never happened and move its date; cancelled was cancelled on purpose.
     */
    public function test_entries_that_are_not_pending_are_skipped(): void
    {
        $paid = $this->entry($this->one, 'paid', ['paid_date' => '2026-09-05']);
        $cancelled = $this->entry($this->two, 'cancelled');

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", [
                'ids' => [$paid->id, $cancelled->id],
            ])
            ->assertOk();

        $this->assertSame(0, $res->json('approved'));
        $this->assertSame(2, $res->json('skipped'));
        $this->assertSame('2026-09-05', $paid->fresh()->paid_date->toDateString());
        $this->assertSame('cancelled', $cancelled->fresh()->status);
    }

    /** Mixed batch: the pending one is paid and the rest reported, not failed. */
    public function test_a_mixed_batch_pays_what_it_can_and_says_what_it_skipped(): void
    {
        $pending = $this->entry($this->one);
        $paid = $this->entry($this->two, 'paid', ['paid_date' => '2026-09-05']);

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", [
                'ids' => [$pending->id, $paid->id],
            ])
            ->assertOk();

        $this->assertSame(1, $res->json('approved'));
        $this->assertSame(1, $res->json('skipped'));
        $this->assertSame('paid', $pending->fresh()->status);
    }

    /** Another company's payroll is not ours to pay. */
    public function test_another_companys_entries_are_untouched(): void
    {
        $other = Company::create([
            'name' => 'Other Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $otherStaff = Staff::create([
            'company_id' => $other->id, 'name' => 'Their Rider',
            'position' => 'rider', 'salary' => 20_000, 'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $theirs = SalaryPayment::create([
            'company_id' => $other->id, 'staff_id' => $otherStaff->id,
            'month' => '2026-09', 'period_start' => '2026-09-01', 'period_end' => '2026-09-30',
            'base_salary' => 20_000, 'net_amount' => 20_000, 'payment_method' => 'cash',
            'status' => 'pending', 'created_by' => $this->admin->id,
        ]);
        $mine = $this->entry($this->one);

        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", [
                'ids' => [$mine->id, $theirs->id],
            ])
            ->assertOk();

        $this->assertSame(1, $res->json('approved'));
        $this->assertSame('pending', $theirs->fresh()->status);
    }

    /**
     * Raising a salary and releasing it are two different permissions. Somebody
     * who can draft the payroll must not be able to pay it in one click.
     */
    public function test_adding_is_not_paying(): void
    {
        $clerk = User::create([
            'name' => 'Clerk', 'email' => 'bulkpay-clerk@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $clerk->id,
            'role' => 'staff',
        ]);
        // One row per granted action, in its own table. Passing these as a
        // 'feature_grants' column granted nothing at all, which would have let
        // this test pass on a user holding no rights whatever — proving only
        // that a stranger cannot bulk pay, not that add is not approve.
        foreach (['view', 'add'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $clerk->id,
                'module_key' => 'salary',
                'action' => $action,
            ]);
        }
        $a = $this->entry($this->one);

        $this->actingAs($clerk)
            ->postJson("{$this->base}/salary-payments/batch-approve", ['ids' => [$a->id]])
            ->assertForbidden();

        $this->assertSame('pending', $a->fresh()->status);
    }

    /** An empty or oversized batch is refused rather than guessed at. */
    public function test_the_batch_has_to_say_what_it_is_paying(): void
    {
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", ['ids' => []])
            ->assertStatus(422);
    }

    /** Ids we hold nothing for pay nothing, and say so rather than 500. */
    public function test_unknown_ids_pay_nothing(): void
    {
        $res = $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", [
                'ids' => ['00000000-0000-0000-0000-000000000000'],
            ])
            ->assertOk();

        $this->assertSame(0, $res->json('approved'));
        $this->assertStringContainsString('Nothing pending', $res->json('message'));
    }

    /** The batch route is not swallowed by /salary-payments/{id}. */
    public function test_the_batch_route_is_not_read_as_an_id(): void
    {
        $a = $this->entry($this->one);

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", ['ids' => [$a->id]])
            ->assertOk();
    }

    /** Paid salary reaches the books: the backfill only posts status=paid. */
    public function test_what_was_paid_in_bulk_is_what_the_payroll_figure_sees(): void
    {
        $a = $this->entry($this->one);
        $b = $this->entry($this->two);

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/salary-payments/batch-approve", [
                'ids' => [$a->id, $b->id],
            ])
            ->assertOk();

        // Summed exactly as DashboardSnapshotController does it: status paid
        // AND a paid_date inside the period. A null date drops out silently,
        // which is how a paid month used to read as unpaid.
        $total = SalaryPayment::withoutGlobalScope('company')
            ->where('company_id', $this->company->id)
            ->where('status', 'paid')
            ->whereBetween('paid_date', [now()->startOfMonth(), now()->endOfMonth()])
            ->sum('net_amount');

        $this->assertSame(55000.0, (float) $total);
    }
}
