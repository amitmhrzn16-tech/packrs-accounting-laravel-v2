<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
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
 * Bulk approve used to fire one PUT per entry from the browser. With a 60/min
 * write limit and companies carrying hundreds of pending rows, most of the
 * burst came back 429 and the books were left half-approved. One request now.
 */
class TransactionBatchApproveTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Approver', 'email' => 'approver@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Batch Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', [], $this->user);
        $this->user->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'role' => 'company_admin',
        ]);

        Sanctum::actingAs($this->user);
        $this->base = "/api/companies/{$this->company->id}";
    }

    private function category(): Category
    {
        return Category::firstOrCreate(
            ['company_id' => $this->company->id, 'name' => 'Fuel', 'type' => 'expense'],
            ['created_by_id' => $this->user->id],
        );
    }

    private function txn(string $status = 'pending', string $type = 'expense'): Transaction
    {
        return Transaction::create([
            'company_id' => $this->company->id,
            'type' => $type,
            'amount' => 100,
            'date' => '2026-07-01',
            'particulars' => 'test',
            'status' => $status,
            'created_by_id' => $this->user->id,
        ]);
    }

    public function test_many_entries_are_approved_in_one_request(): void
    {
        $ids = collect(range(1, 5))->map(fn () => $this->txn()->id)->all();

        $res = $this->postJson("{$this->base}/transactions/batch-approve", ['ids' => $ids]);

        $res->assertOk()->assertJsonPath('approved', 5);

        foreach ($ids as $id) {
            $this->assertSame('approved', Transaction::find($id)->status);
        }
    }

    /**
     * Re-approving would rewrite the approver and timestamp and log a second
     * approval that never happened.
     */
    public function test_already_approved_entries_are_left_alone(): void
    {
        $pending = $this->txn();
        $approved = $this->txn('approved');
        $originalApprovedAt = $approved->approved_at;

        $res = $this->postJson("{$this->base}/transactions/batch-approve", [
            'ids' => [$pending->id, $approved->id],
        ]);

        $res->assertOk()->assertJsonPath('approved', 1);
        $this->assertSame($originalApprovedAt, $approved->fresh()->approved_at);
    }

    public function test_nothing_pending_is_not_an_error(): void
    {
        $approved = $this->txn('approved');

        $this->postJson("{$this->base}/transactions/batch-approve", ['ids' => [$approved->id]])
            ->assertOk()
            ->assertJsonPath('approved', 0);
    }

    /** Ids from another company must not be reachable. */
    public function test_other_companies_entries_are_not_touched(): void
    {
        $other = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);
        $foreign = Transaction::create([
            'company_id' => $other->id, 'type' => 'expense', 'amount' => 50,
            'date' => '2026-07-01', 'particulars' => 'x', 'status' => 'pending',
            'created_by_id' => $this->user->id,
        ]);

        $this->postJson("{$this->base}/transactions/batch-approve", ['ids' => [$foreign->id]])
            ->assertOk()
            ->assertJsonPath('approved', 0);

        $this->assertSame('pending', $foreign->fresh()->status);
    }

    /**
     * staff_id used an unscoped `exists:staff,id`, so an id belonging to
     * another company validated and the entry got tied to someone who doesn't
     * work there. vehicle_id already scoped to the company; this now matches.
     */
    public function test_a_staff_id_from_another_company_is_rejected(): void
    {
        $other = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);
        $foreignStaff = Staff::create([
            'company_id' => $other->id, 'name' => 'Not Ours',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->user->id,
        ]);

        $this->postJson("{$this->base}/transactions", [
            'type' => 'expense', 'amount' => 100, 'date' => '2026-07-01',
            'category_id' => $this->category()->id, 'particulars' => 'x',
            'staff_id' => $foreignStaff->id,
        ])->assertStatus(422)->assertJsonValidationErrors('staff_id');
    }

    /** A rider from this company still attaches. */
    public function test_a_staff_id_from_this_company_is_accepted(): void
    {
        $ours = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Our Rider',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->user->id,
        ]);

        $res = $this->postJson("{$this->base}/transactions", [
            'type' => 'expense', 'amount' => 100, 'date' => '2026-07-01',
            'category_id' => $this->category()->id, 'particulars' => 'fuel',
            'staff_id' => $ours->id,
        ]);

        $res->assertSuccessful();
        $this->assertDatabaseHas('transactions', [
            'company_id' => $this->company->id,
            'staff_id' => $ours->id,
        ]);
    }

    public function test_ids_are_required(): void
    {
        $this->postJson("{$this->base}/transactions/batch-approve", ['ids' => []])
            ->assertStatus(422);
    }

    /** A single write, so a large batch can't be throttled into a half state. */
    public function test_a_large_batch_is_one_request(): void
    {
        $ids = collect(range(1, 120))->map(fn () => $this->txn()->id)->all();

        $this->postJson("{$this->base}/transactions/batch-approve", ['ids' => $ids])
            ->assertOk()
            ->assertJsonPath('approved', 120);

        $this->assertSame(0, Transaction::where('company_id', $this->company->id)
            ->where('status', 'pending')->count());
    }
}
