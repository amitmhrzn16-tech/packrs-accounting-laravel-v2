<?php

namespace App\Services\Banking;

use App\Models\BankAccount;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;

/**
 * Reads a bank statement file: CSV, Excel, or a CorporatePay PDF.
 *
 * The same for one uploaded on Bank Reconciliation and one dropped in Slack.
 */
class StatementFile
{
    public const TYPES = ['csv', 'xlsx', 'xls', 'pdf'];

    public const LOCKED = 'This file is password-protected. Open it in Excel/LibreOffice, enter the password, then File → Save As without password protection (or export as CSV) and upload the unencrypted copy.';

    public const NO_HEADER = 'Could not find a header row with at least a Date column plus one of Debit / Credit / Balance / Description in the first 50 rows. Check the file structure.';

    /**
     * @return array{account: ?string, about: array{holder: ?string, type: ?string, branch: ?string}, header_row: ?int, lines: list<array{date: string, description: ?string, debit: float, credit: float, balance: float}>, errors: list<array<string, mixed>>, sample_rows: list<array<int, mixed>>, top: string}
     *         account: the number a PDF prints. about: whose it is, as the PDF says. top: what a sheet says above its table
     */
    public function read(string $path, string $type): array
    {
        $account = null;
        $about = ['holder' => null, 'type' => null, 'branch' => null];
        $top = '';
        if (strtolower($type) === 'pdf') {
            $statement = app(CorporatePayStatement::class)->read($path);
            $account = $statement['account'];
            $about = $statement['about'];
            $parsed = [
                'rows' => array_map(fn (array $row, int $i) => $row + ['__row_number' => $i + 1], $statement['rows'], array_keys($statement['rows'])),
                'header_row' => 0, 'errors' => [], 'sample_rows' => [],
            ];
        } else {
            $raw = strtolower($type) === 'csv' ? $this->readRawCsv($path) : $this->readRawSpreadsheet($path);
            $parsed = $this->parseRaw($raw);
            $top = implode(' ', array_map(fn ($row) => implode(' ', array_filter($row, 'is_scalar')), array_slice($raw, 0, $parsed['header_row'] ?? 0)));
        }

        $lines = [];
        $errors = $parsed['errors'];
        foreach ($parsed['rows'] as $row) {
            $date = $this->parseDate($row['date'] ?? null);
            if (! $date) {
                $errors[] = ['row' => $row['__row_number'] ?? null, 'reason' => 'Missing or unparseable date'];

                continue;
            }
            $lines[] = [
                'date' => $date,
                'description' => $row['description'] ?? null,
                'debit' => $this->parseAmount($row['debit'] ?? null),
                'credit' => $this->parseAmount($row['credit'] ?? null),
                'balance' => $this->parseAmount($row['balance'] ?? null),
            ];
        }

        return ['account' => $account, 'about' => $about, 'header_row' => $parsed['header_row'], 'lines' => $lines, 'errors' => $errors,
            'sample_rows' => $parsed['sample_rows'], 'top' => $top];
    }

    /**
     * The PDF names its own account, so it can be told apart from a statement
     * of another one, which a spreadsheet cannot.
     */
    public function mustBeFor(BankAccount $account, ?string $number): void
    {
        $ours = preg_replace('/\D/', '', (string) $account->account_number);
        if (strlen((string) $number) >= 4 && strlen($ours) >= 4 && substr($number, -4) !== substr($ours, -4)) {
            throw new RuntimeException('it is for the account ending '.substr($number, -4)
                .', and the one you chose ends '.substr($ours, -4).'.');
        }
    }

    /**
     * Whether the lines prove themselves: what was there before the first,
     * plus everything in, less everything out, is what the last one leaves.
     *
     * A few lines of one day may be printed out of order, so any balance of the
     * first and the last day will do. Oldest or newest first are both fine.
     */
    public static function addsUp(array $lines): bool
    {
        $lines = array_values(array_filter($lines, fn ($l) => $l['debit'] > 0 || $l['credit'] > 0));
        if ($lines === []) {
            return false;
        }
        $paisa = fn (float $n) => (int) round($n * 100);
        $days = array_column($lines, 'date');
        [$first, $last] = [min($days), max($days)];
        $moved = array_sum(array_map(fn ($l) => $paisa($l['credit']) - $paisa($l['debit']), $lines));
        $closing = array_flip(array_map(fn ($l) => $paisa($l['balance']), array_filter($lines, fn ($l) => $l['date'] === $last)));
        foreach ($lines as $l) {
            if ($l['date'] === $first && isset($closing[$paisa($l['balance']) - $paisa($l['credit']) + $paisa($l['debit']) + $moved])) {
                return true;
            }
        }

        return false;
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

    /**
     * Detect password-protected OOXML / OLE2-encrypted spreadsheets. These
     * begin with the OLE2 magic and store streams named "EncryptedPackage"
     * and "DataSpaces" in UTF-16LE inside the OLE directory. PhpSpreadsheet
     * cannot decrypt them, so we reject early with a clear message instead
     * of silently importing 0 rows.
     */
    public function isLocked(string $path): bool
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
