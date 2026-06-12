<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\FixedAsset;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Covers the logistics feature set: rider attribution on COD cashouts,
 * the COD reconciliation / delivery profitability / vehicle cost reports,
 * and the per-vendor settlement statement.
 */
class LogisticsReportsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private Staff $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Logistics Tester',
            'email' => 'logistics-tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Logistics Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company,
            'logistics',
            ['banking', 'payroll', 'fixed_assets'],
            $this->user,
        );
        $this->user->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        $this->rider = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Ram Rider',
            'position' => 'Rider',
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        $this->actingAs($this->user);
    }

    private function makeCashout(array $overrides = []): CodCashout
    {
        return CodCashout::create(array_merge([
            'company_id' => $this->company->id,
            'vendor_name' => 'Acme Vendor',
            'date' => '2026-06-01',
            'collection_amount' => 10_000,
            'total_cod_payment' => 10_000,
            'cashout_amount' => 9_300,
            'commission' => 500,
            'inside_valley_charges' => 100,
            'outside_valley_charges' => 50,
            'banking_charges' => 25,
            'cancellation_charges' => 0,
            'additional_charges' => 25,
            'payment_method' => 'cash',
            'reference_no' => 'COD-' . uniqid(),
            'status' => 'completed',
            'created_by' => $this->user->id,
        ], $overrides));
    }

    public function test_cod_cashout_stores_and_filters_by_rider(): void
    {
        $resp = $this->postJson("/api/companies/{$this->company->id}/cod-cashouts", [
            'vendor_name' => 'Acme Vendor',
            'staff_id' => $this->rider->id,
            'date' => '2026-06-01',
            'collection_amount' => 5000,
            'total_cod_payment' => 5000,
            'cashout_amount' => 4800,
            'commission' => 200,
            'reference_no' => 'COD-RIDER-1',
        ]);
        $resp->assertCreated();
        $this->assertSame($this->rider->id, $resp->json('staff_id'));

        $this->makeCashout(['staff_id' => null, 'reference_no' => 'COD-NORIDER']);

        $list = $this->getJson("/api/companies/{$this->company->id}/cod-cashouts?staff_id={$this->rider->id}");
        $list->assertOk();
        $this->assertCount(1, $list->json('data'));
        $this->assertSame('Ram Rider', $list->json('data.0.staff.name'));
    }

    public function test_cod_cashout_rejects_rider_from_another_company(): void
    {
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $other = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'created_by_id' => $this->user->id,
        ]);
        $foreignStaff = Staff::create([
            'company_id' => $other->id,
            'name' => 'Foreign Rider',
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        $this->postJson("/api/companies/{$this->company->id}/cod-cashouts", [
            'vendor_name' => 'Acme Vendor',
            'staff_id' => $foreignStaff->id,
            'date' => '2026-06-01',
            'collection_amount' => 5000,
            'cashout_amount' => 4800,
            'reference_no' => 'COD-FOREIGN',
        ])->assertStatus(422);
    }

    public function test_cod_reconciliation_report(): void
    {
        DailyCashPayment::create([
            'company_id' => $this->company->id,
            'staff_id' => $this->rider->id,
            'date' => '2026-06-01',
            'amount' => 10_000,
            'category' => 'rider_collection',
            'payment_method' => 'cash',
            'status' => 'approved',
            'created_by' => $this->user->id,
        ]);

        $this->makeCashout(['staff_id' => $this->rider->id, 'status' => 'completed']);
        $this->makeCashout([
            'vendor_name' => 'Beta Vendor',
            'status' => 'pending',
            'cashout_amount' => 2_000,
            'total_cod_payment' => 2_100,
            'commission' => 100,
            'inside_valley_charges' => 0,
            'outside_valley_charges' => 0,
            'banking_charges' => 0,
            'additional_charges' => 0,
            'reference_no' => 'COD-BETA',
        ]);

        $resp = $this->getJson("/api/companies/{$this->company->id}/reports/cod-reconciliation?start_date=2026-06-01&end_date=2026-06-30");
        $resp->assertOk();

        $this->assertEquals(10_000.0, $resp->json('summary.cod_collected'));
        $this->assertEquals(12_100.0, $resp->json('summary.total_cod_payment'));
        $this->assertEquals(800.0, $resp->json('summary.total_charges_earned'));
        $this->assertEquals(9_300.0, $resp->json('summary.completed_cashout'));
        $this->assertEquals(2_000.0, $resp->json('summary.pending_cashout'));
        $this->assertEquals(700.0, $resp->json('summary.held_balance'));

        $this->assertCount(2, $resp->json('by_vendor'));
        $riderRow = collect($resp->json('by_rider'))->firstWhere('staff_id', $this->rider->id);
        $this->assertNotNull($riderRow);
        $this->assertEquals(10_000.0, $riderRow['collected']);
        $this->assertEquals(9_300.0, $riderRow['cashout_attributed']);
    }

    public function test_vendor_settlement_statement(): void
    {
        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Acme Vendor',
            'vendor_type' => 'client',
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        $this->makeCashout(['staff_id' => $this->rider->id]);
        $this->makeCashout([
            'date' => '2026-06-05',
            'status' => 'pending',
            'cashout_amount' => 1_900,
            'total_cod_payment' => 2_000,
            'commission' => 100,
            'inside_valley_charges' => 0,
            'outside_valley_charges' => 0,
            'banking_charges' => 0,
            'additional_charges' => 0,
            'reference_no' => 'COD-2',
        ]);
        // Different vendor — must not appear on the statement.
        $this->makeCashout(['vendor_name' => 'Beta Vendor', 'reference_no' => 'COD-OTHER']);

        $resp = $this->getJson("/api/companies/{$this->company->id}/vendors/{$vendor->id}/statement?start_date=2026-06-01&end_date=2026-06-30");
        $resp->assertOk();

        $this->assertSame('Acme Vendor', $resp->json('vendor.name'));
        $this->assertCount(2, $resp->json('lines'));
        $this->assertEquals(12_000.0, $resp->json('totals.total_cod_payment'));
        $this->assertEquals(800.0, $resp->json('totals.total_charges'));
        $this->assertEquals(11_200.0, $resp->json('totals.net_cashout'));
        $this->assertEquals(9_300.0, $resp->json('totals.completed_cashout'));
        $this->assertEquals(1_900.0, $resp->json('totals.pending_cashout'));
        $this->assertSame('Ram Rider', $resp->json('lines.0.staff_name'));
    }

    public function test_transaction_accepts_vehicle_and_vehicle_costs_report(): void
    {
        $bike = FixedAsset::create([
            'company_id' => $this->company->id,
            'code' => 'VEH-001',
            'name' => 'Delivery Bike 1',
            'acquisition_date' => '2026-01-01',
            'acquisition_cost' => 250_000,
            'useful_life_months' => 60,
            'method' => 'straight_line',
            'created_by' => $this->user->id,
        ]);

        $fuel = Category::create(['company_id' => $this->company->id, 'name' => 'Fuel', 'type' => 'expense']);
        $repair = Category::create(['company_id' => $this->company->id, 'name' => 'Vehicle Maintenance', 'type' => 'expense']);

        $resp = $this->postJson("/api/companies/{$this->company->id}/transactions", [
            'type' => 'expense',
            'amount' => 1_500,
            'category_id' => $fuel->id,
            'date' => '2026-06-02',
            'payment_method' => 'cash',
            'particulars' => 'Petrol',
            'vehicle_id' => $bike->id,
        ]);
        $resp->assertCreated();
        $this->assertEquals($bike->id, $resp->json('vehicle_id'));

        Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'expense',
            'amount' => 3_000,
            'category_id' => $repair->id,
            'date' => '2026-06-05',
            'vehicle_id' => $bike->id,
            'status' => 'approved',
            'created_by_id' => $this->user->id,
        ]);

        $report = $this->getJson("/api/companies/{$this->company->id}/reports/vehicle-costs?start_date=2026-06-01&end_date=2026-06-30");
        $report->assertOk();
        $this->assertEquals(4_500.0, $report->json('total'));
        $this->assertCount(1, $report->json('vehicles'));
        $this->assertSame('Delivery Bike 1', $report->json('vehicles.0.vehicle_name'));
        $this->assertEquals(4_500.0, $report->json('vehicles.0.total'));
        $this->assertCount(2, $report->json('vehicles.0.by_category'));
    }

    public function test_delivery_profitability_report(): void
    {
        $this->makeCashout(); // 700 in charges

        $fuel = Category::create(['company_id' => $this->company->id, 'name' => 'Fuel', 'type' => 'expense']);
        $rent = Category::create(['company_id' => $this->company->id, 'name' => 'Office Rent', 'type' => 'expense']);

        Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'expense',
            'amount' => 400,
            'category_id' => $fuel->id,
            'date' => '2026-06-03',
            'status' => 'approved',
            'created_by_id' => $this->user->id,
        ]);
        // Rent is not a delivery cost — excluded by the default category match.
        Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'expense',
            'amount' => 9_999,
            'category_id' => $rent->id,
            'date' => '2026-06-03',
            'status' => 'approved',
            'created_by_id' => $this->user->id,
        ]);

        $resp = $this->getJson("/api/companies/{$this->company->id}/reports/delivery-profitability?start_date=2026-06-01&end_date=2026-06-30&period=monthly");
        $resp->assertOk();

        $this->assertEquals(700.0, $resp->json('totals.cod_charges'));
        $this->assertEquals(700.0, $resp->json('totals.revenue'));
        $this->assertEquals(400.0, $resp->json('totals.direct_costs'));
        $this->assertEquals(300.0, $resp->json('totals.gross_profit'));
        $this->assertCount(1, $resp->json('series'));
        $this->assertSame('2026-06', $resp->json('series.0.bucket'));
    }
}
