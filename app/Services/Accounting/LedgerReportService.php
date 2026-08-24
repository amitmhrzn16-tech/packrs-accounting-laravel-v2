<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Company;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class LedgerReportService
{
    public function forAccount(Company $company, Account $account, CarbonInterface $from, CarbonInterface $to): array
    {
        $opening = $this->openingBalance($company, $account, $from);

        $rows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->where('je.is_reversed', false)
            ->where('jl.account_id', $account->id)
            ->whereDate('je.entry_date', '>=', $from->toDateString())
            ->whereDate('je.entry_date', '<=', $to->toDateString())
            ->orderBy('je.entry_date')
            ->orderBy('je.id')
            ->orderBy('jl.line_no')
            ->selectRaw('je.id as entry_id, je.entry_no, je.entry_date, je.memo as entry_memo, jl.debit_base, jl.credit_base, jl.memo as line_memo')
            ->get();

        $running = $opening;
        $lines = $rows->map(function ($r) use (&$running, $account) {
            $debit = BigDecimal::of((string) $r->debit_base);
            $credit = BigDecimal::of((string) $r->credit_base);
            $running = $account->normal_balance === 'debit'
                ? $running->plus($debit)->minus($credit)
                : $running->plus($credit)->minus($debit);

            return [
                'entry_id' => (int) $r->entry_id,
                'entry_no' => $r->entry_no,
                'entry_date' => $r->entry_date,
                'memo' => $r->line_memo ?: $r->entry_memo,
                'debit' => (string) $debit->toScale(4, RoundingMode::HALF_UP),
                'credit' => (string) $credit->toScale(4, RoundingMode::HALF_UP),
                'running_balance' => (string) $running->toScale(4, RoundingMode::HALF_UP),
            ];
        });

        return [
            'account' => [
                'id' => $account->id,
                'code' => $account->code,
                'name_en' => $account->name_en,
                'type' => $account->type,
                'normal_balance' => $account->normal_balance,
            ],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'opening_balance' => (string) $opening->toScale(4, RoundingMode::HALF_UP),
            'lines' => $lines->all(),
            'closing_balance' => (string) $running->toScale(4, RoundingMode::HALF_UP),
        ];
    }

    private function openingBalance(Company $company, Account $account, CarbonInterface $from): BigDecimal
    {
        $row = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->where('je.is_reversed', false)
            ->where('jl.account_id', $account->id)
            ->whereDate('je.entry_date', '<', $from->toDateString())
            ->selectRaw('COALESCE(SUM(jl.debit_base), 0) as d, COALESCE(SUM(jl.credit_base), 0) as c')
            ->first();

        $opening = BigDecimal::of((string) ($account->opening_balance ?? '0'));
        $debit = BigDecimal::of((string) ($row?->d ?? '0'));
        $credit = BigDecimal::of((string) ($row?->c ?? '0'));

        return $account->normal_balance === 'debit'
            ? $opening->plus($debit)->minus($credit)
            : $opening->plus($credit)->minus($debit);
    }
}
