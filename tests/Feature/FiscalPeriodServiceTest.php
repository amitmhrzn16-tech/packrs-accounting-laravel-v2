<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FiscalPeriodServiceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class]);

        $user = User::create([
            'name' => 'Tester', 'email' => 'tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs FY',
            'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $user->id,
        ]);

        app()->instance('currentCompany', $this->company);
    }

    /**
     * Regression: ensureYearForDate() must not roll the fiscal-year start
     * into the wrong month when the input date is the 31st. Carbon's
     * ->month(4) on a 31st-day date overflows ("April 31" → May 1), which
     * previously produced a fiscal year starting 2026-05-01 named
     * "FY 2026/27". A later call with a non-31st date in the same year then
     * computed the correct 2026-04-01 start, missed the existence check
     * (which matches on start_date), and tried to insert a second
     * "FY 2026/27" — violating the (company_id, name) unique key.
     */
    public function test_year_start_does_not_overflow_on_a_31st_day_date(): void
    {
        $service = app(FiscalPeriodService::class);

        // 31st-of-month date — the overflow trigger.
        $fromThe31st = $service->ensureYearForDate($this->company, CarbonImmutable::create(2026, 5, 31));
        $this->assertSame('2026-04-01', CarbonImmutable::parse($fromThe31st->start_date)->toDateString());
        $this->assertSame('FY 2026/27', $fromThe31st->name);

        // A non-31st date in the same fiscal year must resolve to the SAME
        // row, not create a duplicate that collides on (company_id, name).
        $fromMonthEnd = $service->ensureYearForDate($this->company, CarbonImmutable::create(2026, 6, 30));
        $this->assertSame($fromThe31st->id, $fromMonthEnd->id);

        $this->assertSame(
            1,
            $this->company->fiscalYears()->where('name', 'FY 2026/27')->count(),
        );
    }
}
