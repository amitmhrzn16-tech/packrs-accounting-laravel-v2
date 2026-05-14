<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankTransaction;
use App\Models\ImportBatch;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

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
            $query->where('bank_account_id', $validated['bank_account_id']);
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

            $rows = strtolower($fileType) === 'csv'
                ? $this->readCsvRows($fullPath)
                : $this->readSpreadsheetRows($fullPath);

            foreach ($rows as $row) {
                $date = $this->parseDate($row['date'] ?? null);
                if (! $date) {
                    continue; // skip rows without a parseable date (NOT NULL column)
                }

                BankTransaction::create([
                    'company_id' => $companyId,
                    'import_batch_id' => $importBatch->id,
                    'bank_account_id' => $validated['bank_account_id'],
                    'date' => $date,
                    'description' => $row['description'] ?? null,
                    'debit' => $this->parseAmount($row['debit'] ?? null),
                    'credit' => $this->parseAmount($row['credit'] ?? null),
                    'balance' => $this->parseAmount($row['balance'] ?? null),
                    'is_matched' => false,
                ]);
                $transactionCount++;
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

    /**
     * Map raw header strings to canonical column keys. Bank exports use varied
     * casings and synonyms ("Withdrawal"/"Deposit"), so we normalise here.
     */
    private function canonicalKey(string $header): ?string
    {
        $h = strtolower(trim($header));
        $h = preg_replace('/[^a-z0-9]+/', '', $h) ?? '';

        return match (true) {
            in_array($h, ['date', 'txndate', 'transactiondate', 'postingdate', 'valuedate'], true) => 'date',
            in_array($h, ['description', 'narration', 'particulars', 'details', 'memo', 'remarks'], true) => 'description',
            in_array($h, ['debit', 'withdrawal', 'withdrawals', 'dr', 'debitamount'], true) => 'debit',
            in_array($h, ['credit', 'deposit', 'deposits', 'cr', 'creditamount'], true) => 'credit',
            in_array($h, ['balance', 'runningbalance', 'closingbalance'], true) => 'balance',
            default => null,
        };
    }

    /**
     * Read a CSV file and return rows keyed by canonical column names.
     */
    private function readCsvRows(string $path): array
    {
        $csv = Reader::createFromPath($path);
        $csv->setHeaderOffset(0);
        $headers = $csv->getHeader();
        $map = [];
        foreach ($headers as $h) {
            if ($key = $this->canonicalKey((string) $h)) {
                $map[$h] = $key;
            }
        }

        $rows = [];
        foreach ($csv->getRecords() as $record) {
            $row = [];
            foreach ($map as $origKey => $canon) {
                $row[$canon] = $record[$origKey] ?? null;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Read an xlsx/xls file and return rows keyed by canonical column names.
     */
    private function readSpreadsheetRows(string $path): array
    {
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $data = $sheet->toArray(null, true, false, false);
        if (empty($data)) {
            return [];
        }

        $headerRow = array_shift($data);
        $map = []; // column index => canonical key
        $dateColIdx = null;
        foreach ($headerRow as $idx => $h) {
            if (! is_string($h) && ! is_numeric($h)) continue;
            $key = $this->canonicalKey((string) $h);
            if ($key) {
                $map[$idx] = $key;
                if ($key === 'date') {
                    $dateColIdx = $idx;
                }
            }
        }

        $rows = [];
        foreach ($data as $rowIdx => $cells) {
            if ($this->isEmptyRow($cells)) continue;
            $row = [];
            foreach ($map as $idx => $canon) {
                $val = $cells[$idx] ?? null;
                if ($canon === 'date' && is_numeric($val)) {
                    // Excel serial date -> ISO string
                    try {
                        $val = ExcelDate::excelToDateTimeObject((float) $val)->format('Y-m-d');
                    } catch (\Throwable) {
                        // leave as-is; parseDate will handle/skip
                    }
                }
                $row[$canon] = $val;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function isEmptyRow(array $cells): bool
    {
        foreach ($cells as $c) {
            if ($c !== null && $c !== '' && $c !== false) return false;
        }
        return true;
    }

    /**
     * Parse a date value (string or Excel serial already converted upstream).
     * Returns Y-m-d on success or null on failure.
     */
    private function parseDate($value): ?string
    {
        if ($value === null || $value === '') return null;
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Parse a money cell. Handles commas, currency symbols, parentheses for
     * negatives, and blanks.
     */
    private function parseAmount($value): float
    {
        if ($value === null || $value === '') return 0.0;
        if (is_numeric($value)) return (float) $value;
        $s = trim((string) $value);
        $negative = false;
        if (preg_match('/^\((.*)\)$/', $s, $m)) {
            $negative = true;
            $s = $m[1];
        }
        $s = preg_replace('/[^0-9.\-]/', '', $s) ?? '';
        if ($s === '' || $s === '-' || $s === '.') return 0.0;
        $n = (float) $s;
        return $negative ? -$n : $n;
    }
}
