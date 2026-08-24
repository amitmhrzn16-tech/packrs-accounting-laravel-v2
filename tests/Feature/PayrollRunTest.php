<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\SalaryRunService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PayrollRunTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Tester', 'email' => 'tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Payroll',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['payroll', 'banking'], $this->user,
        );
        $this->user->assignRole('Owner');
    }

    public function test_batch_payroll_run_posts_one_consolidated_je(): void
    {
        $staffA = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram', 'salary' => '30000',
            'join_date' => '2025-01-01', 'is_active' => true, 'created_by' => $this->user->id,
        ]);
        $staffB = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita', 'salary' => '25000',
            'join_date' => '2025-01-01', 'is_active' => true, 'created_by' => $this->user->id,
        ]);

        $result = app(SalaryRunService::class)->runForMonth(
            $this->company,
            '2026-06',
            [
                ['staff_id' => $staffA->id, 'base_salary' => '30000', 'bonus' => '2000', 'deductions' => '500', 'advance_deduction' => '1000'],
                ['staff_id' => $staffB->id, 'base_salary' => '25000'],
            ],
            'bank_transfer',
            $this->user,
        );

        // Totals: base 55,000; bonus 2,000; deductions 500; advances 1,000; net = 55,500
        $this->assertEquals('55000.0000', $result['totals']['base']);
        $this->assertEquals('2000.0000', $result['totals']['bonus']);
        $this->assertEquals('500.0000', $result['totals']['deductions']);
        $this->assertEquals('1000.0000', $result['totals']['advances']);
        $this->assertEquals('55500.0000', $result['totals']['net']);

        // Two SalaryPayment rows created.
        $this->assertEquals(2, SalaryPayment::where('month', '2026-06')->count());

        // One consolidated JE, balanced.
        $entry = JournalEntry::find($result['journal_entry_id'])->load('lines');
        $this->assertTrue($entry->isBalanced());
        $this->assertEquals(5, $entry->lines->count()); // salary DR, bonus DR, deduction CR, advance CR, bank CR
    }
}
