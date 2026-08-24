<?php

namespace App\Services\Accounting;

use App\Models\Company;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ApAgingService
{
    public const BUCKETS = [
        'current' => [0, 0],
        '1_30' => [1, 30],
        '31_60' => [31, 60],
        '61_90' => [61, 90],
        '90_plus' => [91, PHP_INT_MAX],
    ];

    public function generate(Company $company, CarbonInterface $asOf): array
    {
        $asOfDate = $asOf->toDateString();

        $rows = DB::table('bills')
            ->join('vendors', 'vendors.id', '=', 'bills.vendor_id')
            ->where('bills.company_id', $company->id)
            ->whereNotIn('bills.status', ['void', 'draft'])
            ->where('bills.balance', '>', 0)
            ->whereNull('bills.deleted_at')
            ->whereDate('bills.bill_date', '<=', $asOfDate)
            ->orderBy('vendors.name')
            ->orderBy('bills.due_date')
            ->selectRaw('vendors.id as vendor_id, vendors.name as vendor_name, bills.id as bill_id, bills.bill_no, bills.bill_date, bills.due_date, bills.balance, bills.total')
            ->get();

        $byVendor = [];
        $totals = array_fill_keys(array_keys(self::BUCKETS), BigDecimal::zero());

        foreach ($rows as $row) {
            $due = CarbonImmutable::parse($row->due_date ?: $row->bill_date);
            $daysOverdue = $due->diffInDays(CarbonImmutable::parse($asOfDate), false);
            $bucket = $this->bucketFor($daysOverdue);

            if (! isset($byVendor[$row->vendor_id])) {
                $byVendor[$row->vendor_id] = [
                    'vendor_id' => $row->vendor_id,
                    'vendor_name' => $row->vendor_name,
                    'buckets' => array_fill_keys(array_keys(self::BUCKETS), '0.0000'),
                    'total' => BigDecimal::zero(),
                    'bills' => [],
                ];
            }

            $amount = BigDecimal::of((string) $row->balance);
            $byVendor[$row->vendor_id]['buckets'][$bucket] = (string) BigDecimal::of($byVendor[$row->vendor_id]['buckets'][$bucket])->plus($amount);
            $byVendor[$row->vendor_id]['total'] = $byVendor[$row->vendor_id]['total']->plus($amount);
            $byVendor[$row->vendor_id]['bills'][] = [
                'bill_id' => (int) $row->bill_id,
                'bill_no' => $row->bill_no,
                'bill_date' => $row->bill_date,
                'due_date' => $row->due_date,
                'total' => (string) BigDecimal::of((string) $row->total)->toScale(4, RoundingMode::HALF_UP),
                'balance' => (string) $amount->toScale(4, RoundingMode::HALF_UP),
                'days_overdue' => max(0, (int) $daysOverdue),
                'bucket' => $bucket,
            ];

            $totals[$bucket] = $totals[$bucket]->plus($amount);
        }

        $vendors = array_values(array_map(function ($v) {
            $v['total'] = (string) $v['total']->toScale(4, RoundingMode::HALF_UP);

            return $v;
        }, $byVendor));

        $grand = BigDecimal::zero();
        foreach ($totals as $t) {
            $grand = $grand->plus($t);
        }

        return [
            'as_of' => $asOfDate,
            'vendors' => $vendors,
            'totals' => array_map(fn (BigDecimal $v) => (string) $v->toScale(4, RoundingMode::HALF_UP), $totals),
            'grand_total' => (string) $grand->toScale(4, RoundingMode::HALF_UP),
        ];
    }

    private function bucketFor(int $daysOverdue): string
    {
        if ($daysOverdue <= 0) {
            return 'current';
        }
        foreach (self::BUCKETS as $name => [$min, $max]) {
            if ($name === 'current') {
                continue;
            }
            if ($daysOverdue >= $min && $daysOverdue <= $max) {
                return $name;
            }
        }

        return '90_plus';
    }
}
