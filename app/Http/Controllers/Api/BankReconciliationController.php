<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankTransaction;
use App\Models\ImportBatch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader;

class BankReconciliationController extends Controller
{
    /**
     * Get reconciliation data for a company (bank transactions with match status).
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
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
            ->with('importBatch', 'matchedTransaction');

        if (!empty($validated['bank_account_id'])) {
            $query->whereHas('importBatch', function ($q) use ($validated) {
                $q->where('bank_account_id', $validated['bank_account_id']);
            });
        }

        if (isset($validated['is_matched'])) {
            $query->where('is_matched', $validated['is_matched']);
        }

        if (!empty($validated['start_date'])) {
            $query->whereDate('date', '>=', $validated['start_date']);
        }

        if (!empty($validated['end_date'])) {
            $query->whereDate('date', '<=', $validated['end_date']);
        }

        $perPage = $validated['per_page'] ?? 20;
        $transactions = $query->orderBy('date', 'desc')
            ->paginate($perPage);

        return response()->json($transactions);
    }

    /**
     * Import bank transactions from CSV/Excel file.
     */
    public function import(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'file' => 'required|file|mimes:csv,xlsx,xls|max:10240',
            'bank_account_id' => 'required|string|exists:bank_accounts,id',
        ]);

        try {
            $file = $request->file('file');
            $filePath = $file->store('imports', 'local');
            $fileName = $file->getClientOriginalName();
            $fileType = $file->getClientOriginalExtension();

            // Create import batch
            $importBatch = ImportBatch::create([
                'company_id' => $companyId,
                'file_name' => $fileName,
                'file_type' => $fileType,
                'file_url' => $filePath,
                'imported_by' => $request->user()->id,
                'imported_at' => now(),
            ]);

            // Parse and import transactions
            $fullPath = storage_path('app/' . $filePath);
            $transactionCount = 0;

            if ($fileType === 'csv') {
                $csv = Reader::createFromPath($fullPath);
                $csv->setHeaderOffset(0);
                $records = $csv->getRecords();

                foreach ($records as $record) {
                    BankTransaction::create([
                        'company_id' => $companyId,
                        'import_batch_id' => $importBatch->id,
                        'date' => $record['date'] ?? null,
                        'description' => $record['description'] ?? null,
                        'debit' => isset($record['debit']) ? (float) $record['debit'] : 0,
                        'credit' => isset($record['credit']) ? (float) $record['credit'] : 0,
                        'balance' => isset($record['balance']) ? (float) $record['balance'] : 0,
                        'is_matched' => false,
                    ]);
                    $transactionCount++;
                }
            } else {
                // Handle Excel files (you may need to install a package like maatwebsite/excel)
                // This is a placeholder for Excel handling
                $transactionCount = 0;
            }

            $importBatch->update(['row_count' => $transactionCount]);

            return response()->json([
                'message' => "Imported {$transactionCount} transactions successfully",
                'import_batch' => $importBatch,
                'transaction_count' => $transactionCount,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Import failed',
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Match a bank transaction with an internal transaction.
     */
    public function match(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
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
     * Unmatch a bank transaction.
     */
    public function unmatch(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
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
