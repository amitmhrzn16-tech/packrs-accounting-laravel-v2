<?php

namespace App\Services\Accounting;

use App\Models\Company;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Cash flow — DIRECT method on cash/bank accounts. Walks every posted line
 * that touches a cash or bank-control account, classifies the counterpart by
 * account type (income/expense => operating, equity => financing,
 * non_current_asset => investing, etc.).
 *
 * Indirect derivation would require working-capital deltas, which we defer
 * until AR/AP are live; for now the direct cash view is more trustworthy.
 */
class CashFlowService
{
    public function generate(Company $company, CarbonInterface $from, CarbonInterface $to): array
    {
        $cashAccountIds = DB::table('accounts')
            ->where('company_id', $company->id)
            ->whereIn('control_type', ['cash', 'bank'])
            ->orWhere(function ($q) use ($company) {
                $q->where('company_id', $company->id)
                    ->whereIn('code', ['1110', '1120'])
                    ->orWhere('code', 'like', '112%');
            })
            ->pluck('id');

        if ($cashAccountIds->isEmpty()) {
            return $this->emptyResult($company, $from, $to);
        }

        $classified = ['operating' => [], 'investing' => [], 'financing' => []];
        $totals = ['operating' => BigDecimal::zero(), 'investing' => BigDecimal::zero(), 'financing' => BigDecimal::zero()];

        $cashEntries = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->where('je.is_reversed', false)
            ->whereDate('je.entry_date', '>=', $from->toDateString())
            ->whereDate('je.entry_date', '<=', $to->toDateString())
            ->whereIn('jl.account_id', $cashAccountIds)
            ->select('je.id as entry_id', 'jl.debit_base', 'jl.credit_base')
            ->get();

        foreach ($cashEntries as $cashLine) {
            // Each JE that touches cash: look at the non-cash counterpart
            // lines and attribute the net cash change there.
            $counterLines = DB::table('journal_lines as jl')
                ->join('accounts as a', 'a.id', '=', 'jl.account_id')
                ->where('jl.journal_entry_id', $cashLine->entry_id)
                ->whereNotIn('jl.account_id', $cashAccountIds)
                ->selectRaw('a.type, a.subtype, a.id, a.code, a.name_en, jl.debit_base, jl.credit_base')
                ->get();

            foreach ($counterLines as $line) {
                $section = $this->classify($line->type, $line->subtype);
                $net = BigDecimal::of((string) $line->credit_base)->minus((string) $line->debit_base);
                // Positive net = counterparty was credited = cash was debited = cash inflow.

                $key = (string) $line->id;
                if (! isset($classified[$section][$key])) {
                    $classified[$section][$key] = [
                        'account_id' => (int) $line->id,
                        'code' => $line->code,
                        'name_en' => $line->name_en,
                        'amount' => BigDecimal::zero(),
                    ];
                }

                $classified[$section][$key]['amount'] = $classified[$section][$key]['amount']->plus($net);
                $totals[$section] = $totals[$section]->plus($net);
            }
        }

        // Opening + closing cash.
        $openingCash = $this->cashBalance($company, $cashAccountIds, $from->copy()->subDay());
        $closingCash = $this->cashBalance($company, $cashAccountIds, $to);
        $netChange = $closingCash->minus($openingCash);

        $out = [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'base_currency' => $company->baseCurrency?->code,
            'opening_cash' => (string) $openingCash->toScale(4, RoundingMode::HALF_UP),
            'closing_cash' => (string) $closingCash->toScale(4, RoundingMode::HALF_UP),
            'net_change' => (string) $netChange->toScale(4, RoundingMode::HALF_UP),
            'operating' => $this->presentSection($classified['operating'], $totals['operating']),
            'investing' => $this->presentSection($classified['investing'], $totals['investing']),
            'financing' => $this->presentSection($classified['financing'], $totals['financing']),
        ];

        $sumSections = $totals['operating']->plus($totals['investing'])->plus($totals['financing']);
        $out['reconciliation'] = [
            'sum_of_sections' => (string) $sumSections->toScale(4, RoundingMode::HALF_UP),
            'matches_net_change' => $sumSections->toScale(4, RoundingMode::HALF_UP)
                ->compareTo($netChange->toScale(4, RoundingMode::HALF_UP)) === 0,
        ];

        return $out;
    }

    private function cashBalance(Company $company, $cashAccountIds, CarbonInterface $asOf): BigDecimal
    {
        $row = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->where('je.is_reversed', false)
            ->whereIn('jl.account_id', $cashAccountIds)
            ->whereDate('je.entry_date', '<=', $asOf->toDateString())
            ->selectRaw('COALESCE(SUM(jl.debit_base), 0) as d, COALESCE(SUM(jl.credit_base), 0) as c')
            ->first();

        $opening = DB::table('accounts')
            ->where('company_id', $company->id)
            ->whereIn('id', $cashAccountIds)
            ->sum('opening_balance');

        return BigDecimal::of((string) $opening)
            ->plus((string) ($row?->d ?? '0'))
            ->minus((string) ($row?->c ?? '0'));
    }

    private function classify(string $type, ?string $subtype): string
    {
        if (in_array($type, ['income', 'expense'], true)) {
            return 'operating';
        }
        if ($type === 'asset' && $subtype === 'current_asset') {
            return 'operating';
        }
        if ($type === 'asset' && $subtype === 'non_current_asset') {
            return 'investing';
        }
        if ($type === 'liability' && $subtype === 'current_liability') {
            return 'operating';
        }
        if ($type === 'liability' && $subtype === 'non_current_liability') {
            return 'financing';
        }
        if ($type === 'equity') {
            return 'financing';
        }
        return 'operating';
    }

    private function presentSection(array $lines, BigDecimal $total): array
    {
        return [
            'lines' => array_values(array_map(fn ($l) => [
                'account_id' => $l['account_id'],
                'code' => $l['code'],
                'name_en' => $l['name_en'],
                'amount' => (string) $l['amount']->toScale(4, RoundingMode::HALF_UP),
            ], $lines)),
            'total' => (string) $total->toScale(4, RoundingMode::HALF_UP),
        ];
    }

    private function emptyResult(Company $company, CarbonInterface $from, CarbonInterface $to): array
    {
        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'base_currency' => $company->baseCurrency?->code,
            'opening_cash' => '0.0000',
            'closing_cash' => '0.0000',
            'net_change' => '0.0000',
            'operating' => ['lines' => [], 'total' => '0.0000'],
            'investing' => ['lines' => [], 'total' => '0.0000'],
            'financing' => ['lines' => [], 'total' => '0.0000'],
            'reconciliation' => ['sum_of_sections' => '0.0000', 'matches_net_change' => true],
        ];
    }
}
