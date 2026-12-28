<?php

namespace App\Services\Accounting;

use App\Models\Company;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class TrialBalanceService
{
    /**
     * A reversed entry counts, and so does the entry that reverses it: the two
     * cancel out. Leaving out only the first would keep half of the pair and
     * show the money the wrong way round. Every ledger report does the same.
     */
    public function generate(Company $company, ?CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->when($from, fn ($q) => $q->where('je.entry_date', '>=', $from->toDateString()))
            ->where('je.entry_date', '<=', $to->toDateString())
            ->groupBy('a.id', 'a.code', 'a.name_en', 'a.name_ne', 'a.type', 'a.normal_balance')
            ->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name_en, a.name_ne, a.type, a.normal_balance, SUM(jl.debit_base) as debit_total, SUM(jl.credit_base) as credit_total')
            ->get();

        $totalDebit = BigDecimal::zero();
        $totalCredit = BigDecimal::zero();

        $lines = $rows->map(function ($row) use (&$totalDebit, &$totalCredit) {
            $debit = BigDecimal::of((string) $row->debit_total)->toScale(4, RoundingMode::HALF_UP);
            $credit = BigDecimal::of((string) $row->credit_total)->toScale(4, RoundingMode::HALF_UP);

            $totalDebit = $totalDebit->plus($debit);
            $totalCredit = $totalCredit->plus($credit);

            $balance = $row->normal_balance === 'debit'
                ? $debit->minus($credit)
                : $credit->minus($debit);

            return [
                'account_id' => (int) $row->id,
                'code' => $row->code,
                'name_en' => $row->name_en,
                'name_ne' => $row->name_ne,
                'type' => $row->type,
                'normal_balance' => $row->normal_balance,
                'debit_total' => (string) $debit,
                'credit_total' => (string) $credit,
                'balance' => (string) $balance,
            ];
        });

        $difference = $totalDebit->minus($totalCredit)->abs();

        return [
            'from' => $from?->toDateString(),
            'to' => $to->toDateString(),
            'base_currency' => $company->baseCurrency?->code,
            'lines' => $lines->all(),
            'totals' => [
                'debit' => (string) $totalDebit,
                'credit' => (string) $totalCredit,
                'difference' => (string) $difference,
                'balanced' => $difference->isZero(),
            ],
        ];
    }
}
