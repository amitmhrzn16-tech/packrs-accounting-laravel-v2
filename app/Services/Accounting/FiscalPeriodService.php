<?php

namespace App\Services\Accounting;

use App\Models\Company;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class FiscalPeriodService
{
    /**
     * Find (and lazily create) the fiscal period that contains the given date.
     */
    public function findForDate(Company $company, CarbonInterface $date): ?FiscalPeriod
    {
        $dateStr = $date->toDateString();

        $period = FiscalPeriod::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereDate('start_date', '<=', $dateStr)
            ->whereDate('end_date', '>=', $dateStr)
            ->with('fiscalYear')
            ->first();

        if ($period) {
            return $period;
        }

        $year = $this->ensureYearForDate($company, $date);
        return $this->createPeriodsForYear($year)
            ->firstWhere(fn (FiscalPeriod $p) => $p->start_date <= $dateStr && $p->end_date >= $dateStr);
    }

    /**
     * Ensure a fiscal year exists whose range contains $date. Creates one
     * running [start_month .. start_month + 12m) if not found.
     */
    public function ensureYearForDate(Company $company, CarbonInterface $date): FiscalYear
    {
        $startMonth = (int) ($company->fiscal_year_start_month ?: 1);
        $d = CarbonImmutable::parse($date);

        $yearStart = $d->copy()->month($startMonth)->day(1)->startOfDay();
        if ($d->lt($yearStart)) {
            $yearStart = $yearStart->subYear();
        }
        $yearEnd = $yearStart->copy()->addYear()->subDay()->endOfDay();

        $name = sprintf('FY %d/%s', $yearStart->year, substr((string) $yearEnd->year, -2));

        $existing = FiscalYear::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereDate('start_date', $yearStart->toDateString())
            ->first();

        if ($existing) {
            return $existing;
        }

        return FiscalYear::create([
            'company_id' => $company->id,
            'name' => $name,
            'start_date' => $yearStart->toDateString(),
            'end_date' => $yearEnd->toDateString(),
        ]);
    }

    /**
     * Create 12 monthly periods for a fiscal year. Idempotent.
     *
     * @return \Illuminate\Support\Collection<int, FiscalPeriod>
     */
    public function createPeriodsForYear(FiscalYear $year): \Illuminate\Support\Collection
    {
        return DB::transaction(function () use ($year) {
            $existing = FiscalPeriod::withoutGlobalScope('company')
                ->where('fiscal_year_id', $year->id)
                ->get()
                ->keyBy('period_no');

            $start = CarbonImmutable::parse($year->start_date);
            $periods = collect();

            for ($i = 1; $i <= 12; $i++) {
                $periodStart = $start->copy()->addMonthsNoOverflow($i - 1)->startOfDay();
                $periodEnd = $periodStart->copy()->addMonthNoOverflow()->subDay()->endOfDay();

                if ($existing->has($i)) {
                    $periods->push($existing[$i]);
                    continue;
                }

                $p = FiscalPeriod::create([
                    'company_id' => $year->company_id,
                    'fiscal_year_id' => $year->id,
                    'name' => $periodStart->format('M Y'),
                    'period_no' => $i,
                    'start_date' => $periodStart->toDateString(),
                    'end_date' => $periodEnd->toDateString(),
                ]);

                $periods->push($p);
            }

            return $periods;
        });
    }

    public function lock(FiscalPeriod $period, User $by): FiscalPeriod
    {
        if ($period->is_locked) {
            return $period;
        }

        $period->forceFill([
            'is_locked' => true,
            'locked_at' => now(),
            'locked_by' => $by->id,
        ])->save();

        return $period;
    }

    public function unlock(FiscalPeriod $period): FiscalPeriod
    {
        $period->forceFill([
            'is_locked' => false,
            'locked_at' => null,
            'locked_by' => null,
        ])->save();

        return $period;
    }
}
