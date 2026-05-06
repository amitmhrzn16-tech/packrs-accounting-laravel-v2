<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DailyCashPenalty;
use App\Models\DailyCashPenaltySetting;
use App\Models\DailyCollection;
use App\Models\LeaveRequest;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\DailyCashPenaltyService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DailyCashPenaltyTest extends TestCase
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
            'name' => 'Tester',
            'email' => 'tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Penalty',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', [], $this->user,
        );
        $this->user->assignRole('Owner');

        $this->rider = Staff::create([
            'company_id' => $this->company->id,
            'name' => 'Hari Rider',
            'salary' => '20000',
            'join_date' => '2026-01-01',
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);
    }

    private function service(): DailyCashPenaltyService
    {
        return app(DailyCashPenaltyService::class);
    }

    public function test_default_settings_are_created_per_company(): void
    {
        $settings = $this->service()->settingsFor($this->company);

        $this->assertTrue($settings->enabled);
        $this->assertEquals('monthly', $settings->timeframe);
        $this->assertEquals(3, $settings->tier1_count);
        $this->assertEquals('100.00', $settings->tier1_amount);
        $this->assertEquals(2, $settings->tier2_count);
        $this->assertEquals('200.00', $settings->tier2_amount);
        $this->assertEquals('500.00', $settings->tier3_amount);
    }

    public function test_tiers_apply_at_correct_thresholds(): void
    {
        $settings = $this->service()->settingsFor($this->company);

        // Misses 1..3 → tier 1 (100), 4..5 → tier 2 (200), 6+ → tier 3 (500).
        $this->assertEquals(['tier' => 1, 'amount' => 100.0], $this->service()->tierFor(1, $settings));
        $this->assertEquals(['tier' => 1, 'amount' => 100.0], $this->service()->tierFor(3, $settings));
        $this->assertEquals(['tier' => 2, 'amount' => 200.0], $this->service()->tierFor(4, $settings));
        $this->assertEquals(['tier' => 2, 'amount' => 200.0], $this->service()->tierFor(5, $settings));
        $this->assertEquals(['tier' => 3, 'amount' => 500.0], $this->service()->tierFor(6, $settings));
        $this->assertEquals(['tier' => 3, 'amount' => 500.0], $this->service()->tierFor(20, $settings));
    }

    public function test_compute_creates_penalties_for_missed_days_only(): void
    {
        // June 2026 has 30 days. Pretend "today" is June 10 — so window is
        // June 1..10 (10 candidate days).
        $today = CarbonImmutable::create(2026, 6, 10);

        // Rider submits on Jun 1, 2, 5 — 3 submissions, 7 misses.
        foreach (['2026-06-01', '2026-06-02', '2026-06-05'] as $d) {
            DailyCollection::create([
                'company_id' => $this->company->id,
                'staff_id' => $this->rider->id,
                'date' => $d,
                'status' => 'approved',
            ]);
        }

        $rows = $this->service()->computeForMonth($this->company, 2026, 6, $today);

        $this->assertCount(7, $rows);

        $persisted = DailyCashPenalty::where('company_id', $this->company->id)
            ->where('period_year', 2026)
            ->where('period_month', 6)
            ->orderBy('missed_date')
            ->get();

        // Expected misses: Jun 3, 4, 6, 7, 8, 9, 10.
        $this->assertEquals(
            ['2026-06-03', '2026-06-04', '2026-06-06', '2026-06-07', '2026-06-08', '2026-06-09', '2026-06-10'],
            $persisted->pluck('missed_date')->map(fn ($d) => $d->toDateString())->all(),
        );

        // Tier ladder: 1,2,3 = tier1 (100); 4,5 = tier2 (200); 6,7 = tier3 (500).
        $this->assertEquals([1, 1, 1, 2, 2, 3, 3], $persisted->pluck('tier')->all());
        $this->assertEquals(
            ['100.00', '100.00', '100.00', '200.00', '200.00', '500.00', '500.00'],
            $persisted->pluck('amount')->all(),
        );

        // Total = 3*100 + 2*200 + 2*500 = 1700.
        $this->assertEquals(1700.0, (float) $persisted->sum('amount'));
    }

    public function test_approved_leave_skips_penalty_for_that_day(): void
    {
        $today = CarbonImmutable::create(2026, 6, 5);

        // Rider on approved leave Jun 1..3, no submissions for Jun 4..5.
        LeaveRequest::create([
            'company_id' => $this->company->id,
            'staff_id' => $this->rider->id,
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-03',
            'leave_type' => 'casual',
            'status' => 'approved',
            'days_count' => 3,
        ]);

        $rows = $this->service()->computeForMonth($this->company, 2026, 6, $today);

        // Only Jun 4, 5 should be penalised.
        $this->assertCount(2, $rows);
        $this->assertEquals(
            ['2026-06-04', '2026-06-05'],
            $rows->pluck('missed_date')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->sort()->values()->all(),
        );
    }

    public function test_recompute_replaces_prior_active_penalties(): void
    {
        $today = CarbonImmutable::create(2026, 6, 4);

        // First pass: no submissions → 4 misses (Jun 1-4).
        $this->service()->computeForMonth($this->company, 2026, 6, $today);
        $this->assertEquals(4, DailyCashPenalty::count());

        // Rider belatedly submits Jun 1 + 2.
        foreach (['2026-06-01', '2026-06-02'] as $d) {
            DailyCollection::create([
                'company_id' => $this->company->id,
                'staff_id' => $this->rider->id,
                'date' => $d,
                'status' => 'approved',
            ]);
        }

        // Recompute: should drop to 2 misses (Jun 3, 4) and re-tier.
        $this->service()->computeForMonth($this->company, 2026, 6, $today);
        $remaining = DailyCashPenalty::orderBy('missed_date')->get();
        $this->assertCount(2, $remaining);
        $this->assertEquals([1, 1], $remaining->pluck('tier')->all());
        $this->assertEquals(['100.00', '100.00'], $remaining->pluck('amount')->all());
    }

    public function test_overridden_settings_change_amounts_and_thresholds(): void
    {
        // Stricter policy: only 1 free miss at 50; next 1 at 150; 6+ at 1000.
        $settings = $this->service()->settingsFor($this->company);
        $settings->update([
            'tier1_count' => 1, 'tier1_amount' => 50,
            'tier2_count' => 1, 'tier2_amount' => 150,
            'tier3_amount' => 1000,
        ]);

        $today = CarbonImmutable::create(2026, 6, 4);
        // No submissions → 4 misses Jun 1-4.
        $rows = $this->service()->computeForMonth($this->company, 2026, 6, $today);

        $this->assertEquals([1, 2, 3, 3], $rows->pluck('tier')->all());
        $this->assertEquals([50.0, 150.0, 1000.0, 1000.0], $rows->pluck('amount')->map(fn ($a) => (float) $a)->all());
    }

    public function test_disabled_settings_skip_computation(): void
    {
        $settings = $this->service()->settingsFor($this->company);
        $settings->update(['enabled' => false]);

        $today = CarbonImmutable::create(2026, 6, 4);
        $rows = $this->service()->computeForMonth($this->company, 2026, 6, $today);

        $this->assertCount(0, $rows);
        $this->assertEquals(0, DailyCashPenalty::count());
    }

    public function test_join_date_after_month_start_only_counts_from_join_date(): void
    {
        $this->rider->update(['join_date' => '2026-06-08']);
        $today = CarbonImmutable::create(2026, 6, 10);

        $rows = $this->service()->computeForMonth($this->company, 2026, 6, $today);

        // Misses: Jun 8, 9, 10 = 3 days, all tier 1.
        $this->assertCount(3, $rows);
        $this->assertEquals([1, 1, 1], $rows->pluck('tier')->all());
    }
}
