<?php

namespace App\Services\Accounting;

use App\Models\Company;
use App\Models\FiscalYear;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Balance sheet as-of a given date. Includes opening balances and computes
 * Current-Year Earnings on the fly (net profit of the current fiscal year
 * through the as-of date).
 */
class BalanceSheetService
{
    public function __construct(private readonly IncomeStatementService $pnl) {}

    public function generate(Company $company, CarbonInterface $asOf): array
    {
        $rows = $this->fetchBalances($company, $asOf);

        $sections = [
            'asset' => [
                'subtypes' => ['current_asset' => [], 'non_current_asset' => []],
                'total' => BigDecimal::zero(),
            ],
            'liability' => [
                'subtypes' => ['current_liability' => [], 'non_current_liability' => []],
                'total' => BigDecimal::zero(),
            ],
            'equity' => [
                'subtypes' => ['equity' => []],
                'total' => BigDecimal::zero(),
            ],
        ];

        foreach ($rows as $row) {
            $debit = BigDecimal::of((string) $row->debit_total);
            $credit = BigDecimal::of((string) $row->credit_total);
            $opening = BigDecimal::of((string) ($row->opening_balance ?: '0'));

            // For asset accounts (debit-normal) the balance is opening + debit − credit.
            $balance = $row->normal_balance === 'debit'
                ? $opening->plus($debit)->minus($credit)
                : $opening->plus($credit)->minus($debit);

            $balance = $balance->toScale(4, RoundingMode::HALF_UP);
            if ($balance->isZero()) {
                continue;
            }

            $section = $row->type;
            $subtype = $row->subtype ?? ($row->type.'_misc');

            if (! isset($sections[$section]['subtypes'][$subtype])) {
                $sections[$section]['subtypes'][$subtype] = [];
            }

            $sections[$section]['subtypes'][$subtype][] = [
                'account_id' => (int) $row->id,
                'code' => $row->code,
                'name_en' => $row->name_en,
                'name_ne' => $row->name_ne,
                'amount' => (string) $balance,
            ];
            $sections[$section]['total'] = $sections[$section]['total']->plus($balance);
        }

        // Compute current-year earnings from the P&L.
        $fyStart = $this->fiscalYearStart($company, $asOf);
        $netProfit = $this->pnl->netProfit($company, $fyStart, $asOf);
        if (! $netProfit->isZero()) {
            $sections['equity']['subtypes']['equity'][] = [
                'account_id' => null,
                'code' => '3300',
                'name_en' => 'Current Year Earnings',
                'name_ne' => null,
                'amount' => (string) $netProfit->toScale(4, RoundingMode::HALF_UP),
            ];
            $sections['equity']['total'] = $sections['equity']['total']->plus($netProfit);
        }

        $totalAssets = $sections['asset']['total']->toScale(4, RoundingMode::HALF_UP);
        $totalLiabEquity = $sections['liability']['total']->plus($sections['equity']['total'])
            ->toScale(4, RoundingMode::HALF_UP);
        $difference = $totalAssets->minus($totalLiabEquity)->abs();

        return [
            'as_of' => $asOf->toDateString(),
            'base_currency' => $company->baseCurrency?->code,
            'assets' => $this->presentSection($sections['asset']),
            'liabilities' => $this->presentSection($sections['liability']),
            'equity' => $this->presentSection($sections['equity']),
            'totals' => [
                'assets' => (string) $totalAssets,
                'liabilities_and_equity' => (string) $totalLiabEquity,
                'difference' => (string) $difference,
                'balanced' => $difference->isZero(),
            ],
        ];
    }

    private function fetchBalances(Company $company, CarbonInterface $asOf)
    {
        return DB::table('accounts as a')
            ->leftJoin('journal_lines as jl', 'jl.account_id', '=', 'a.id')
            ->leftJoin('journal_entries as je', function ($join) use ($asOf) {
                $join->on('je.id', '=', 'jl.journal_entry_id')
                    ->where('je.is_posted', true)
                    ->where('je.is_reversed', false)
                    ->whereDate('je.entry_date', '<=', $asOf->toDateString());
            })
            ->where('a.company_id', $company->id)
            ->whereIn('a.type', ['asset', 'liability', 'equity'])
            ->groupBy('a.id', 'a.code', 'a.name_en', 'a.name_ne', 'a.type', 'a.subtype', 'a.normal_balance', 'a.opening_balance')
            ->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name_en, a.name_ne, a.type, a.subtype, a.normal_balance, a.opening_balance, COALESCE(SUM(jl.debit_base), 0) as debit_total, COALESCE(SUM(jl.credit_base), 0) as credit_total')
            ->get();
    }

    private function fiscalYearStart(Company $company, CarbonInterface $asOf): CarbonInterface
    {
        $year = FiscalYear::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereDate('start_date', '<=', $asOf->toDateString())
            ->whereDate('end_date', '>=', $asOf->toDateString())
            ->first();

        if ($year) {
            return CarbonImmutable::parse($year->start_date);
        }

        $start = (int) ($company->fiscal_year_start_month ?: 1);
        $d = CarbonImmutable::parse($asOf);
        $candidate = $d->copy()->month($start)->day(1)->startOfDay();
        if ($d->lt($candidate)) {
            $candidate = $candidate->subYear();
        }

        return $candidate;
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
            'sections' => $presented,
            'total' => (string) $section['total']->toScale(4, RoundingMode::HALF_UP),
        ];
    }
}
