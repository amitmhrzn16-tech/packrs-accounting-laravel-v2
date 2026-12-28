<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Accounting\DashboardFigures;
use App\Support\CompanyProfile;
use App\Support\NepaliFiscalYear;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The dashboard's shape and its accounting figures, for one company.
 *
 * Two things the old dashboard couldn't do:
 *
 *  - say which sections belong on screen. Every company got the courier layout,
 *    so a clothing shop saw rider reconciliation and a COD panel it would never
 *    use, and no stock or margin figures it would.
 *  - read the chart of accounts. `/stats` only ever queried `transactions`, so a
 *    company keeping its books through invoices and bills showed zeros while
 *    holding real balances.
 *
 * This returns the section list (profile ∩ enabled modules) plus the figures
 * those sections need. The courier layout is unchanged — `logistics` keeps its
 * existing sections in their existing order, and the frontend keeps rendering
 * them from the endpoints it already uses.
 */
class CompanyDashboardController extends Controller
{
    public function __construct(private readonly DashboardFigures $figures) {}

    public function __invoke(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $company = Company::findOrFail($companyId);

        $validated = $request->validate([
            'fiscal_year' => NepaliFiscalYear::rule(),
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        // One fiscal year: the one asked for, or the current one. A hand-picked
        // range still wins, and either end of it may be left to the year.
        $year = NepaliFiscalYear::forCompany($company, $validated['fiscal_year'] ?? null);
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from']) : $year->start;
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to']) : $year->end;

        $profile = $company->profile ?: 'blank';
        $modules = CompanyProfile::moduleState($companyId);
        $sections = CompanyProfile::resolve($profile, $modules);

        return response()->json([
            'profile' => $profile,
            'profile_label' => CompanyProfile::LABELS[$profile] ?? 'General',
            'is_courier' => CompanyProfile::isCourier($profile),
            'sections' => $sections,
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()] + $year->toArray(),
            'currency' => $company->currency,
            // Which ledger answered. The UI shows this so a reader can tell a
            // real zero from an empty ledger.
            'ledger' => $this->figures->usesJournal($companyId) ? 'journal' : 'transactions',
            // The last day posted to the journal inside the period, so a year
            // whose posting stopped halfway is not read as a whole one.
            'posted_to' => $this->figures->postedTo($companyId, $from, $to),
            'financials' => $this->financials($companyId, $sections, $from, $to),
        ]);
    }

    /**
     * Only compute what the resolved sections actually render. A courier
     * dashboard has no balance-sheet panel, so there is no reason to spend the
     * queries building one.
     */
    private function financials(string $companyId, array $sections, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];

        if (in_array('profit_loss', $sections, true)) {
            $out['profit_loss'] = $this->figures->profitAndLoss($companyId, $from, $to);
        }

        if (in_array('balance_sheet', $sections, true)) {
            $out['balance_sheet'] = $this->figures->balanceSheet($companyId, $to);
        }

        if (in_array('receivables', $sections, true)) {
            $out['receivables'] = $this->figures->controlBalance(
                $companyId, DashboardFigures::CONTROL_RECEIVABLE, $to,
            );
        }

        if (in_array('payables', $sections, true)) {
            $out['payables'] = $this->figures->controlBalance(
                $companyId, DashboardFigures::CONTROL_PAYABLE, $to,
            );
        }

        if (in_array('expense_categories', $sections, true)) {
            $out['expense_categories'] = $this->figures->expenseBreakdown($companyId, $from, $to);
        }

        return $out;
    }
}
