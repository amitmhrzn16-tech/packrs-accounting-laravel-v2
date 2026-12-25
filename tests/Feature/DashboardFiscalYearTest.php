<?php

namespace Tests\Feature;

use App\Models\AdvancePayment;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Support\NepaliFiscalYear;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A dashboard shows one fiscal year. Before, "total income" was every year the
 * company had traded, the category bars started on 1 January, and the profit
 * panel covered a month, so no two figures on the page were about the same time.
 *
 * The year here is 2083/84: 17 July 2026 to 16 July 2027.
 */
class DashboardFiscalYearTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private Category $rent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 06:00:00', 'UTC'));
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'year@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        Sanctum::actingAs($this->admin);

        $this->company = $this->company('logistics');
        $this->rent = Category::create(['company_id' => $this->company->id, 'name' => 'Rent', 'type' => 'expense']);
    }

    private function company(string $profile): Company
    {
        $company = Company::create([
            'name' => "Test {$profile}", 'profile' => $profile,
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu',
            'created_by_id' => $this->admin->id,
        ]);
        CompanyUser::firstOrCreate(
            ['company_id' => $company->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );
        foreach (['payroll', 'advances', 'daily_cash', 'cod_cashout', 'salary', 'reports'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }
        app()->instance('currentCompany', $company);
        setPermissionsTeamId($company->id);

        return $company;
    }

    private function entry(string $type, float $amount, string $date, array $more = []): Transaction
    {
        return Transaction::create($more + [
            'company_id' => $this->company->id, 'type' => $type, 'amount' => $amount, 'date' => $date,
            'category_id' => $type === 'expense' ? $this->rent->id : null,
            'payment_method' => 'cash', 'created_by_id' => $this->admin->id,
        ]);
    }

    /** Two years of entries, with one on each side of the line between them. */
    private function twoYears(): void
    {
        PaymentMethod::updateOrCreate(
            ['company_id' => $this->company->id, 'key' => 'cash'],
            ['label' => 'Cash', 'opening_balance' => 1000, 'is_active' => true],
        );
        $this->entry('income', 50_000, '2025-09-01');
        $this->entry('expense', 20_000, '2026-02-10');
        $this->entry('income', 700, '2026-07-16');   // last day of 2082/83
        $this->entry('income', 9_000, '2026-07-17'); // first day of 2083/84
        $this->entry('expense', 4_000, '2026-12-01');
    }

    private function stats(array $query = [])
    {
        return $this->getJson("/api/companies/{$this->company->id}/stats?".http_build_query($query));
    }

    public function test_without_being_asked_it_reads_the_current_year_only(): void
    {
        $this->twoYears();

        $res = $this->stats()->assertOk();

        $this->assertSame('2083/84', $res->json('period.label'));
        $this->assertSame('2026-07-17', $res->json('period.from'));
        $this->assertSame('2027-07-16', $res->json('period.to'));
        $this->assertEquals(9_000, $res->json('total_income'));
        $this->assertEquals(4_000, $res->json('total_expense'));
        $this->assertSame(2, $res->json('transaction_count'));
        $this->assertEquals(['cash' => 9_000], $res->json('income_by_method'));
    }

    public function test_a_year_closes_on_what_the_next_one_opens_with(): void
    {
        $this->twoYears();

        $last = $this->stats(['fiscal_year' => 2082])->assertOk();
        $this->assertEquals(50_700, $last->json('total_income'));
        $this->assertEquals(20_000, $last->json('total_expense'));
        $this->assertEquals(1_000, $last->json('opening_balance'));
        $this->assertEquals(0, $last->json('carried_over'));
        $this->assertEquals(31_700, $last->json('net_balance'));

        $current = $this->stats(['fiscal_year' => 2083])->assertOk();
        $this->assertEquals(31_700, $current->json('opening_balance'));
        $this->assertEquals(30_700, $current->json('carried_over'));
        $this->assertEquals(36_700, $current->json('net_balance'));
    }

    public function test_years_with_no_entries(): void
    {
        $this->twoYears();

        // Before the books began there was nothing to open with.
        $before = $this->stats(['fiscal_year' => 2080])->assertOk();
        foreach (['opening_balance', 'total_income', 'total_expense', 'net_balance', 'transaction_count'] as $figure) {
            $this->assertEquals(0, $before->json($figure), $figure);
        }

        // After them, what was carried over is still there.
        $after = $this->stats(['fiscal_year' => 2084])->assertOk();
        $this->assertEquals(36_700, $after->json('opening_balance'));
        $this->assertEquals(36_700, $after->json('net_balance'));
        $this->assertSame(0, $after->json('transaction_count'));
    }

    public function test_a_company_with_no_entries_still_opens_with_its_balances(): void
    {
        PaymentMethod::updateOrCreate(
            ['company_id' => $this->company->id, 'key' => 'cash'],
            ['label' => 'Cash', 'opening_balance' => 1000, 'is_active' => true],
        );

        $this->assertEquals(1_000, $this->stats()->assertOk()->json('net_balance'));
    }

    public function test_the_months_of_the_chart_are_the_years_own(): void
    {
        $this->twoYears();
        $url = "/api/companies/{$this->company->id}/chart-data";

        $this->assertEquals([
            ['month' => '2026-07', 'income' => 9_000, 'expense' => 0],
            ['month' => '2026-12', 'income' => 0, 'expense' => 4_000],
        ], $this->getJson($url)->assertOk()->json());

        // July opens one year and closes the other; each gets its own days.
        $this->assertEquals([
            ['month' => '2025-09', 'income' => 50_000, 'expense' => 0],
            ['month' => '2026-02', 'income' => 0, 'expense' => 20_000],
            ['month' => '2026-07', 'income' => 700, 'expense' => 0],
        ], $this->getJson("{$url}?fiscal_year=2082")->assertOk()->json());
    }

    #[DataProvider('years')]
    public function test_the_dashboard_and_the_profit_and_loss_page_agree(int $year): void
    {
        $this->twoYears();
        // The page compares date strings, and the tests' database keeps a time
        // beside the date, so there it drops a range's last day. MySQL does not.
        Transaction::where('amount', 700)->delete();
        foreach (['2026-03-01', '2026-10-05'] as $i => $date) {
            // Saving a cashout writes its charges as income; the Profit & Loss
            // page counts them from the cashout instead.
            $cashout = CodCashout::create([
                'company_id' => $this->company->id, 'vendor_name' => 'Acme', 'date' => $date,
                'collection_amount' => 10_000, 'total_cod_payment' => 10_000, 'cashout_amount' => 9_300,
                'commission' => 500 + $i, 'inside_valley_charges' => 200, 'payment_method' => 'cash',
                'reference_no' => "COD-{$i}", 'status' => 'completed', 'created_by' => $this->admin->id,
            ]);
            Transaction::where('source_id', $cashout->id)->delete();
            $this->entry('income', 700 + $i, $date, ['source' => 'cod_cashout', 'source_id' => $cashout->id]);
        }

        $fy = NepaliFiscalYear::of($year)->toArray();
        $range = http_build_query(['start_date' => $fy['from'], 'end_date' => $fy['to']]);
        $page = $this->getJson("/api/companies/{$this->company->id}/reports/profit-loss?{$range}")->assertOk();
        $report = $this->getJson("/api/companies/{$this->company->id}/reports?{$range}")->assertOk();
        $stats = $this->stats(['fiscal_year' => $year])->assertOk();

        $this->assertGreaterThan(0, $stats->json('total_income'));
        $this->assertEquals($page->json('income.total'), $stats->json('total_income'));
        $this->assertEquals($page->json('expense.total'), $stats->json('total_expense'));
        $this->assertEquals($report->json('summary.total_income'), $stats->json('total_income'));
        $this->assertEquals($report->json('summary.total_expense'), $stats->json('total_expense'));
    }

    /** @return array<string, array{int}> */
    public static function years(): array
    {
        return ['last year' => [2082], 'this year' => [2083]];
    }

    public function test_the_accounting_panels_cover_the_same_year(): void
    {
        $this->company = $this->company('clothing');
        $this->rent = Category::create(['company_id' => $this->company->id, 'name' => 'Rent', 'type' => 'expense']);
        $this->twoYears();
        $url = "/api/companies/{$this->company->id}/dashboard";

        $now = $this->getJson($url)->assertOk();
        $this->assertSame('2083/84', $now->json('period.label'));
        $this->assertSame('2026-07-17', $now->json('period.from'));
        $this->assertEquals(9_000, $now->json('financials.profit_loss.revenue'));
        $this->assertEquals(4_000, $now->json('financials.profit_loss.expenses'));

        $last = $this->getJson("{$url}?fiscal_year=2082")->assertOk();
        $this->assertEquals(50_700, $last->json('financials.profit_loss.revenue'));
        $this->assertEquals(20_000, $last->json('financials.profit_loss.expenses'));

        // A hand-picked range is still honoured.
        $month = $this->getJson("{$url}?from=2026-12-01&to=2026-12-31")->assertOk();
        $this->assertEquals(0, $month->json('financials.profit_loss.revenue'));
        $this->assertEquals(4_000, $month->json('financials.profit_loss.expenses'));
    }

    public function test_advances_from_earlier_years_are_one_figure_beside_this_years(): void
    {
        $staff = Staff::create(['company_id' => $this->company->id, 'name' => 'Sample Rider', 'is_active' => true, 'created_by' => $this->admin->id]);
        $give = fn (string $date, int $amount, int $back, string $status) => AdvancePayment::create([
            'company_id' => $this->company->id, 'staff_id' => $staff->id, 'date' => $date,
            'amount' => $amount, 'recovered_amount' => $back, 'status' => $status, 'created_by' => $this->admin->id,
        ]);
        $give('2026-05-01', 5_000, 2_000, 'partial');
        $give('2026-06-01', 8_000, 0, 'cancelled');
        $give('2026-06-02', 1_000, 1_000, 'recovered');
        $give('2026-10-01', 4_000, 0, 'pending');

        $url = "/api/companies/{$this->company->id}/advance-payments";
        $year = $this->getJson("{$url}?start_date=2026-07-17&end_date=2027-07-16")->assertOk();
        $this->assertCount(1, $year->json('data'));
        $this->assertEquals(4_000, $year->json('data.0.remaining'));
        $this->assertEquals(3_000, $year->json('earlier_due'));

        // Every other page asks without dates and still gets them all.
        $all = $this->getJson($url)->assertOk();
        $this->assertCount(4, $all->json('data'));
        $this->assertArrayNotHasKey('earlier_due', $all->json());
    }

    public function test_the_new_year_opens_at_midnight_in_kathmandu(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-07-16 18:10:00', 'UTC')); // 11:55 PM
        $this->assertSame('2083/84', $this->stats()->json('period.label'));

        $this->travelTo(CarbonImmutable::parse('2027-07-16 18:20:00', 'UTC')); // 12:05 AM
        $this->assertSame('2084/85', $this->stats()->json('period.label'));
    }

    public function test_a_year_that_is_not_one_is_refused(): void
    {
        $this->stats(['fiscal_year' => 'all'])->assertUnprocessable();
        $this->stats(['fiscal_year' => 1999])->assertUnprocessable();
    }
}
