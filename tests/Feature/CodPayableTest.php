<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * COD collected for a vendor and not yet paid out is money the courier owes,
 * so the Payables screen now reads it as a payable.
 *
 * Nothing is copied anywhere to make that happen. Payables composes its list
 * from the sources themselves, and this adds a seventh: the cashouts that are
 * still `pending`. So the removal on approval is not a step somebody has to
 * remember or a sync that can lag — approving moves the cashout to `completed`
 * and it simply stops matching.
 *
 * What is pinned here is the contract the screen leans on. If a cashout ever
 * stayed `pending` after approval, or `?status=pending` began returning
 * completed ones, Payables would go on showing a debt the company has already
 * settled — and the figure people budget from would be wrong.
 */
class CodPayableTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'cod-payable@example.test',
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
            $this->company, 'logistics', ['banking', 'cod_cashout'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);

        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 500_000, 'is_active' => true,
        ]);
        Vendor::create([
            'company_id' => $this->company->id, 'name' => 'Acme Traders',
            'phone' => '9811111111', 'created_by' => $this->admin->id,
        ]);
    }

    /** A settlement owed to a vendor: 10,000 collected, 9,300 payable. */
    private function createCashout(string $date = '2026-09-20'): CodCashout
    {
        // Identified from the response, not by "the newest row": two created in
        // the same second are indistinguishable by created_at, and picking the
        // wrong one made this test lie about which cashout had been settled.
        $id = $this->actingAs($this->admin)
            ->postJson("{$this->base}/cod-cashouts", [
                'vendor_name' => 'Acme Traders',
                'date' => $date,
                'collection_amount' => 10_000,
                'total_cod_payment' => 10_000,
                'cashout_amount' => 9_300,
                'commission' => 500,
                'inside_valley_charges' => 200,
                'payment_method' => 'cash',
                'reference_no' => 'COD-'.uniqid(),
            ])->assertCreated()->json('id');

        return CodCashout::where('company_id', $this->company->id)->findOrFail($id);
    }

    /** @return array<int, array<string, mixed>> the rows Payables would read */
    private function pendingRows(): array
    {
        return $this->actingAs($this->admin)
            ->getJson("{$this->base}/cod-cashouts?status=pending")
            ->assertOk()
            ->json('data');
    }

    public function test_an_unpaid_cashout_is_owed_to_the_vendor(): void
    {
        $cashout = $this->createCashout();

        $rows = $this->pendingRows();

        $this->assertCount(1, $rows);
        $this->assertSame($cashout->id, $rows[0]['id']);
        $this->assertSame('Acme Traders', $rows[0]['vendor_name']);
        // The payable is the net payout, not the COD collected: the courier
        // keeps its commission and charges, so 9,300 is what it owes.
        $this->assertEqualsWithDelta(9_300, (float) $rows[0]['cashout_amount'], 0.01);
    }

    /** The whole point: approval settles it, so it leaves payables. */
    public function test_approving_takes_it_out_of_payables(): void
    {
        $cashout = $this->createCashout();
        $this->assertCount(1, $this->pendingRows());

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/cod-cashouts/{$cashout->id}/approve")
            ->assertOk();

        $this->assertSame('completed', $cashout->fresh()->status);
        $this->assertSame([], $this->pendingRows());
    }

    /** And it is still on the books as settled, not vanished. */
    public function test_an_approved_cashout_is_still_there_as_completed(): void
    {
        $cashout = $this->createCashout();
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/cod-cashouts/{$cashout->id}/approve")
            ->assertOk();

        $completed = $this->actingAs($this->admin)
            ->getJson("{$this->base}/cod-cashouts?status=completed")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $completed);
        $this->assertSame($cashout->id, $completed[0]['id']);
    }

    /** One vendor settled does not clear what is owed to another. */
    public function test_settling_one_vendor_leaves_the_others_owed(): void
    {
        $first = $this->createCashout('2026-09-20');
        $second = $this->createCashout('2026-09-21');

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/cod-cashouts/{$first->id}/approve")
            ->assertOk();

        $rows = $this->pendingRows();
        $this->assertCount(1, $rows);
        $this->assertSame($second->id, $rows[0]['id']);
    }

    /** Payables reads a date range, and the pending filter survives it. */
    public function test_the_date_range_narrows_what_is_owed(): void
    {
        $this->createCashout('2026-09-01');
        $recent = $this->createCashout('2026-09-25');

        $rows = $this->actingAs($this->admin)
            ->getJson("{$this->base}/cod-cashouts?status=pending&start_date=2026-09-20&end_date=2026-09-30")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($recent->id, $rows[0]['id']);
    }
}
