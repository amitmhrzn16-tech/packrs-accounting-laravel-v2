<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DailyCollection;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Rider performance leaderboard: earnings = delivered × rate, net = earnings
 * − rider expenses − rider salary, ranked by net.
 */
class RiderPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_computes_earnings_minus_expenses_and_salary_per_rider(): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'Admin', 'email' => 'rp@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'Perf Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);
        CompanyModule::create(['company_id' => $company->id, 'module_key' => 'payroll', 'enabled' => true, 'enabled_at' => now()]);

        $rider = Staff::create([
            'company_id' => $company->id, 'name' => 'Ram Rider',
            'position' => 'rider', 'salary' => 0, 'is_active' => true, 'created_by' => $user->id,
        ]);

        // Delivered: 10 + 5 approved = 15; a pending 100 must be excluded.
        DailyCollection::create(['company_id' => $company->id, 'staff_id' => $rider->id, 'date' => '2026-07-05', 'delivery_count' => 10, 'status' => 'approved']);
        DailyCollection::create(['company_id' => $company->id, 'staff_id' => $rider->id, 'date' => '2026-07-20', 'delivery_count' => 5, 'status' => 'approved']);
        DailyCollection::create(['company_id' => $company->id, 'staff_id' => $rider->id, 'date' => '2026-07-21', 'delivery_count' => 100, 'status' => 'pending']);

        // Rider expense (approved) 500; a pending 999 must be excluded.
        Transaction::create(['company_id' => $company->id, 'type' => 'expense', 'amount' => 500, 'date' => '2026-07-10', 'staff_id' => $rider->id, 'status' => 'approved', 'payment_method' => 'cash', 'particulars' => 'fuel', 'created_by_id' => $user->id]);
        Transaction::create(['company_id' => $company->id, 'type' => 'expense', 'amount' => 999, 'date' => '2026-07-11', 'staff_id' => $rider->id, 'status' => 'pending', 'payment_method' => 'cash', 'particulars' => 'x', 'created_by_id' => $user->id]);

        // Rider salary for July.
        SalaryPayment::create(['company_id' => $company->id, 'staff_id' => $rider->id, 'month' => '2026-07', 'net_amount' => 8000, 'status' => 'paid', 'created_by' => $user->id]);

        Sanctum::actingAs($user);

        $res = $this->getJson("/api/companies/{$company->id}/hr/rider-performance?start_date=2026-07-01&end_date=2026-07-31&rate=100");
        $res->assertOk();

        $row = collect($res->json('data'))->firstWhere('staff_id', $rider->id);
        $this->assertNotNull($row);
        $this->assertSame(15, $row['delivered']);
        $this->assertEqualsWithDelta(1500, $row['earnings'], 0.01); // 15 × 100
        $this->assertEqualsWithDelta(500, $row['expenses'], 0.01);
        $this->assertEqualsWithDelta(8000, $row['salary'], 0.01);
        $this->assertEqualsWithDelta(1500 - 500 - 8000, $row['net'], 0.01); // -7000
    }

    public function test_salary_matches_by_period_overlap_not_month_label(): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'Admin', 'email' => 'rp3@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'Perf Co 3', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);
        CompanyModule::create(['company_id' => $company->id, 'module_key' => 'payroll', 'enabled' => true, 'enabled_at' => now()]);

        $rider = Staff::create([
            'company_id' => $company->id, 'name' => 'Hari Rider',
            'position' => 'rider', 'salary' => 0, 'is_active' => true, 'created_by' => $user->id,
        ]);

        // Salary run labelled June (month = 2026-06) but paid for a period that
        // straddles into July. The old month-string match ignored it when
        // filtering July; the period-overlap match must include it.
        SalaryPayment::create([
            'company_id' => $company->id, 'staff_id' => $rider->id,
            'month' => '2026-06', 'period_start' => '2026-06-26', 'period_end' => '2026-07-25',
            'net_amount' => 9000, 'status' => 'paid', 'created_by' => $user->id,
        ]);

        Sanctum::actingAs($user);

        $res = $this->getJson("/api/companies/{$company->id}/hr/rider-performance?start_date=2026-07-01&end_date=2026-07-31&rate=100");
        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('staff_id', $rider->id);
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(9000, $row['salary'], 0.01);
    }

    public function test_uses_company_saved_rate_when_no_rate_param(): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'Admin', 'email' => 'rp2@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'Perf Co 2', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
            'rider_parcel_rate' => 150,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);
        CompanyModule::create(['company_id' => $company->id, 'module_key' => 'payroll', 'enabled' => true, 'enabled_at' => now()]);

        $rider = Staff::create([
            'company_id' => $company->id, 'name' => 'Sita Rider',
            'position' => 'rider', 'salary' => 0, 'is_active' => true, 'created_by' => $user->id,
        ]);
        DailyCollection::create(['company_id' => $company->id, 'staff_id' => $rider->id, 'date' => '2026-07-05', 'delivery_count' => 4, 'status' => 'approved']);

        Sanctum::actingAs($user);

        // No rate param → falls back to the company's saved rate of 150.
        $res = $this->getJson("/api/companies/{$company->id}/hr/rider-performance?start_date=2026-07-01&end_date=2026-07-31");
        $res->assertOk();
        $this->assertEqualsWithDelta(150, $res->json('rate'), 0.01);
        $row = collect($res->json('data'))->firstWhere('staff_id', $rider->id);
        $this->assertEqualsWithDelta(600, $row['earnings'], 0.01); // 4 × 150
    }
}
