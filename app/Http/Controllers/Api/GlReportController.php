<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Services\Accounting\BalanceSheetService;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\IncomeStatementService;
use App\Services\Accounting\LedgerReportService;
use App\Services\Accounting\TrialBalanceService;
use App\Services\Accounting\VatReturnService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GlReportController extends Controller
{
    public function __construct(
        private readonly TrialBalanceService $trialBalance,
        private readonly IncomeStatementService $incomeStatement,
        private readonly BalanceSheetService $balanceSheet,
        private readonly CashFlowService $cashFlow,
        private readonly VatReturnService $vat,
        private readonly LedgerReportService $ledger,
    ) {}

    public function trialBalance(Request $request): JsonResponse
    {
        if (! $request->user()?->can('reports.financial.view')) {
            abort(403);
        }

        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['required', 'date'],
        ]);

        $company = app('currentCompany');
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : null;
        $to = CarbonImmutable::parse($data['to']);

        return response()->json($this->trialBalance->generate($company, $from, $to));
    }

    public function incomeStatement(Request $request): JsonResponse
    {
        if (! $request->user()?->can('reports.financial.view')) {
            abort(403);
        }
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        return response()->json($this->incomeStatement->generate(
            app('currentCompany'),
            CarbonImmutable::parse($data['from']),
            CarbonImmutable::parse($data['to']),
        ));
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        if (! $request->user()?->can('reports.financial.view')) {
            abort(403);
        }
        $data = $request->validate([
            'as_of' => ['required', 'date'],
        ]);

        return response()->json($this->balanceSheet->generate(
            app('currentCompany'),
            CarbonImmutable::parse($data['as_of']),
        ));
    }

    public function vatReturn(Request $request): JsonResponse
    {
        if (! $request->user()?->can('tax.return.view')) {
            abort(403);
        }
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        return response()->json($this->vat->generate(
            app('currentCompany'),
            CarbonImmutable::parse($data['from']),
            CarbonImmutable::parse($data['to']),
        ));
    }

    public function salesBook(Request $request): JsonResponse
    {
        if (! $request->user()?->can('tax.return.view')) {
            abort(403);
        }
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        return response()->json($this->vat->salesBook(
            app('currentCompany'),
            CarbonImmutable::parse($data['from']),
            CarbonImmutable::parse($data['to']),
        ));
    }

    public function purchaseBook(Request $request): JsonResponse
    {
        if (! $request->user()?->can('tax.return.view')) {
            abort(403);
        }
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        return response()->json($this->vat->purchaseBook(
            app('currentCompany'),
            CarbonImmutable::parse($data['from']),
            CarbonImmutable::parse($data['to']),
        ));
    }

    public function ledger(Request $request, string $companyId, int $accountId): JsonResponse
    {
        if (! $request->user()?->can('reports.financial.view')) {
            abort(403);
        }
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);
        $account = Account::query()->findOrFail($accountId);

        return response()->json($this->ledger->forAccount(
            app('currentCompany'),
            $account,
            CarbonImmutable::parse($data['from']),
            CarbonImmutable::parse($data['to']),
        ));
    }

    public function cashFlow(Request $request): JsonResponse
    {
        if (! $request->user()?->can('reports.financial.view')) {
            abort(403);
        }
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        return response()->json($this->cashFlow->generate(
            app('currentCompany'),
            CarbonImmutable::parse($data['from']),
            CarbonImmutable::parse($data['to']),
        ));
    }
}
