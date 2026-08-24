<?php

namespace App\Services\Accounting;

use App\Models\Company;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ArAgingService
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

        $rows = DB::table('invoices')
            ->join('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('invoices.company_id', $company->id)
            ->whereNotIn('invoices.status', ['void', 'draft'])
            ->where('invoices.balance', '>', 0)
            ->whereNull('invoices.deleted_at')
            ->whereDate('invoices.issue_date', '<=', $asOfDate)
            ->orderBy('customers.name')
            ->orderBy('invoices.due_date')
            ->selectRaw('customers.id as customer_id, customers.name as customer_name, invoices.id as invoice_id, invoices.invoice_no, invoices.issue_date, invoices.due_date, invoices.balance, invoices.total')
            ->get();

        $byCustomer = [];
        $totals = array_fill_keys(array_keys(self::BUCKETS), BigDecimal::zero());

        foreach ($rows as $row) {
            $due = CarbonImmutable::parse($row->due_date ?: $row->issue_date);
            $daysOverdue = $due->diffInDays(CarbonImmutable::parse($asOfDate), false);
            $bucket = $this->bucketFor($daysOverdue);

            if (! isset($byCustomer[$row->customer_id])) {
                $byCustomer[$row->customer_id] = [
                    'customer_id' => (int) $row->customer_id,
                    'customer_name' => $row->customer_name,
                    'buckets' => array_fill_keys(array_keys(self::BUCKETS), '0.0000'),
                    'total' => BigDecimal::zero(),
                    'invoices' => [],
                ];
            }

            $amount = BigDecimal::of((string) $row->balance);
            $byCustomer[$row->customer_id]['buckets'][$bucket] = (string) BigDecimal::of($byCustomer[$row->customer_id]['buckets'][$bucket])->plus($amount);
            $byCustomer[$row->customer_id]['total'] = $byCustomer[$row->customer_id]['total']->plus($amount);
            $byCustomer[$row->customer_id]['invoices'][] = [
                'invoice_id' => (int) $row->invoice_id,
                'invoice_no' => $row->invoice_no,
                'issue_date' => $row->issue_date,
                'due_date' => $row->due_date,
                'total' => (string) BigDecimal::of((string) $row->total)->toScale(4, RoundingMode::HALF_UP),
                'balance' => (string) $amount->toScale(4, RoundingMode::HALF_UP),
                'days_overdue' => max(0, (int) $daysOverdue),
                'bucket' => $bucket,
            ];

            $totals[$bucket] = $totals[$bucket]->plus($amount);
        }

        $customers = array_values(array_map(function ($c) {
            $c['total'] = (string) $c['total']->toScale(4, RoundingMode::HALF_UP);

            return $c;
        }, $byCustomer));

        $grand = BigDecimal::zero();
        foreach ($totals as $t) {
            $grand = $grand->plus($t);
        }

        return [
            'as_of' => $asOfDate,
            'customers' => $customers,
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
