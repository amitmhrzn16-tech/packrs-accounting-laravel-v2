<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ImportBatch;
use App\Models\Transaction;
use App\Services\Banking\CorporatePayStatement;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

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
        if ($this->isEncryptedOoxml($fullPath)) {
            Storage::disk('local')->delete($filePath);

            return response()->json([
                'message' => 'This file is password-protected. Open it in Excel/LibreOffice, enter the password, then File → Save As without password protection (or export as CSV) and upload the unencrypted copy.',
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
            $parsed = match (strtolower($fileType)) {
                'csv' => $this->parseCsv($fullPath),
                'pdf' => $this->parsePdf($fullPath, $account),
                default => $this->parseSpreadsheet($fullPath),
            };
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
                'message' => 'Could not find a header row with at least a Date column plus one of Debit / Credit / Balance / Description in the first 50 rows. Check the file structure.',
                'error_code' => 'NO_HEADER_DETECTED',
                'sample_rows' => $parsed['sample_rows'],
            ], 422);
        }

        $transactionCount = 0;
        $alreadyThere = 0;
        $errors = $parsed['errors'];
        $known = $this->knownLines($account, $parsed['rows']);

        foreach ($parsed['rows'] as $row) {
            $date = $this->parseDate($row['date'] ?? null);
            if (! $date) {
                $errors[] = [
                    'row' => $row['__row_number'] ?? null,
                    'reason' => 'Missing or unparseable date',
                ];

                continue;
            }

            $line = [
                'date' => $date,
                'description' => $row['description'] ?? null,
                'debit' => $this->parseAmount($row['debit'] ?? null),
                'credit' => $this->parseAmount($row['credit'] ?? null),
                'balance' => $this->parseAmount($row['balance'] ?? null),
            ];
            $key = $this->lineKey($line);
            if (($known[$key] ?? 0) > 0) {
                $known[$key]--;
                $alreadyThere++;

                continue;
            }

            BankTransaction::create([
                'company_id' => $companyId,
                'import_batch_id' => $importBatch->id,
                'bank_account_id' => $account->id,
                'is_matched' => false,
            ] + $line);
            $transactionCount++;
        }

        $importBatch->update(['row_count' => $transactionCount]);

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
     * Read a CSV file as a 2D positional array (row index → column index → value).
     * Uses PHP's native fgetcsv — no third-party CSV library required.
     */
    private function readRawCsv(string $path): array
    {
        $f = @fopen($path, 'r');
        if (! $f) {
            throw new \RuntimeException("Could not open CSV file at {$path}");
        }
        // Strip a UTF-8 BOM if present so the first column header isn't
        // silently prefixed with \xEF\xBB\xBF and unmatchable.
        $bom = fread($f, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($f);
        }
        $rows = [];
        while (($cells = fgetcsv($f, 0, ',', '"', '\\')) !== false) {
            $rows[] = $cells;
        }
        fclose($f);

        return $rows;
    }

    /**
     * Read an xlsx/xls file as a 2D positional array.
     */
    private function readRawSpreadsheet(string $path): array
    {
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();

        return $sheet->toArray(null, true, false, false);
    }

    /**
     * Detect the most likely header row in the first 50 rows. A row qualifies
     * if it contains a Date column plus at least one other canonical column
     * (debit/credit/balance/description). Returns [rowIndex, colMap] or
     * [null, []] if nothing matches.
     *
     * Widened from 15 → 50 because real bank exports (e.g. Laxmi Sunrise,
     * NIC Asia) prefix the table with up to ~18 rows of branding, account
     * metadata, statement-period info, and a blank "Account Activity"
     * separator before the actual column header lands.
     */
    private function detectHeaderRow(array $raw): array
    {
        $bestIdx = null;
        $bestMap = [];
        $bestScore = 0;

        $scanLimit = min(50, count($raw));
        for ($rowIdx = 0; $rowIdx < $scanLimit; $rowIdx++) {
            $cells = $raw[$rowIdx] ?? [];
            $map = [];
            foreach ($cells as $colIdx => $h) {
                if (! is_string($h) && ! is_numeric($h)) {
                    continue;
                }
                $key = $this->canonicalKey((string) $h);
                if ($key) {
                    $map[$colIdx] = $key;
                }
            }
            $hasDate = in_array('date', $map, true);
            $distinct = count(array_unique($map));
            if ($hasDate && $distinct >= 2 && $distinct > $bestScore) {
                $bestScore = $distinct;
                $bestIdx = $rowIdx;
                $bestMap = $map;
            }
        }

        return [$bestIdx, $bestMap];
    }

    /**
     * Parse a raw 2D array using the detected header row.
     */
    private function parseRaw(array $raw): array
    {
        [$headerIdx, $colMap] = $this->detectHeaderRow($raw);

        if ($headerIdx === null) {
            return [
                'rows' => [],
                'header_row' => null,
                'errors' => [],
                // Preview up to 5 rows so the user can see what we saw.
                'sample_rows' => array_slice($raw, 0, 5),
            ];
        }

        $rows = [];
        $errors = [];
        for ($i = $headerIdx + 1; $i < count($raw); $i++) {
            $cells = $raw[$i] ?? [];
            if ($this->isEmptyRow($cells)) {
                continue;
            }

            $row = ['__row_number' => $i + 1]; // 1-based for humans
            foreach ($colMap as $colIdx => $canon) {
                $val = $cells[$colIdx] ?? null;
                if ($canon === 'date' && is_numeric($val)) {
                    try {
                        $val = ExcelDate::excelToDateTimeObject((float) $val)->format('Y-m-d');
                    } catch (\Throwable) {
                        // leave as-is; parseDate will reject if unrecoverable
                    }
                }
                $row[$canon] = $val;
            }
            $rows[] = $row;
        }

        return [
            'rows' => $rows,
            'header_row' => $headerIdx,
            'errors' => $errors,
            'sample_rows' => [],
        ];
    }

    private function parseCsv(string $path): array
    {
        return $this->parseRaw($this->readRawCsv($path));
    }

    /**
     * The PDF names its own account, so it can be told apart from a statement
     * of another one, which a spreadsheet cannot.
     */
    private function parsePdf(string $path, BankAccount $account): array
    {
        $statement = app(CorporatePayStatement::class)->read($path);

        $theirs = (string) $statement['account'];
        $ours = preg_replace('/\D/', '', (string) $account->account_number);
        if (strlen($theirs) >= 4 && strlen($ours) >= 4 && substr($theirs, -4) !== substr($ours, -4)) {
            throw new \RuntimeException('it is for the account ending '.substr($theirs, -4)
                .', and the one you chose ends '.substr($ours, -4).'.');
        }

        return [
            'rows' => array_map(fn (array $row, int $i) => $row + ['__row_number' => $i + 1], $statement['rows'], array_keys($statement['rows'])),
            'header_row' => 0,
            'errors' => [],
            'sample_rows' => [],
        ];
    }

    /**
     * How many times each line of the uploaded days is on the account already.
     *
     * Counted rather than flagged: two equal payments on one day are two lines,
     * and uploading them again must find both.
     *
     * @return array<string, int>
     */
    private function knownLines(BankAccount $account, array $rows): array
    {
        $days = array_filter(array_map(fn (array $row) => $this->parseDate($row['date'] ?? null), $rows));
        if ($days === []) {
            return [];
        }

        return BankTransaction::where('company_id', $account->company_id)
            ->where('bank_account_id', $account->id)
            ->whereDateFrom('date', min($days))
            ->whereDateUpTo('date', max($days))
            ->get(['date', 'description', 'debit', 'credit', 'balance'])
            ->countBy(fn (BankTransaction $line) => $this->lineKey([
                'date' => $line->date->toDateString(), 'description' => $line->description,
                'debit' => $line->debit, 'credit' => $line->credit, 'balance' => $line->balance,
            ]))->all();
    }

    /**
     * What makes a line itself. The balance after it does, when the statement
     * gives one; the wording does not, since the same line reads differently
     * as PDF and as Excel.
     */
    private function lineKey(array $line): string
    {
        $money = array_map(fn ($side) => number_format((float) $line[$side], 2, '.', ''), ['debit', 'credit', 'balance']);

        return implode('|', [$line['date'], ...$money,
            $money[2] === '0.00' ? preg_replace('/\s+/', '', strtolower((string) $line['description'])) : '']);
    }

    private function parseSpreadsheet(string $path): array
    {
        return $this->parseRaw($this->readRawSpreadsheet($path));
    }

    /**
     * Detect password-protected OOXML / OLE2-encrypted spreadsheets. These
     * begin with the OLE2 magic and store streams named "EncryptedPackage"
     * and "DataSpaces" in UTF-16LE inside the OLE directory. PhpSpreadsheet
     * cannot decrypt them, so we reject early with a clear message instead
     * of silently importing 0 rows.
     */
    private function isEncryptedOoxml(string $path): bool
    {
        $f = @fopen($path, 'rb');
        if (! $f) {
            return false;
        }
        try {
            $head = fread($f, 8);
            if ($head !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
                return false;
            }
            // Scan first 64 KB for OLE stream names (UTF-16LE) or inline XML
            // markers. EncryptedPackage normally lives in the OLE directory
            // within the first few KB.
            $chunk = fread($f, 65536);
            if (! is_string($chunk)) {
                return false;
            }

            $utf16 = static fn (string $s): string => mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');

            return str_contains($chunk, $utf16('EncryptedPackage'))
                || str_contains($chunk, $utf16('EncryptionInfo'))
                || str_contains($chunk, $utf16('DataSpaces'))
                || str_contains($chunk, 'EncryptedPackage')
                || str_contains($chunk, 'schemas.microsoft.com/office/2006/encryption');
        } finally {
            fclose($f);
        }
    }

    private function isEmptyRow(array $cells): bool
    {
        foreach ($cells as $c) {
            if ($c !== null && $c !== '' && $c !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Parse a date value (string or Excel serial already converted upstream).
     * Returns Y-m-d on success or null on failure.
     */
    private function parseDate($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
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
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        $s = trim((string) $value);
        $negative = false;
        if (preg_match('/^\((.*)\)$/', $s, $m)) {
            $negative = true;
            $s = $m[1];
        }
        $s = preg_replace('/[^0-9.\-]/', '', $s) ?? '';
        if ($s === '' || $s === '-' || $s === '.') {
            return 0.0;
        }
        $n = (float) $s;

        return $negative ? -$n : $n;
    }
}
