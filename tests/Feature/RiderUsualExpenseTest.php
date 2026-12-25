<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\EntryLog;
use App\Models\ExpenseVoucher;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A claim above what the rider usually claims needs an admin.
 *
 * Two people already have to agree on every voucher. What is pinned here is
 * the extra step: which vouchers count as above usual, that only an admin can
 * release one, and that the check never stands in for the two people.
 */
class RiderUsualExpenseTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private User $verifier;

    /** May approve vouchers, and is not an admin. */
    private User $manager;

    private Staff $rider;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $owner = $this->user('Owner', 'super_admin');
        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $owner->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}/expense-vouchers";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'staff'], $owner,
        );

        $this->admin = $this->member('Admin', 'company_admin', ['view', 'edit', 'verify', 'approve']);
        $this->manager = $this->member('Manager', 'hr_manager', ['view', 'verify', 'approve']);
        $this->verifier = $this->member('Verifier', 'accountant', ['view', 'verify']);

        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'expense_vouchers'],
            ['enabled' => true],
        );
        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 50_000, 'is_active' => true,
        ]);
        Category::create(['company_id' => $this->company->id, 'name' => 'Fuel', 'type' => 'expense']);

        $this->rider = $this->staff('Ram Bahadur', 'Rider');
    }

    private function user(string $name, string $role): User
    {
        return User::create([
            'name' => $name, 'email' => mb_strtolower($name).'@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    private function member(string $name, string $role, array $actions): User
    {
        $user = $this->user($name, 'user');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'role' => $role]);
        foreach ($actions as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id, 'user_id' => $user->id,
                'module_key' => 'expense_vouchers', 'action' => $action,
            ]);
        }

        return $user;
    }

    private function staff(string $name, string $position): Staff
    {
        return Staff::create([
            'company_id' => $this->company->id, 'name' => $name, 'position' => $position,
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    /** A claim already on file. */
    private function claim(string $date, array $lines, array $extra = []): ExpenseVoucher
    {
        $particulars = [];
        foreach ($lines as $label => $amount) {
            $particulars[] = ['label' => $label, 'amount' => $amount];
        }

        return ExpenseVoucher::create($extra + [
            'company_id' => $this->company->id,
            'staff_id' => $this->rider->id,
            'date' => $date,
            'particulars' => $particulars,
            'amount' => array_sum($lines),
            'status' => 'pending',
        ]);
    }

    /** Petrol on each of the $days days before 1 December. */
    private function history(float $amount = 350, int $days = 6): void
    {
        for ($i = 1; $i <= $days; $i++) {
            $this->claim(CarbonImmutable::parse('2026-12-01')->subDays($i)->toDateString(), ['Petrol' => $amount]);
        }
    }

    private function check(ExpenseVoucher $voucher): ?array
    {
        Sanctum::actingAs($this->admin, ['*']);

        return $this->getJson("{$this->base}/{$voucher->id}")->assertOk()->json('usual_check');
    }

    private function approveAs(User $user, ExpenseVoucher $voucher)
    {
        Sanctum::actingAs($user, ['*']);

        return $this->postJson("{$this->base}/{$voucher->id}/approve", [
            'payment_method' => 'cash',
            'category_id' => Category::where('company_id', $this->company->id)->where('name', 'Fuel')->value('id'),
        ]);
    }

    private function verified(ExpenseVoucher $voucher, ?User $by = null): ExpenseVoucher
    {
        Sanctum::actingAs($by ?? $this->verifier, ['*']);
        $this->postJson("{$this->base}/{$voucher->id}/verify")->assertOk();

        return $voucher;
    }

    // ── What counts as above usual ──────────────────────────────────────────

    public function test_a_claim_at_the_median_is_not_above_it_and_one_over_is(): void
    {
        $this->history(350);

        $same = $this->check($this->claim('2026-12-01', ['petrol' => 350]));
        $this->assertFalse($same['above_usual']);
        $this->assertEqualsWithDelta(350, $same['lines'][0]['usual'], 0.001);

        $over = $this->check($this->claim('2026-12-02', ['Ptrol' => 351]));
        $this->assertTrue($over['above_usual']);
        $this->assertEqualsWithDelta(351, $over['lines'][0]['day_total'], 0.001);
    }

    /** One unusual day does not move a median, which is why it is one. */
    public function test_the_usual_amount_is_the_median_and_not_the_average(): void
    {
        $this->history(350, 6);
        $this->claim('2026-11-20', ['Petrol' => 4800]);

        $check = $this->check($this->claim('2026-12-01', ['Petrol' => 400]));

        $this->assertTrue($check['above_usual']);
        $this->assertEqualsWithDelta(350, $check['lines'][0]['usual'], 0.001);
    }

    public function test_each_kind_of_expense_is_measured_on_its_own(): void
    {
        $this->history(350);

        $check = $this->check($this->claim('2026-12-01', ['Petrol' => 350, 'Parking' => 500]));

        $this->assertFalse($check['above_usual']);
        $this->assertNull(collect($check['lines'])->firstWhere('type', 'parking')['usual']);
    }

    /** Two ordinary claims that add up to double are flagged on the second. */
    public function test_splitting_a_claim_over_one_day_does_not_hide_it(): void
    {
        $this->history(350);

        $first = $this->claim('2026-12-01', ['Petrol' => 350]);
        $this->travel(1)->hours();
        $second = $this->claim('2026-12-01', ['Petrol' => 350]);

        $this->assertFalse($this->check($first)['above_usual']);
        $this->assertTrue($this->check($second)['above_usual']);
        $this->assertEqualsWithDelta(700, $this->check($second)['lines'][0]['day_total'], 0.001);
    }

    /** Somebody who fills up twice every day is not above usual for doing it. */
    public function test_a_rider_who_claims_twice_a_day_has_a_usual_day_of_two_claims(): void
    {
        $this->history(300);
        $this->history(300);

        $this->claim('2026-12-01', ['Petrol' => 300]);
        $this->travel(1)->hours();

        $this->assertFalse($this->check($this->claim('2026-12-01', ['Petrol' => 300]))['above_usual']);
    }

    public function test_under_five_earlier_days_there_is_no_usual_amount(): void
    {
        $this->history(350, 4);

        $check = $this->check($this->claim('2026-12-01', ['Petrol' => 900]));

        $this->assertFalse($check['above_usual']);
        $this->assertNull($check['lines'][0]['usual']);
        $this->assertSame(4, $check['lines'][0]['days']);
    }

    /** What the office refused does not raise what is usual. */
    public function test_rejected_and_failed_claims_do_not_count(): void
    {
        $this->history(350, 5);
        for ($day = 10; $day <= 17; $day++) {
            $this->claim("2026-11-{$day}", ['Petrol' => 900], $day % 2
                ? ['status' => 'rejected']
                : ['verification_status' => 'failed']);
        }

        $check = $this->check($this->claim('2026-12-01', ['Petrol' => 400]));

        $this->assertTrue($check['above_usual']);
        $this->assertSame(5, $check['lines'][0]['days']);
    }

    public function test_claims_older_than_ninety_days_and_other_riders_do_not_count(): void
    {
        for ($day = 1; $day <= 6; $day++) {
            $this->claim("2026-08-0{$day}", ['Petrol' => 200]);
        }
        $other = $this->staff('Sita', 'Rider');
        for ($day = 10; $day <= 16; $day++) {
            $this->claim("2026-11-{$day}", ['Petrol' => 200], ['staff_id' => $other->id]);
        }

        $this->assertSame(0, $this->check($this->claim('2026-12-01', ['Petrol' => 350]))['lines'][0]['days']);
    }

    /** Office purchases vary by nature; the rule is about riders. */
    public function test_only_riders_are_measured(): void
    {
        $clerk = $this->staff('Office clerk', 'Office');

        $this->assertNull($this->check($this->claim('2026-12-01', ['Petrol' => 900], ['staff_id' => $clerk->id])));
        $this->assertNull($this->check($this->claim('2026-12-01', ['Petrol' => 900], ['staff_id' => null])));
    }

    // ── Who may approve ─────────────────────────────────────────────────────

    public function test_only_an_admin_can_approve_a_claim_above_usual(): void
    {
        $this->history(350);
        $voucher = $this->verified($this->claim('2026-12-01', ['Petrol' => 700]));

        $this->approveAs($this->manager, $voucher)
            ->assertStatus(403)
            ->assertJsonPath('above_usual', true)
            ->assertJsonPath('message', 'This is above what the rider usually claims '
                .'(Petrol Rs 700 against the usual Rs 350), so an admin has to approve it.');
        $this->assertSame('pending', $voucher->fresh()->status);
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());

        $this->approveAs($this->admin, $voucher)->assertOk();
        $this->assertSame('approved', $voucher->fresh()->status);

        $note = EntryLog::where('entry_id', $voucher->id)->where('action', 'approved')->value('notes');
        $this->assertStringContainsString('Petrol Rs 700 against the usual Rs 350', $note);
    }

    public function test_an_ordinary_claim_is_approved_as_before(): void
    {
        $this->history(350);
        $voucher = $this->verified($this->claim('2026-12-01', ['Petrol' => 350]));

        $this->approveAs($this->manager, $voucher)->assertOk();
    }

    /** The admin is a second person, not a way round needing one. */
    public function test_an_admin_who_verified_it_still_cannot_approve_it(): void
    {
        $this->history(350);
        $voucher = $this->verified($this->claim('2026-12-01', ['Petrol' => 700]), $this->admin);

        $this->approveAs($this->admin, $voucher)->assertStatus(422);
        $this->assertSame('pending', $voucher->fresh()->status);
    }

    public function test_anyone_who_may_approve_can_still_reject_one(): void
    {
        $this->history(350);
        $voucher = $this->claim('2026-12-01', ['Petrol' => 700]);

        Sanctum::actingAs($this->manager, ['*']);
        $this->postJson("{$this->base}/{$voucher->id}/reject", ['reason' => 'No such trip'])->assertOk();
    }

    // ── What people are shown ───────────────────────────────────────────────

    public function test_the_rider_is_told_when_they_send_one(): void
    {
        $this->history(350);

        Sanctum::actingAs($this->rider, ['*'], 'staff');
        $claim = [
            'date' => '2026-12-01',
            'particulars' => [['label' => 'Petrol', 'amount' => 600]],
        ];
        $this->postJson('/api/rider/expense-vouchers', $claim)->assertStatus(422)->assertJsonPath('needs_reason', true);
        $sent = $this->postJson('/api/rider/expense-vouchers', $claim + ['above_usual_reason' => 'Two trips to Banepa'])->assertCreated();

        $this->assertTrue($sent->json('usual_check.above_usual'));
        $this->assertTrue($this->getJson('/api/rider/expense-vouchers')->assertOk()
            ->json('data.0.usual_check.above_usual'));
        // Shown, never stored: the voucher itself saves as it always did.
        $this->assertArrayNotHasKey('usual_check', ExpenseVoucher::find($sent->json('id'))->getAttributes());
    }

    public function test_the_list_carries_the_comparison(): void
    {
        $this->history(350);
        $over = $this->claim('2026-12-01', ['Petrol' => 700]);

        Sanctum::actingAs($this->admin, ['*']);
        $rows = collect($this->getJson($this->base)->assertOk()->json('data'));

        $this->assertSame([$over->id], $rows->where('usual_check.above_usual', true)->pluck('id')->values()->all());
    }

    public function test_the_analysis_gives_each_riders_usual_and_how_often_they_passed_it(): void
    {
        $this->history(350, 6);
        $this->claim('2026-12-01', ['Petrol' => 700, 'Parking' => 20]);
        $this->claim('2026-12-02', ['Petrol' => 300], ['status' => 'approved']);

        Sanctum::actingAs($this->manager, ['*']);
        $rows = collect($this->getJson("{$this->base}/rider-usual?from_date=2026-11-25&to_date=2026-12-02")
            ->assertOk()->json('data'))->keyBy('type');

        $petrol = $rows['petrol'];
        $this->assertSame('Ram Bahadur', $petrol['staff_name']);
        $this->assertSame(8, $petrol['vouchers']);
        $this->assertEqualsWithDelta(350, $petrol['usual'], 0.001);
        $this->assertEqualsWithDelta(700, $petrol['highest'], 0.001);
        $this->assertSame(1, $petrol['above_count']);
        $this->assertEqualsWithDelta(350, $petrol['above_amount'], 0.001);
        $this->assertEqualsWithDelta(300, $petrol['approved_total'], 0.001);
        $this->assertEqualsWithDelta(2800, $petrol['pending_total'], 0.001);
        $this->assertFalse($rows['parking']['enough_history']);
    }

    public function test_the_analysis_is_closed_to_other_companies(): void
    {
        $stranger = $this->user('Stranger', 'user');
        Sanctum::actingAs($stranger, ['*']);

        $this->getJson("{$this->base}/rider-usual")->assertStatus(403);
    }

    /** Bulk approval is not a way round the admin. */
    public function test_a_bulk_approval_leaves_an_above_usual_claim_to_an_admin(): void
    {
        $this->history(350);
        $usual = $this->verified($this->claim('2026-12-01', ['Petrol' => 350]));
        $above = $this->verified($this->claim('2026-12-02', ['Petrol' => 700]));
        $body = [
            'ids' => [$usual->id, $above->id],
            'payment_method' => 'cash',
            'category_id' => Category::where('company_id', $this->company->id)->where('name', 'Fuel')->value('id'),
        ];

        Sanctum::actingAs($this->manager, ['*']);
        $res = $this->postJson("{$this->base}/batch-approve", $body)->assertStatus(422);
        $this->assertSame([$above->id], array_column($res->json('problems'), 'id'));
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());

        Sanctum::actingAs($this->admin, ['*']);
        $this->postJson("{$this->base}/batch-approve", $body)->assertOk()->assertJsonPath('approved', 2);
        $this->assertStringContainsString(
            'Above usual, approved by an admin',
            EntryLog::where('entry_id', $above->id)->where('action', 'approved')->sole()->notes,
        );
    }
}
