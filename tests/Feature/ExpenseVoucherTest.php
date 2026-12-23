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
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Expense vouchers: a rider asks for money from their portal, an admin
 * approves it, and the approval is what posts the expense.
 *
 * The things worth pinning are the ones that cost real money if they slip:
 * the total is the server's arithmetic and not the client's, approval posts
 * exactly one expense against the chosen drawer, a decided voucher cannot be
 * decided twice, and a rider sees their own vouchers and nobody else's.
 */
class ExpenseVoucherTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private User $clerk;

    private User $verifier;

    private Staff $rider;

    private Category $fuel;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'ev-admin@example.test',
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
            $this->company, 'logistics', ['banking', 'staff'], $this->admin,
        );
        $this->admin->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);

        // The middle link. An accountant may check a claim and may not approve
        // it, which is the separation the chain exists to create.
        $this->verifier = User::create([
            'name' => 'Verifier', 'email' => 'ev-verifier@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->verifier->id,
            'role' => 'accountant',
        ]);
        foreach (['view', 'verify'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $this->verifier->id,
                'module_key' => 'expense_vouchers',
                'action' => $action,
            ]);
        }

        $this->clerk = User::create([
            'name' => 'Clerk', 'email' => 'ev-clerk@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->clerk->id,
            'role' => 'accountant',
        ]);
        // An accountant who may see and raise vouchers but not decide them.
        foreach (['view', 'add', 'edit'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id,
                'user_id' => $this->clerk->id,
                'module_key' => 'expense_vouchers',
                'action' => $action,
            ]);
        }

        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'expense_vouchers'],
            ['enabled' => true],
        );

        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 50_000, 'is_active' => true,
        ]);

        $this->fuel = Category::create([
            'company_id' => $this->company->id, 'name' => 'Fuel & Petrol', 'type' => 'expense',
        ]);

        $this->rider = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Ram Bahadur',
            'position' => 'rider',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        // The particulars this company hands out, with the category "Fuel"
        // books to. This is what spares the rider the chart of accounts.
        $this->company->forceFill(['voucher_particulars' => [
            ['label' => 'Fuel', 'amount' => 500, 'category_id' => $this->fuel->id],
            ['label' => 'Parking', 'amount' => null, 'category_id' => null],
        ]])->save();
    }

    /**
     * The admin, on the sanctum guard by name.
     *
     * These tests act as a rider first, and once the staff guard has resolved
     * a user, a bare actingAs() leaves the API routes reading that guard and
     * answering 401 to the admin.
     */
    private function asAdmin(): self
    {
        Sanctum::actingAs($this->admin, ['*']);

        return $this;
    }

    private function asClerk(): self
    {
        Sanctum::actingAs($this->clerk, ['*']);

        return $this;
    }

    private function asVerifier(): self
    {
        Sanctum::actingAs($this->verifier, ['*']);

        return $this;
    }

    /** Walk a voucher through the check, which every approval now needs. */
    private function verified(array $voucher)
    {
        $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/verify")
            ->assertOk();

        return $voucher;
    }

    private function riderRequests(array $particulars, array $extra = [])
    {
        Sanctum::actingAs($this->rider, ['*'], 'staff');

        return $this->postJson('/api/rider/expense-vouchers', $extra + [
            'date' => '2026-09-28',
            'particulars' => $particulars,
        ]);
    }

    public function test_a_rider_requests_a_voucher_and_it_moves_no_money_yet(): void
    {
        $res = $this->riderRequests([
            ['label' => 'Fuel', 'amount' => 500],
            ['label' => 'Parking', 'amount' => 120.5],
        ])->assertCreated();

        $this->assertSame('pending', $res->json('status'));
        // The server adds the lines up; the client never sends a total.
        $this->assertEqualsWithDelta(620.5, (float) $res->json('amount'), 0.01);
        $this->assertMatchesRegularExpression('/^EV-\d{4}-\d{5}$/', $res->json('voucher_no'));
        $this->assertSame($this->rider->id, $res->json('staff_id'));

        // Pending is a request and nothing else: no expense, no money moved.
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
        $this->assertNull($res->json('transaction_id'));
    }

    /** The preset is what turns a rider's "Fuel" into an expense category. */
    public function test_the_preset_carries_its_category_onto_the_request(): void
    {
        $res = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->assertCreated();

        $this->assertSame($this->fuel->id, $res->json('category_id'));
    }

    /** A line the rider typed themselves matches no preset and stays unclassified. */
    public function test_a_typed_particular_leaves_the_category_to_the_approver(): void
    {
        $res = $this->riderRequests([['label' => 'Rope and tarpaulin', 'amount' => 300]])->assertCreated();

        $this->assertNull($res->json('category_id'));
    }

    public function test_approval_posts_the_expense_against_the_chosen_method(): void
    {
        $voucher = $this->verified($this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json());

        $res = $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", [
                'payment_method' => 'cash',
            ])->assertOk();

        $this->assertSame('approved', $res->json('status'));
        $this->assertSame($this->admin->id, $res->json('approved_by'));
        $this->assertNotNull($res->json('approved_at'));

        $transaction = Transaction::where('company_id', $this->company->id)->sole();
        $this->assertSame('expense', $transaction->type);
        $this->assertEqualsWithDelta(500.0, (float) $transaction->amount, 0.01);
        $this->assertSame($this->fuel->id, $transaction->category_id);
        $this->assertSame('cash', $transaction->payment_method);
        // Traceable both ways: the voucher names its expense, the expense
        // quotes the voucher somebody is holding on paper.
        $this->assertSame($transaction->id, $res->json('transaction_id'));
        $this->assertSame($voucher['voucher_no'], $transaction->reference_no);
        $this->assertSame($this->rider->id, $transaction->staff_id);
        $this->assertSame('Fuel', $transaction->particulars);
    }

    /** Nothing is posted until both halves of the booking are settled. */
    public function test_approval_needs_a_category_and_a_payment_method(): void
    {
        $unclassified = $this->verified($this->riderRequests([['label' => 'Rope', 'amount' => 300]])->json());

        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$unclassified['id']}/approve", ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$unclassified['id']}/approve", ['category_id' => $this->fuel->id])
            ->assertStatus(422);

        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
        $this->assertSame('pending', ExpenseVoucher::find($unclassified['id'])->status);
    }

    /** The drawer is checked for funds, exactly as any other expense is. */
    public function test_a_voucher_beyond_the_methods_balance_is_refused(): void
    {
        $voucher = $this->verified($this->riderRequests([['label' => 'Fuel', 'amount' => 80_000]])->json());

        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
        $this->assertSame('pending', ExpenseVoucher::find($voucher['id'])->status);
    }

    /** Approving twice would pay twice. */
    public function test_a_decided_voucher_cannot_be_decided_again(): void
    {
        $voucher = $this->verified($this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json());
        $approve = fn () => $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash']);

        $approve()->assertOk();
        $approve()->assertStatus(422);

        $this->assertSame(1, Transaction::where('company_id', $this->company->id)->count());
    }

    public function test_rejection_records_who_and_why_and_posts_nothing(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        $res = $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/reject", ['reason' => 'No trip that day'])
            ->assertOk();

        $this->assertSame('rejected', $res->json('status'));
        $this->assertSame($this->admin->id, $res->json('rejected_by'));
        $this->assertSame('No trip that day', $res->json('rejection_reason'));
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
    }

    /** Deciding is an approve grant; seeing and raising vouchers is not. */
    public function test_an_accountant_without_approve_cannot_decide_one(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        $this->asClerk()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertStatus(403);

        $this->asClerk()->getJson("{$this->base}/expense-vouchers")->assertOk();
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
    }

    /** A rider's portal shows their own money and nobody else's. */
    public function test_a_rider_sees_only_their_own_vouchers(): void
    {
        $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->assertCreated();

        $other = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Sita Rai', 'position' => 'rider', 'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        Sanctum::actingAs($other, ['*'], 'staff');
        $this->postJson('/api/rider/expense-vouchers', [
            'date' => '2026-09-28',
            'particulars' => [['label' => 'Parking', 'amount' => 50]],
        ])->assertCreated();

        Sanctum::actingAs($this->rider, ['*'], 'staff');
        $rows = $this->getJson('/api/rider/expense-vouchers')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($this->rider->id, $rows[0]['staff_id']);
    }

    /** The request form is offered the company's own particulars. */
    public function test_a_rider_is_served_the_companys_presets(): void
    {
        Sanctum::actingAs($this->rider, ['*'], 'staff');

        $presets = $this->getJson('/api/rider/expense-voucher-presets')->assertOk()->json('data');

        $this->assertSame(['Fuel', 'Parking'], array_column($presets, 'label'));
        $this->assertSame($this->fuel->id, $presets[0]['category_id']);
    }

    /** A voucher that has paid out is not paperwork you can quietly bin. */
    public function test_an_approved_voucher_cannot_be_deleted(): void
    {
        $voucher = $this->verified($this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json());
        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertOk();

        $this->asAdmin()
            ->deleteJson("{$this->base}/expense-vouchers/{$voucher['id']}")
            ->assertStatus(422);

        $this->assertNotNull(ExpenseVoucher::find($voucher['id']));
    }

    /** A line costing nothing is noise, and a voucher of only those is not a voucher. */
    public function test_lines_worth_nothing_are_dropped_and_an_empty_voucher_is_refused(): void
    {
        $res = $this->riderRequests([
            ['label' => 'Fuel', 'amount' => 500],
            ['label' => 'Nothing spent', 'amount' => 0],
        ])->assertCreated();

        $this->assertCount(1, $res->json('particulars'));
        $this->assertEqualsWithDelta(500.0, (float) $res->json('amount'), 0.01);

        $this->riderRequests([['label' => 'Nothing spent', 'amount' => 0]])->assertStatus(422);
    }

    /** A blank label is refused outright rather than silently swallowed. */
    public function test_a_blank_label_is_named_as_the_problem(): void
    {
        $this->riderRequests([['label' => '   ', 'amount' => 900]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('particulars.0.label');
    }

    /** Presets are the admin's to set, and they must be this company's categories. */
    // ===================== The chain: request, check, release =====================

    /** The order is the control. Unchecked money does not move. */
    public function test_an_unverified_voucher_cannot_be_approved(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        $res = $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->assertSame('pending', $res->json('verification_status'));
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
    }

    /** Verification asks for a decision and nothing else. */
    public function test_verifying_records_who_and_when_and_moves_no_money(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        $res = $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/verify", ['note' => 'Receipt seen.'])
            ->assertOk();

        $this->assertSame('verified', $res->json('verification_status'));
        $this->assertSame($this->verifier->id, $res->json('verified_by'));
        $this->assertNotNull($res->json('verified_at'));
        $this->assertSame('Receipt seen.', $res->json('verification_note'));
        // Still a request: the check is not the payment.
        $this->assertSame('pending', $res->json('status'));
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
    }

    /** A failed check blocks approval outright, and says why. */
    public function test_a_failed_verification_cannot_be_approved(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/fail-verification", [
                'reason' => 'No receipt, and the rider was off that day.',
            ])->assertOk();

        $res = $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->assertSame('failed', $res->json('verification_status'));
        $this->assertSame('No receipt, and the rider was off that day.', $res->json('verification_note'));
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
    }

    /** Failing is not rejecting: it stays open so it can be put right. */
    public function test_a_failed_voucher_is_still_a_request_and_can_be_checked_again(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/fail-verification", ['reason' => 'No receipt.'])
            ->assertOk();

        $this->assertSame('pending', ExpenseVoucher::find($voucher['id'])->status);

        $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/verify", ['reason' => 'Receipt produced.'])
            ->assertOk();

        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertOk();
    }

    /** A reason is required, because the next move belongs to somebody else. */
    public function test_failing_a_check_needs_a_reason(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/fail-verification", [])
            ->assertStatus(422);
    }

    /**
     * Two people, or the chain is one person clicking twice. The admin here is
     * a super admin and holds every grant, which is exactly the account this
     * rule has to hold against.
     */
    public function test_the_person_who_verified_cannot_also_approve(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/verify")
            ->assertOk();

        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
    }

    /** Verifying is its own grant — approving does not carry it. */
    public function test_verifying_needs_the_verify_grant(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        // The clerk holds view/add/edit and no verify.
        $this->asClerk()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/verify")
            ->assertStatus(403);
    }

    /** And the verifier, who may check, may not release the money. */
    public function test_the_verifier_cannot_approve_at_all(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

        $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/verify")
            ->assertOk();

        $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertStatus(403);
    }

    /**
     * A check is a statement about a figure. Change the figure and the
     * statement no longer applies — otherwise a voucher checked at 500 could
     * be approved at 50,000 on a decision nobody made.
     */
    public function test_editing_a_checked_voucher_sends_it_back_for_checking(): void
    {
        $voucher = $this->verified($this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json());

        $this->asAdmin()->putJson("{$this->base}/expense-vouchers/{$voucher['id']}", [
            'particulars' => [['label' => 'Fuel', 'amount' => 50_000]],
        ])->assertOk();

        $fresh = ExpenseVoucher::find($voucher['id']);
        $this->assertSame('pending', $fresh->verification_status);
        $this->assertNull($fresh->verified_by);

        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertStatus(422);
    }

    /** The whole history, in order, each step stamped with who and when. */
    public function test_the_log_shows_every_step_with_its_moment(): void
    {
        $voucher = $this->verified($this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json());

        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertOk();

        $rows = $this->asAdmin()
            ->getJson("{$this->base}/expense-vouchers/{$voucher['id']}/log")
            ->assertOk()
            ->json('data');

        $actions = array_column($rows, 'action');
        $this->assertContains('created', $actions);
        $this->assertContains('verified', $actions);
        $this->assertContains('approved', $actions);

        foreach ($rows as $row) {
            $this->assertNotNull($row['created_at'], "{$row['action']} has no timestamp");
        }

        // The rider who raised it is named on their own row, though they are a
        // staff member and not a user.
        $created = collect($rows)->firstWhere('action', 'created');
        $this->assertSame($this->rider->name, $created['performed_by_name']);

        $verified = collect($rows)->firstWhere('action', 'verified');
        $this->assertSame($this->verifier->name, $verified['performed_by_name']);
    }

    // ===================== Filtering the list =====================

    /** A date range narrows to the vouchers dated inside it, ends included. */
    public function test_the_list_filters_by_date_range(): void
    {
        foreach (['2026-09-10', '2026-09-20', '2026-09-30'] as $date) {
            $this->riderRequests([['label' => 'Fuel', 'amount' => 100]], ['date' => $date])
                ->assertCreated();
        }

        $rows = $this->asAdmin()
            ->getJson("{$this->base}/expense-vouchers?from_date=2026-09-20&to_date=2026-09-30")
            ->assertOk()
            ->json('data');

        $dates = array_map(fn ($r) => substr((string) $r['date'], 0, 10), $rows);
        sort($dates);
        $this->assertSame(['2026-09-20', '2026-09-30'], $dates);
    }

    /** Both ends are inclusive — a single day is from and to the same date. */
    public function test_a_single_day_range_returns_that_day(): void
    {
        $this->riderRequests([['label' => 'Fuel', 'amount' => 100]], ['date' => '2026-09-20']);
        $this->riderRequests([['label' => 'Fuel', 'amount' => 100]], ['date' => '2026-09-21']);

        $rows = $this->asAdmin()
            ->getJson("{$this->base}/expense-vouchers?from_date=2026-09-20&to_date=2026-09-20")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('2026-09-20', substr((string) $rows[0]['date'], 0, 10));
    }

    /**
     * The user filter is about a person, not a column: it finds the vouchers
     * somebody raised, checked or released.
     */
    public function test_the_list_filters_by_the_person_who_handled_it(): void
    {
        $checked = $this->riderRequests([['label' => 'Fuel', 'amount' => 100]])->json();
        $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$checked['id']}/verify")
            ->assertOk();

        // A second voucher the verifier never touched.
        $this->riderRequests([['label' => 'Parking', 'amount' => 50]])->assertCreated();

        $rows = $this->asAdmin()
            ->getJson("{$this->base}/expense-vouchers?user_id={$this->verifier->id}")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($checked['id'], $rows[0]['id']);
    }

    /** Approving counts as handling it, the same as checking does. */
    public function test_the_user_filter_finds_what_somebody_approved(): void
    {
        $voucher = $this->verified($this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json());
        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertOk();

        $this->riderRequests([['label' => 'Parking', 'amount' => 50]])->assertCreated();

        $rows = $this->asAdmin()
            ->getJson("{$this->base}/expense-vouchers?user_id={$this->admin->id}")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($voucher['id'], $rows[0]['id']);
    }

    /** Filters combine rather than replace each other. */
    public function test_the_user_and_date_filters_narrow_together(): void
    {
        $old = $this->riderRequests([['label' => 'Fuel', 'amount' => 100]], ['date' => '2026-09-01'])->json();
        $recent = $this->riderRequests([['label' => 'Fuel', 'amount' => 100]], ['date' => '2026-09-25'])->json();

        foreach ([$old, $recent] as $v) {
            $this->asVerifier()
                ->postJson("{$this->base}/expense-vouchers/{$v['id']}/verify")
                ->assertOk();
        }

        $rows = $this->asAdmin()
            ->getJson("{$this->base}/expense-vouchers?user_id={$this->verifier->id}&from_date=2026-09-20")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($recent['id'], $rows[0]['id']);
    }

    /**
     * The filter offers the people who actually appear on vouchers. Built from
     * the vouchers rather than the company's member list, which is a
     * super-admin endpoint this page must never call.
     */
    public function test_the_people_endpoint_lists_only_who_touched_a_voucher(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 100]])->json();
        $this->asVerifier()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/verify")
            ->assertOk();

        $rows = $this->asAdmin()
            ->getJson("{$this->base}/expense-vouchers/people")
            ->assertOk()
            ->json('data');

        $ids = array_column($rows, 'id');
        $this->assertContains($this->verifier->id, $ids);
        // The clerk exists in this company and has touched nothing.
        $this->assertNotContains($this->clerk->id, $ids);
    }

    /** A rider's request names no user, so nobody is invented for it. */
    public function test_a_rider_request_alone_puts_nobody_in_the_people_list(): void
    {
        $this->riderRequests([['label' => 'Fuel', 'amount' => 100]])->assertCreated();

        $rows = $this->asAdmin()
            ->getJson("{$this->base}/expense-vouchers/people")
            ->assertOk()
            ->json('data');

        $this->assertSame([], $rows);
    }

    public function test_presets_are_saved_from_settings_and_scoped_to_the_company(): void
    {
        $this->asAdmin()->putJson($this->base, [
            'voucher_particulars' => [
                ['label' => 'Bike servicing', 'amount' => 1500, 'category_id' => $this->fuel->id],
            ],
        ])->assertOk();

        $this->assertSame('Bike servicing', $this->company->fresh()->voucher_particulars[0]['label']);

        $foreign = Company::create([
            'name' => 'Someone Else',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $theirCategory = Category::create([
            'company_id' => $foreign->id, 'name' => 'Their Fuel', 'type' => 'expense',
        ]);

        $this->asAdmin()->putJson($this->base, [
            'voucher_particulars' => [
                ['label' => 'Fuel', 'category_id' => $theirCategory->id],
            ],
        ])->assertStatus(422);
    }

    // ── Bulk approval ───────────────────────────────────────────────────────

    private function bulkApprove(array $vouchers, array $extra = [])
    {
        return $this->postJson("{$this->base}/expense-vouchers/batch-approve", $extra + [
            'ids' => array_column($vouchers, 'id'),
        ]);
    }

    private function verifiedRequest(array $particulars): array
    {
        return $this->verified($this->riderRequests($particulars)->assertCreated()->json());
    }

    private function assertNothingPosted(): void
    {
        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
        $this->assertSame(0, ExpenseVoucher::where('status', 'approved')->count());
    }

    public function test_bulk_approval_posts_one_expense_for_each_voucher(): void
    {
        $vouchers = [
            $this->verifiedRequest([['label' => 'Fuel', 'amount' => 500]]),
            $this->verifiedRequest([['label' => 'Fuel', 'amount' => 700], ['label' => 'Parking', 'amount' => 50]]),
        ];
        $left = $this->verifiedRequest([['label' => 'Fuel', 'amount' => 90]]);

        $res = $this->asAdmin()->bulkApprove($vouchers, ['payment_method' => 'cash'])->assertOk();

        $this->assertSame(2, $res->json('approved'));
        $this->assertEqualsWithDelta(1250, $res->json('total'), 0.01);
        $this->assertSame(2, Transaction::where('company_id', $this->company->id)->count());

        foreach ($vouchers as $voucher) {
            $row = ExpenseVoucher::find($voucher['id']);
            $this->assertSame('approved', $row->status);
            $this->assertSame($this->admin->id, $row->approved_by);
            $this->assertSame('cash', $row->payment_method);

            $expense = Transaction::findOrFail($row->transaction_id);
            $this->assertSame('expense', $expense->type);
            $this->assertEqualsWithDelta((float) $voucher['amount'], (float) $expense->amount, 0.01);
            $this->assertSame($voucher['voucher_no'], $expense->reference_no);
            $this->assertSame($this->fuel->id, $expense->category_id);
            $this->assertSame($this->rider->id, $expense->staff_id);

            $log = EntryLog::where('entry_id', $voucher['id'])->where('action', 'approved')->sole();
            $this->assertSame($this->admin->id, $log->performed_by);
            $this->assertStringContainsString('Verified by Verifier', $log->notes);
        }

        $this->assertSame('pending', ExpenseVoucher::find($left['id'])->status);
    }

    /** One that cannot be approved stops the lot, and is named. */
    public function test_bulk_approval_is_all_or_nothing(): void
    {
        $good = $this->verifiedRequest([['label' => 'Fuel', 'amount' => 500]]);
        $unchecked = $this->riderRequests([['label' => 'Fuel', 'amount' => 60]])->json();
        $failed = $this->riderRequests([['label' => 'Fuel', 'amount' => 70]])->json();
        $this->asVerifier()->postJson("{$this->base}/expense-vouchers/{$failed['id']}/fail-verification", ['reason' => 'No receipt'])
            ->assertOk();

        $res = $this->asAdmin()->bulkApprove([$good, $unchecked, $failed], ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->assertEqualsCanonicalizing([$unchecked['id'], $failed['id']], array_column($res->json('problems'), 'id'));
        $this->assertStringContainsString('Nothing was approved', $res->json('message'));
        $this->assertNothingPosted();
    }

    public function test_bulk_approval_refuses_what_the_same_person_verified(): void
    {
        $theirs = $this->verifiedRequest([['label' => 'Fuel', 'amount' => 500]]);
        $mine = $this->riderRequests([['label' => 'Fuel', 'amount' => 60]])->json();
        $this->asAdmin()->postJson("{$this->base}/expense-vouchers/{$mine['id']}/verify")->assertOk();

        $res = $this->bulkApprove([$theirs, $mine], ['payment_method' => 'cash'])->assertStatus(422);

        $this->assertSame([$mine['id']], array_column($res->json('problems'), 'id'));
        $this->assertNothingPosted();
    }

    /** Each fits the drawer on its own; together they do not. */
    public function test_bulk_approval_checks_the_total_against_the_balance(): void
    {
        $vouchers = [
            $this->verifiedRequest([['label' => 'Fuel', 'amount' => 30_000]]),
            $this->verifiedRequest([['label' => 'Fuel', 'amount' => 30_000]]),
        ];

        $this->asAdmin()->bulkApprove($vouchers, ['payment_method' => 'cash'])
            ->assertStatus(422)
            ->assertJsonPath('required', 60_000);

        $this->assertNothingPosted();
    }

    /** What is sent fills the gaps; it never replaces what a voucher says. */
    public function test_bulk_approval_fills_in_only_what_is_missing(): void
    {
        $other = Category::create(['company_id' => $this->company->id, 'name' => 'Other', 'type' => 'expense']);
        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'bank', 'label' => 'Bank',
            'opening_balance' => 50_000, 'is_active' => true,
        ]);
        $settled = $this->verifiedRequest([['label' => 'Fuel', 'amount' => 500]]);
        ExpenseVoucher::whereKey($settled['id'])->update(['payment_method' => 'bank']);
        $bare = $this->verifiedRequest([['label' => 'Rope', 'amount' => 300]]);

        $this->asAdmin()->bulkApprove([$settled, $bare])->assertStatus(422);
        $this->bulkApprove([$settled, $bare], ['payment_method' => 'cash'])->assertStatus(422);
        $this->assertNothingPosted();

        $this->bulkApprove([$settled, $bare], ['payment_method' => 'cash', 'category_id' => $other->id])->assertOk();

        $settled = ExpenseVoucher::find($settled['id']);
        $bare = ExpenseVoucher::find($bare['id']);
        $this->assertSame([$this->fuel->id, 'bank'], [$settled->category_id, $settled->payment_method]);
        $this->assertSame([$other->id, 'cash'], [$bare->category_id, $bare->payment_method]);
    }

    /** Sent twice, or listed twice, a voucher is paid once. */
    public function test_bulk_approval_never_pays_a_voucher_twice(): void
    {
        $voucher = $this->verifiedRequest([['label' => 'Fuel', 'amount' => 500]]);

        $this->asAdmin()->bulkApprove([$voucher, $voucher], ['payment_method' => 'cash'])
            ->assertOk()->assertJsonPath('approved', 1);
        $this->bulkApprove([$voucher], ['payment_method' => 'cash'])->assertStatus(422);

        $this->assertSame(1, Transaction::where('company_id', $this->company->id)->count());
    }

    public function test_bulk_approval_needs_the_approve_grant(): void
    {
        $voucher = $this->verifiedRequest([['label' => 'Fuel', 'amount' => 500]]);

        $this->asClerk()->bulkApprove([$voucher], ['payment_method' => 'cash'])->assertStatus(403);
        $this->asVerifier()->bulkApprove([$voucher], ['payment_method' => 'cash'])->assertStatus(403);

        $this->assertNothingPosted();
    }

    public function test_bulk_approval_cannot_reach_another_companys_voucher(): void
    {
        $mine = $this->verifiedRequest([['label' => 'Fuel', 'amount' => 500]]);
        $other = Company::create([
            'name' => 'Elsewhere', 'base_currency_id' => $this->company->base_currency_id,
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
        $foreign = ExpenseVoucher::create([
            'company_id' => $other->id, 'date' => '2026-09-28', 'amount' => 10, 'status' => 'pending',
            'particulars' => [['label' => 'Fuel', 'amount' => 10]],
            'verification_status' => 'verified', 'verified_by' => $this->verifier->id,
        ]);

        $res = $this->asAdmin()->bulkApprove([$mine, ['id' => $foreign->id]], ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->assertSame([$foreign->id], array_column($res->json('problems'), 'id'));
        $this->assertNothingPosted();
    }
}
