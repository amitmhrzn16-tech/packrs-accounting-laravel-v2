<?php

namespace App\Services\Accounting;

use App\Models\Company;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Income Statement (P&L). Nets all posted non-reversed journal lines in the
 * given range, grouped by account and subtype. Revenue is reported as its
 * credit-minus-debit; expense lines are debit-minus-credit.
 */
class IncomeStatementService
{
    public function generate(Company $company, CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = $this->fetchRows($company, $from, $to);

        $sections = [
            'revenue' => ['subtypes' => ['operating_revenue' => []], 'total' => BigDecimal::zero()],
            'other_revenue' => ['subtypes' => ['other_revenue' => []], 'total' => BigDecimal::zero()],
            'cost_of_sales' => ['subtypes' => ['cost_of_sales' => []], 'total' => BigDecimal::zero()],
            'operating_expense' => ['subtypes' => ['operating_expense' => []], 'total' => BigDecimal::zero()],
            'other_expense' => ['subtypes' => ['other_expense' => []], 'total' => BigDecimal::zero()],
        ];

        foreach ($rows as $row) {
            $debit = BigDecimal::of((string) $row->debit_total);
            $credit = BigDecimal::of((string) $row->credit_total);
            $amount = $row->type === 'income' ? $credit->minus($debit) : $debit->minus($credit);

            $amount = $amount->toScale(4, RoundingMode::HALF_UP);

            $section = $this->sectionFor($row->subtype, $row->type);
            $sections[$section]['subtypes'][$row->subtype][] = [
                'account_id' => (int) $row->id,
                'code' => $row->code,
                'name_en' => $row->name_en,
                'name_ne' => $row->name_ne,
                'amount' => (string) $amount,
            ];
            $sections[$section]['total'] = $sections[$section]['total']->plus($amount);
        }

        $revenue = $sections['revenue']['total']->plus($sections['other_revenue']['total']);
        $cos = $sections['cost_of_sales']['total'];
        $grossProfit = $revenue->minus($cos);
        $opex = $sections['operating_expense']['total'];
        $operatingProfit = $grossProfit->minus($opex);
        $otherExpense = $sections['other_expense']['total'];
        $netProfit = $operatingProfit->minus($otherExpense);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'base_currency' => $company->baseCurrency?->code,
            'revenue' => $this->presentSection($sections['revenue']),
            'other_revenue' => $this->presentSection($sections['other_revenue']),
            'cost_of_sales' => $this->presentSection($sections['cost_of_sales']),
            'gross_profit' => (string) $grossProfit->toScale(4, RoundingMode::HALF_UP),
            'operating_expense' => $this->presentSection($sections['operating_expense']),
            'operating_profit' => (string) $operatingProfit->toScale(4, RoundingMode::HALF_UP),
            'other_expense' => $this->presentSection($sections['other_expense']),
            'net_profit' => (string) $netProfit->toScale(4, RoundingMode::HALF_UP),
        ];
    }

    public function netProfit(Company $company, CarbonInterface $from, CarbonInterface $to): BigDecimal
    {
        $statement = $this->generate($company, $from, $to);

        return BigDecimal::of($statement['net_profit']);
    }

    private function fetchRows(Company $company, CarbonInterface $from, CarbonInterface $to)
    {
        return DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->where('je.is_reversed', false)
            ->whereIn('a.type', ['income', 'expense'])
            ->whereDate('je.entry_date', '>=', $from->toDateString())
            ->whereDate('je.entry_date', '<=', $to->toDateString())
            ->groupBy('a.id', 'a.code', 'a.name_en', 'a.name_ne', 'a.type', 'a.subtype')
            ->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name_en, a.name_ne, a.type, a.subtype, SUM(jl.debit_base) as debit_total, SUM(jl.credit_base) as credit_total')
            ->get();
    }

    private function sectionFor(?string $subtype, string $type): string
    {
        return match ($subtype) {
            'operating_revenue' => 'revenue',
            'other_revenue' => 'other_revenue',
            'cost_of_sales' => 'cost_of_sales',
            'other_expense' => 'other_expense',
            default => $type === 'income' ? 'revenue' : 'operating_expense',
        };
    }

    private function presentSection(array $section): array
    {
        $presented = [];
        foreach ($section['subtypes'] as $subtype => $rows) {
            if (empty($rows)) {
                continue;
            }
            $presented[$subtype] = $rows;
        }

        return [
            'lines' => $presented,
            'total' => (string) $section['total']->toScale(4, RoundingMode::HALF_UP),
        ];
    }
}
