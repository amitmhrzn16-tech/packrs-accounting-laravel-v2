<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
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
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();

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
        $unclassified = $this->riderRequests([['label' => 'Rope', 'amount' => 300]])->json();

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
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 80_000]])->json();

        $this->asAdmin()
            ->postJson("{$this->base}/expense-vouchers/{$voucher['id']}/approve", ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->assertSame(0, Transaction::where('company_id', $this->company->id)->count());
        $this->assertSame('pending', ExpenseVoucher::find($voucher['id'])->status);
    }

    /** Approving twice would pay twice. */
    public function test_a_decided_voucher_cannot_be_decided_again(): void
    {
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();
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
        $voucher = $this->riderRequests([['label' => 'Fuel', 'amount' => 500]])->json();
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
}
