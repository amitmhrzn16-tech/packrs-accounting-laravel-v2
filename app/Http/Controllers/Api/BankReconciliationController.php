<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ImportBatch;
use App\Models\Transaction;
use App\Services\Banking\StatementFile;
use App\Services\Banking\StatementLines;
use App\Services\OnlineOrders\BankLumps;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class BankReconciliationController extends Controller
{
    /**
     * Get reconciliation data for a company (bank transactions with match status).
     */
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'bank_account_id' => 'nullable|string',
            'is_matched' => 'nullable|boolean',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = BankTransaction::where('company_id', $companyId)
            ->with('importBatch', 'matchedTransaction', 'bankMatch');

        if (! empty($validated['bank_account_id'])) {
            $query->where('bank_account_id', $validated['bank_account_id']);
        }

        if (isset($validated['is_matched'])) {
            $query->where('is_matched', $validated['is_matched']);
        }

        if (! empty($validated['start_date'])) {
            $query->whereDateFrom('date', $validated['start_date']);
        }

        if (! empty($validated['end_date'])) {
            $query->whereDateUpTo('date', $validated['end_date']);
        }

        $perPage = $validated['per_page'] ?? 20;
        $transactions = $query->orderBy('date', 'desc')
            ->paginate($perPage);

        return response()->json($transactions);
    }

    /**
     * Import bank transactions from a CSV or Excel file, or a CorporatePay PDF.
     *
     * Statements get downloaded for overlapping dates, so a line already on the
     * account is skipped rather than added again.
     */
    public function import(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'file' => 'required|file|mimes:csv,xlsx,xls,pdf|max:10240',
            'bank_account_id' => 'required|string|exists:bank_accounts,id',
        ]);

        $account = BankAccount::where('company_id', $companyId)->findOrFail($validated['bank_account_id']);

        $reader = app(StatementFile::class);
        $file = $request->file('file');
        $filePath = $file->store('imports', 'local');
        $fileName = $file->getClientOriginalName();
        $fileType = $file->getClientOriginalExtension();
        // Laravel 11 roots the `local` disk at storage/app/private, not
        // storage/app — using storage_path('app/'...) silently produces a
        // non-existent path. Always resolve through the disk.
        $fullPath = Storage::disk('local')->path($filePath);

        // Hard-fail loudly on encrypted spreadsheets — silent 0-count imports
        // are how this bug went undetected for so long.
        if ($reader->isLocked($fullPath)) {
            Storage::disk('local')->delete($filePath);

            return response()->json([
                'message' => StatementFile::LOCKED,
                'error_code' => 'ENCRYPTED_FILE',
            ], 422);
        }

        $importBatch = ImportBatch::create([
            'company_id' => $companyId,
            'file_name' => $fileName,
            'file_type' => $fileType,
            'file_url' => $filePath,
            'imported_by' => $request->user()->id,
            'imported_at' => now(),
        ]);

        try {
            $parsed = $reader->read($fullPath, $fileType);
            $reader->mustBeFor($account, $parsed['account']);
        } catch (\Throwable $e) {
            $importBatch->delete();
            Storage::disk('local')->delete($filePath);

            return response()->json([
                'message' => 'Could not read the uploaded file: '.$e->getMessage(),
                'error_code' => 'UNREADABLE_FILE',
            ], 422);
        }

        if ($parsed['header_row'] === null) {
            $importBatch->delete();
            Storage::disk('local')->delete($filePath);

            return response()->json([
                'message' => StatementFile::NO_HEADER,
                'error_code' => 'NO_HEADER_DETECTED',
                'sample_rows' => $parsed['sample_rows'],
            ], 422);
        }

        $errors = $parsed['errors'];

        ['added' => $transactionCount, 'already_there' => $alreadyThere] = app(StatementLines::class)
            ->add($account, $importBatch, $parsed['lines']);

        return response()->json([
            'message' => "Imported {$transactionCount} transactions"
                .($alreadyThere ? ", {$alreadyThere} were already here" : '')
                .(count($errors) ? ' ('.count($errors).' rows skipped)' : ''),
            'import_batch' => $importBatch,
            'transaction_count' => $transactionCount,
            'already_there' => $alreadyThere,
            'header_row' => $parsed['header_row'] + 1, // 1-based for humans
            'errors' => $errors,
        ], 201);
    }

    /**
     * Match a bank transaction with an internal transaction.
     */
    public function match(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'matched_txn_id' => 'required|string|exists:transactions,id',
            'match_confidence' => 'nullable|numeric|between:0,100',
        ]);

        $bankTransaction = BankTransaction::where('company_id', $companyId)
            ->findOrFail($id);

        $bankTransaction->update([
            'is_matched' => true,
            'matched_txn_id' => $validated['matched_txn_id'],
            'match_confidence' => $validated['match_confidence'] ?? 100,
        ]);

        $bankTransaction->load('importBatch', 'matchedTransaction');

        return response()->json($bankTransaction);
    }

    /**
     * Convert a bank transaction into an Income or Expense entry.
     *
     * Creates a new Transaction tied back to this BankTransaction so the
     * reconciliation row is automatically marked as matched. Used by the
     * "Add as Income" / "Add as Expense" actions on the reconciliation page.
     */
    public function convert(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'type' => 'required|in:income,expense',
            'category_id' => 'required|string|exists:categories,id',
            'amount' => 'nullable|numeric|min:0.01',
            'date' => 'nullable|date_format:Y-m-d',
            'payment_method' => 'nullable|string|max:100',
            'particulars' => 'nullable|string|max:1000',
            'reference_no' => 'nullable|string|max:100',
            'staff_id' => 'nullable|string|exists:staff,id',
        ]);

        // Route middleware already gates this on `bank_recon,edit` — anyone
        // who can edit the reconciliation can convert rows here. We don't
        // additionally require income/expenses add-perms because the user is
        // resolving a reconciliation row, not creating a free-form entry.
        $bankTransaction = BankTransaction::where('company_id', $companyId)
            ->findOrFail($id);

        if ($bankTransaction->is_matched) {
            return response()->json([
                'message' => 'This bank transaction has already been matched.',
            ], 422);
        }

        // The bank pays a shop's Fonepay in lumps. Where each payment is an entry
        // already, the lump as an entry too would count the money twice.
        if ($validated['type'] === 'income' && app(BankLumps::class)->matchLines($companyId, $request->user(), $bankTransaction->id) > 0) {
            return response()->json([
                'message' => 'Nothing was added. This money is already in Income, one entry for each online payment,'
                    .' and the line is now matched to them. Reload the page.',
            ], 422);
        }

        // Default amount/date from the bank row when caller didn't override.
        // Debit-side amounts naturally flow to expenses; credits to income.
        $defaultAmount = $validated['type'] === 'income'
            ? (float) $bankTransaction->credit
            : (float) $bankTransaction->debit;
        $amount = isset($validated['amount']) ? (float) $validated['amount'] : $defaultAmount;

        if ($amount <= 0) {
            return response()->json([
                'message' => 'Amount must be greater than zero. The selected bank row has no '
                    .($validated['type'] === 'income' ? 'credit' : 'debit').' amount — enter one manually.',
            ], 422);
        }

        if ($validated['type'] === 'expense') {
            app(PaymentBalanceService::class)
                ->assertSufficient($companyId, $validated['payment_method'] ?? null, $amount);
        }

        $transaction = DB::transaction(function () use ($bankTransaction, $validated, $amount, $companyId, $request) {
            $txn = Transaction::create([
                'company_id' => $companyId,
                'type' => $validated['type'],
                'amount' => $amount,
                'category_id' => $validated['category_id'],
                'date' => $validated['date'] ?? optional($bankTransaction->date)->format('Y-m-d'),
                'payment_method' => $validated['payment_method'] ?? null,
                'particulars' => $validated['particulars'] ?? $bankTransaction->description,
                'reference_no' => $validated['reference_no'] ?? null,
                'bank_account_id' => $bankTransaction->bank_account_id,
                'bank_txn_id' => $bankTransaction->id,
                'is_reconciled' => true,
                'created_by_id' => $request->user()->id,
                'source' => 'bank_reconciliation',
                'source_id' => $bankTransaction->id,
            ]);

            $bankTransaction->update([
                'is_matched' => true,
                'matched_txn_id' => $txn->id,
                'match_confidence' => 100,
            ]);

            return $txn;
        });

        $transaction->load('category', 'creator');

        app(SlackNotifier::class)->notifyForCompanyId(
            $companyId,
            SlackNotifier::MODULE_TRANSACTIONS,
            ucfirst($transaction->type).' created from bank reconciliation',
            [
                'Type' => $transaction->type,
                'Amount' => number_format((float) $transaction->amount, 2),
                'Date' => $transaction->date,
                'Category' => optional($transaction->category)->name,
                'Payment method' => $transaction->payment_method,
                'Particulars' => $transaction->particulars,
                'Created by' => $request->user()->name ?? $request->user()->email,
            ]
        );

        $bankTransaction->load('importBatch', 'matchedTransaction');

        return response()->json([
            'transaction' => $transaction,
            'bank_transaction' => $bankTransaction,
        ], 201);
    }

    /**
     * Find and delete duplicate unmatched bank transactions.
     *
     * Duplicates are rows that share the same (bank_account_id, date, debit,
     * credit, description). For each duplicate group we keep the earliest
     * created row and delete the rest. Matched rows are never touched, even
     * if they appear to be duplicates — they're tied to real Transactions.
     */
    public function removeDuplicates(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'bank_account_id' => 'nullable|string',
        ]);

        $query = BankTransaction::where('company_id', $companyId)
            ->where('is_matched', false);
        if (! empty($validated['bank_account_id'])) {
            $query->where('bank_account_id', $validated['bank_account_id']);
        }

        // Group by the natural key. Trim and lowercase the description so
        // whitespace and casing variations don't hide duplicates.
        $rows = $query->orderBy('created_at', 'asc')->get([
            'id', 'bank_account_id', 'date', 'debit', 'credit', 'description', 'created_at',
        ]);

        $seen = [];
        $toDelete = [];
        foreach ($rows as $r) {
            $key = implode('|', [
                (string) $r->bank_account_id,
                optional($r->date)->format('Y-m-d') ?? '',
                number_format((float) $r->debit, 2, '.', ''),
                number_format((float) $r->credit, 2, '.', ''),
                strtolower(trim((string) ($r->description ?? ''))),
            ]);
            if (isset($seen[$key])) {
                $toDelete[] = $r->id;
            } else {
                $seen[$key] = $r->id;
            }
        }

        if (empty($toDelete)) {
            return response()->json([
                'message' => 'No duplicates found.',
                'deleted_count' => 0,
            ]);
        }

        $deleted = BankTransaction::where('company_id', $companyId)
            ->where('is_matched', false)
            ->whereIn('id', $toDelete)
            ->delete();

        return response()->json([
            'message' => "Removed {$deleted} duplicate transaction(s).",
            'deleted_count' => $deleted,
        ]);
    }

    /**
     * Unmatch a bank transaction.
     */
    public function unmatch(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $bankTransaction = BankTransaction::where('company_id', $companyId)
            ->findOrFail($id);

        $bankTransaction->update([
            'is_matched' => false,
            'matched_txn_id' => null,
            'match_confidence' => null,
        ]);

        $bankTransaction->load('importBatch', 'matchedTransaction');

        return response()->json($bankTransaction);
    }
}
