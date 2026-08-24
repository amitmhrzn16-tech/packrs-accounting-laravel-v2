<?php

namespace App\Services;

use App\Models\Company;
use App\Models\DailyCashPenalty;
use App\Models\DailyCashPenaltySetting;
use App\Models\DailyCollection;
use App\Models\LeaveRequest;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Computes daily-cash submission penalties for riders.
 *
 * For each rider in a company, walks the dates in the requested month
 * (between their join_date and today / month end), flags days with no
 * approved/pending DailyCollection and no approved leave covering the
 * day, and assigns a tiered penalty:
 *
 *   misses 1..tier1_count          → tier1_amount  (default 100)
 *   misses tier1_count+1..+tier2   → tier2_amount  (default 200)
 *   misses beyond that             → tier3_amount  (default 500)
 *
 * Threshold counts and amounts are configurable per company via
 * DailyCashPenaltySetting.
 */
class DailyCashPenaltyService
{
    public function settingsFor(Company $company): DailyCashPenaltySetting
    {
        return DailyCashPenaltySetting::firstOrCreate(
            ['company_id' => $company->id],
            DailyCashPenaltySetting::defaultsForCompany($company->id),
        );
    }

    /**
     * Resolve which tier + amount apply to a given 1-based miss index.
     */
    public function tierFor(int $missIndex, DailyCashPenaltySetting $settings): array
    {
        if ($missIndex <= 0) {
            return ['tier' => 0, 'amount' => 0.0];
        }

        $tier1End = (int) $settings->tier1_count;
        $tier2End = $tier1End + (int) $settings->tier2_count;

        if ($missIndex <= $tier1End) {
            return ['tier' => 1, 'amount' => (float) $settings->tier1_amount];
        }
        if ($missIndex <= $tier2End) {
            return ['tier' => 2, 'amount' => (float) $settings->tier2_amount];
        }

        return ['tier' => 3, 'amount' => (float) $settings->tier3_amount];
    }

    /**
     * Run the computation for a (year, month). Replaces existing rows for
     * that period so the table always reflects the current state. Returns
     * the freshly persisted penalties.
     *
     * @param  ?string  $createdBy  Optional user id to stamp on rows.
     */
    public function computeForMonth(
        Company $company,
        int $year,
        int $month,
        ?CarbonImmutable $today = null,
        ?string $createdBy = null,
    ): Collection {
        $settings = $this->settingsFor($company);
        if (! $settings->enabled) {
            return collect();
        }

        $today = $today ?? CarbonImmutable::now()->startOfDay();
        $monthStart = CarbonImmutable::create($year, $month, 1);
        $monthEnd = $monthStart->endOfMonth()->startOfDay();
        // Cap window at today so future dates aren't penalised.
        $windowEnd = $today->lessThan($monthEnd) ? $today : $monthEnd;

        if ($windowEnd->lessThan($monthStart)) {
            return collect();
        }

        $riders = Staff::where('company_id', $company->id)
            ->where('is_active', true)
            ->get(['id', 'company_id', 'join_date']);

        if ($riders->isEmpty()) {
            return collect();
        }

        $submitted = DailyCollection::where('company_id', $company->id)
            ->whereDate('date', '>=', $monthStart->toDateString())
            ->whereDate('date', '<=', $windowEnd->toDateString())
            ->whereIn('status', ['pending', 'approved'])
            ->get(['staff_id', 'date'])
            ->groupBy('staff_id')
            ->map(fn ($rows) => $rows->pluck('date')
                ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
                ->all());

        $leaves = LeaveRequest::where('company_id', $company->id)
            ->where('status', 'approved')
            ->whereDate('end_date', '>=', $monthStart->toDateString())
            ->whereDate('start_date', '<=', $windowEnd->toDateString())
            ->get(['staff_id', 'start_date', 'end_date'])
            ->groupBy('staff_id');

        return DB::transaction(function () use (
            $company, $year, $month, $monthStart, $windowEnd,
            $riders, $submitted, $leaves, $settings, $createdBy,
        ) {
            DailyCashPenalty::where('company_id', $company->id)
                ->where('period_year', $year)
                ->where('period_month', $month)
                ->where('status', 'active')
                ->delete();

            $created = collect();

            foreach ($riders as $rider) {
                $joinDate = $rider->join_date
                    ? CarbonImmutable::parse($rider->join_date)->startOfDay()
                    : $monthStart;
                $start = $joinDate->greaterThan($monthStart) ? $joinDate : $monthStart;
                if ($start->greaterThan($windowEnd)) {
                    continue;
                }

                $submittedDates = collect($submitted->get($rider->id, []))->flip();
                $riderLeaves = $leaves->get($rider->id, collect());

                $missIndex = 0;
                $period = CarbonPeriod::create($start, $windowEnd);
                foreach ($period as $day) {
                    $day = CarbonImmutable::parse($day);
                    $dateStr = $day->toDateString();

                    if ($submittedDates->has($dateStr)) {
                        continue;
                    }
                    if ($this->onApprovedLeave($day, $riderLeaves)) {
                        continue;
                    }

                    $missIndex++;
                    $tier = $this->tierFor($missIndex, $settings);

                    $row = DailyCashPenalty::create([
                        'company_id' => $company->id,
                        'staff_id' => $rider->id,
                        'missed_date' => $dateStr,
                        'period_year' => $year,
                        'period_month' => $month,
                        'miss_index' => $missIndex,
                        'tier' => $tier['tier'],
                        'amount' => $tier['amount'],
                        'status' => 'active',
                        'created_by' => $createdBy,
                    ]);

                    $created->push($row);
                }
            }

            return $created;
        });
    }

    private function onApprovedLeave(CarbonImmutable $day, $riderLeaves): bool
    {
        foreach ($riderLeaves as $leave) {
            $start = CarbonImmutable::parse($leave->start_date);
            $end = CarbonImmutable::parse($leave->end_date);
            if ($day->betweenIncluded($start, $end)) {
                return true;
            }
        }

        return false;
    }
}
