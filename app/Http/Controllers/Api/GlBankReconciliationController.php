<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankTransaction;
use App\Models\JournalLine;
use App\Services\Accounting\BankReconciliationService;
use App\Services\Accounting\BankStatementImporter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Replaces the legacy BankReconciliationController for the new double-entry-
 * aware flow. Legacy controller stays available so existing endpoints don't
 * break until the frontend is migrated.
 */
class GlBankReconciliationController extends Controller
{
    public function __construct(
        private readonly BankReconciliationService $recon,
        private readonly BankStatementImporter $importer,
    ) {}

    public function import(Request $request): JsonResponse
    {
        if (! $request->user()?->can('banking.statement.import')) {
            abort(403);
        }
        $data = $request->validate([
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', app('currentCompany')->id)],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.date' => ['required', 'date'],
            'lines.*.description' => ['nullable', 'string'],
            'lines.*.debit' => ['nullable', 'numeric'],
            'lines.*.credit' => ['nullable', 'numeric'],
            'lines.*.balance' => ['nullable', 'numeric'],
            'file_name' => ['nullable', 'string', 'max:255'],
        ]);

        $bank = BankAccount::query()->findOrFail($data['bank_account_id']);
        $batch = $this->importer->import(
            app('currentCompany'), $bank, $data['lines'],
            $request->user(), $data['file_name'] ?? null,
        );

        return response()->json($batch, 201);
    }

    public function match(Request $request): JsonResponse
    {
        if (! $request->user()?->can('banking.reconciliation.create')) {
            abort(403);
        }
        $data = $request->validate([
            'bank_transaction_id' => ['required', Rule::exists('bank_transactions', 'id')->where('company_id', app('currentCompany')->id)],
            'journal_line_id' => ['required', 'integer', 'exists:journal_lines,id'],
        ]);
        $bankTxn = BankTransaction::query()->findOrFail($data['bank_transaction_id']);
        $line = JournalLine::query()->findOrFail($data['journal_line_id']);
        try {
            $this->recon->match($bankTxn, $line, $request->user());
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($bankTxn->fresh());
    }

    public function unmatch(Request $request, string $companyId, string $bankTransactionId): JsonResponse
    {
        if (! $request->user()?->can('banking.reconciliation.create')) {
            abort(403);
        }
        $bankTxn = BankTransaction::query()->findOrFail($bankTransactionId);
        $this->recon->unmatch($bankTxn);

        return response()->json($bankTxn->fresh());
    }

    public function start(Request $request): JsonResponse
    {
        if (! $request->user()?->can('banking.reconciliation.create')) {
            abort(403);
        }
        $data = $request->validate([
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', app('currentCompany')->id)],
            'as_of' => ['required', 'date'],
            'statement_balance' => ['required', 'numeric'],
        ]);
        $bank = BankAccount::query()->findOrFail($data['bank_account_id']);
        $recon = $this->recon->createReconciliation(
            app('currentCompany'), $bank,
            CarbonImmutable::parse($data['as_of']),
            (string) $data['statement_balance'],
        );

        return response()->json($recon, 201);
    }

    public function complete(Request $request, string $companyId, string $reconId): JsonResponse
    {
        if (! $request->user()?->can('banking.reconciliation.complete')) {
            abort(403);
        }
        $data = $request->validate(['notes' => ['nullable', 'string']]);
        $recon = BankReconciliation::query()->findOrFail($reconId);
        try {
            $recon = $this->recon->complete($recon, $request->user(), $data['notes'] ?? null);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($recon);
    }
}
