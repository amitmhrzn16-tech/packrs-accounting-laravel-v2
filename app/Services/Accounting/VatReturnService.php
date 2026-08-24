<?php

namespace App\Services\Accounting;

use App\Models\Company;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates tax_transactions into a VAT return for a period.
 *   output_tax  = VAT collected on sales
 *   input_tax   = VAT paid on purchases
 *   net_payable = output - input (positive = pay IRD, negative = carry-forward)
 */
class VatReturnService
{
    public function generate(Company $company, CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = DB::table('tax_transactions as tt')
            ->join('tax_rates as tr', 'tr.id', '=', 'tt.tax_rate_id')
            ->where('tt.company_id', $company->id)
            ->whereDate('tt.tax_date', '>=', $from->toDateString())
            ->whereDate('tt.tax_date', '<=', $to->toDateString())
            ->groupBy('tr.id', 'tr.name', 'tr.rate', 'tt.direction')
            ->orderBy('tr.name')
            ->selectRaw('tr.id as rate_id, tr.name as rate_name, tr.rate as rate_pct, tt.direction, SUM(tt.base_amount) as base_total, SUM(tt.tax_amount) as tax_total')
            ->get();

        $byRate = [];
        $outputTotal = BigDecimal::zero();
        $inputTotal = BigDecimal::zero();

        foreach ($rows as $row) {
            $key = $row->rate_id;
            if (! isset($byRate[$key])) {
                $byRate[$key] = [
                    'rate_id' => (int) $row->rate_id,
                    'rate_name' => $row->rate_name,
                    'rate_pct' => (string) $row->rate_pct,
                    'output' => ['base' => '0.0000', 'tax' => '0.0000'],
                    'input' => ['base' => '0.0000', 'tax' => '0.0000'],
                ];
            }

            $base = (string) BigDecimal::of((string) $row->base_total)->toScale(4, RoundingMode::HALF_UP);
            $tax = (string) BigDecimal::of((string) $row->tax_total)->toScale(4, RoundingMode::HALF_UP);
            $byRate[$key][$row->direction] = ['base' => $base, 'tax' => $tax];

            if ($row->direction === 'output') {
                $outputTotal = $outputTotal->plus($tax);
            } else {
                $inputTotal = $inputTotal->plus($tax);
            }
        }

        $net = $outputTotal->minus($inputTotal)->toScale(4, RoundingMode::HALF_UP);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'rates' => array_values($byRate),
            'totals' => [
                'output_tax' => (string) $outputTotal->toScale(4, RoundingMode::HALF_UP),
                'input_tax' => (string) $inputTotal->toScale(4, RoundingMode::HALF_UP),
                'net_payable' => (string) $net,
                'is_payable' => $net->isPositive(),
            ],
        ];
    }

    public function salesBook(Company $company, CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = DB::table('invoices as i')
            ->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->where('i.company_id', $company->id)
            ->whereIn('i.status', ['sent', 'partial', 'paid', 'overdue'])
            ->whereDate('i.issue_date', '>=', $from->toDateString())
            ->whereDate('i.issue_date', '<=', $to->toDateString())
            ->orderBy('i.issue_date')
            ->select('i.id', 'i.invoice_no', 'i.issue_date', 'i.invoice_type', 'c.name as customer_name', 'i.pan_of_customer', 'i.subtotal', 'i.tax_total', 'i.total')
            ->get();

        $totalBase = BigDecimal::zero();
        $totalTax = BigDecimal::zero();
        $totalGross = BigDecimal::zero();

        $lines = $rows->map(function ($r) use (&$totalBase, &$totalTax, &$totalGross) {
            $totalBase = $totalBase->plus((string) $r->subtotal);
            $totalTax = $totalTax->plus((string) $r->tax_total);
            $totalGross = $totalGross->plus((string) $r->total);

            return (array) $r;
        });

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'lines' => $lines,
            'totals' => [
                'base' => (string) $totalBase->toScale(4, RoundingMode::HALF_UP),
                'tax' => (string) $totalTax->toScale(4, RoundingMode::HALF_UP),
                'gross' => (string) $totalGross->toScale(4, RoundingMode::HALF_UP),
            ],
        ];
    }

    public function purchaseBook(Company $company, CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = DB::table('bills as b')
            ->join('vendors as v', 'v.id', '=', 'b.vendor_id')
            ->where('b.company_id', $company->id)
            ->whereIn('b.status', ['open', 'partial', 'paid', 'overdue'])
            ->whereDate('b.bill_date', '>=', $from->toDateString())
            ->whereDate('b.bill_date', '<=', $to->toDateString())
            ->orderBy('b.bill_date')
            ->select('b.id', 'b.bill_no', 'b.vendor_bill_no', 'b.bill_date', 'v.name as vendor_name', 'b.pan_of_vendor', 'b.subtotal', 'b.tax_total', 'b.total')
            ->get();

        $totalBase = BigDecimal::zero();
        $totalTax = BigDecimal::zero();
        $totalGross = BigDecimal::zero();

        $lines = $rows->map(function ($r) use (&$totalBase, &$totalTax, &$totalGross) {
            $totalBase = $totalBase->plus((string) $r->subtotal);
            $totalTax = $totalTax->plus((string) $r->tax_total);
            $totalGross = $totalGross->plus((string) $r->total);

            return (array) $r;
        });

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'lines' => $lines,
            'totals' => [
                'base' => (string) $totalBase->toScale(4, RoundingMode::HALF_UP),
                'tax' => (string) $totalTax->toScale(4, RoundingMode::HALF_UP),
                'gross' => (string) $totalGross->toScale(4, RoundingMode::HALF_UP),
            ],
        ];
    }
}
