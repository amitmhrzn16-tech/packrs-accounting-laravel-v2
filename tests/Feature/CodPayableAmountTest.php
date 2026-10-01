<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * What a COD settlement says it owes the vendor.
 *
 * Reported as the pending COD amount not showing in Payables. The rows were
 * there; the figure was zero. A settlement drafted by the DMS sync writes the
 * collection and the commission off the panel's package list and leaves
 * cashout_amount at its default of 0 — and both Payables and the COD Cashout
 * screen read that column directly. Money owed, displayed as nothing, in the
 * two places somebody would look to find out how much.
 */
class CodPayableAmountTest extends TestCase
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
            'name' => 'Admin', 'email' => 'cod-payable@example.test',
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
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'cod_cashout'],
            ['enabled' => true],
        );
    }

    /** A settlement exactly as the DMS sync drafts one: no cashout_amount. */
    private function drafted(array $extra = []): CodCashout
    {
        return CodCashout::create(array_merge([
            'company_id' => $this->company->id,
            'vendor_name' => 'Acme Traders',
            'date' => '2026-09-10',
            'collection_amount' => 10_000,
            'commission' => 800,
            'status' => 'pending',
            'description' => 'Drafted from DMS sync · 40 package(s) delivered',
            'created_by' => $this->admin->id,
        ], $extra));
    }

    /**
     * The bug, in one assertion. Collection less commission, not zero.
     */
    public function test_a_drafted_settlement_owes_the_collection_less_its_charges(): void
    {
        $cashout = $this->drafted();

        $this->assertSame(0.0, (float) $cashout->cashout_amount);
        $this->assertSame(9200.0, $cashout->net_payable);
    }

    /** Every charge comes off, not only the commission. */
    public function test_all_the_charges_come_off(): void
    {
        $cashout = $this->drafted([
            'inside_valley_charges' => 100,
            'outside_valley_charges' => 50,
            'banking_charges' => 25,
            'cancellation_charges' => 10,
            'additional_charges' => 15,
        ]);

        // 10000 - (800 + 100 + 50 + 25 + 10 + 15)
        $this->assertSame(9000.0, $cashout->net_payable);
    }

    /**
     * A figure somebody entered is theirs. It is the agreed payout, and
     * recomputing it would quietly overrule whoever typed it.
     */
    public function test_an_entered_payout_is_not_recomputed(): void
    {
        $cashout = $this->drafted(['cashout_amount' => 8_750]);

        $this->assertSame(8750.0, $cashout->net_payable);
    }

    /** The form writes total_cod_payment; the DMS draft writes collection. */
    public function test_either_column_can_hold_the_cod_taken(): void
    {
        $cashout = $this->drafted(['collection_amount' => 0, 'total_cod_payment' => 10_000]);

        $this->assertSame(9200.0, $cashout->net_payable);
    }

    /**
     * Never negative. Charges over the collection means a settlement mid-entry
     * or miskeyed, and a negative payable is not money the courier is owed.
     */
    public function test_charges_beyond_the_collection_do_not_go_negative(): void
    {
        $cashout = $this->drafted(['collection_amount' => 500, 'commission' => 800]);

        $this->assertSame(0.0, $cashout->net_payable);
    }

    /** It reaches the screen, which is where it was missing. */
    public function test_the_list_serves_the_payable_figure(): void
    {
        $this->drafted();

        $row = $this->actingAs($this->admin)
            ->getJson("{$this->base}/cod-cashouts")
            ->assertOk()
            ->json('data.0');

        $this->assertSame(9200.0, (float) $row['net_payable']);
        // The stored column is untouched: this is a derivation, not a rewrite.
        $this->assertSame(0.0, (float) $row['cashout_amount']);
    }

    /** Approving still takes it out of the pending set that payables reads. */
    public function test_approving_removes_it_from_pending(): void
    {
        $cashout = $this->drafted();

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/cod-cashouts/{$cashout->id}/approve")
            ->assertOk();

        $pending = $this->actingAs($this->admin)
            ->getJson("{$this->base}/cod-cashouts?status=pending")
            ->assertOk()
            ->json('data');

        $this->assertSame([], $pending);
    }
}
