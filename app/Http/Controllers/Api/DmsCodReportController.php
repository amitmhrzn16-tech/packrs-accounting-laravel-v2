<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DmsCodReportRow;
use App\Models\DmsSyncConfig;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\DmsCodReportService;
use App\Services\Dms\DmsVendorClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The DMS panel's COD report.
 *
 * Fetched and stored rather than read live, because the panel is scraped: a
 * screen that fetched on every view would be slow and would hammer somebody
 * else's admin panel. The stored rows are what this serves.
 */
class DmsCodReportController extends Controller
{
    public function index(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'vendor' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $query = $this->scoped($companyId, $validated);

        /*
         | Totals over the whole filtered set rather than the visible page.
         |
         | The question a COD report answers is how much is owed across a
         | period; a total that silently meant "of the hundred rows on screen"
         | would be wrong in the way nobody checks.
         |
         | Summed in the database, not by loading every row, which is the
         | mistake the other money screens made.
         */
        /*
         | line_count, not `lines`.
         |
         | LINES is a reserved word in MySQL and MariaDB — it belongs to LOAD
         | DATA — so `COUNT(*) as lines` is a syntax error on the real database.
         | SQLite does not reserve it, so the whole test suite passed and
         | production answered 1064 on the first page load. Aliases are now
         | named rather than quoted: a backtick would work and would leave the
         | next person to find this out the same way.
         */
        $totals = (clone $query)
            ->selectRaw('COUNT(*) as line_count')
            ->selectRaw('SUM(cod_amount) as cod_total')
            ->selectRaw('SUM(charge) as charge_total')
            ->selectRaw('SUM(net_amount) as net_total')
            ->first();

        $rows = $query
            ->orderByDesc('date')
            ->orderBy('package_no')
            ->paginate($validated['per_page'] ?? 100);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        return response()->json([
            'data' => $rows->items(),
            'current_page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
            'per_page' => $rows->perPage(),
            'total' => $rows->total(),
            // The response keys are unchanged; only the SQL aliases moved.
            'totals' => [
                'lines' => (int) ($totals->line_count ?? 0),
                'cod_amount' => round((float) ($totals->cod_total ?? 0), 2),
                'charge' => round((float) ($totals->charge_total ?? 0), 2),
                'net_amount' => round((float) ($totals->net_total ?? 0), 2),
            ],
            // How many are held at all, so an empty range can say "nothing in
            // these dates, but N are stored" rather than "nothing was fetched".
            // Two different facts with two different next steps; printing the
            // first when the second is true is how a working fetch reads as a
            // broken one.
            'held' => DmsCodReportRow::where('company_id', $companyId)->count(),
            'last_error' => $config->cod_report_last_error ?? null,
            'last_attempted_at' => optional($config)->cod_report_last_attempted_at,
        ]);
    }

    /** Pull a range from the panel and store it. */
    public function refresh(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'vendor' => ['nullable', 'string', 'max:100'],
        ]);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json([
                'message' => 'No DMS connection is configured for this company.',
            ], 422);
        }

        try {
            // service() itself can refuse — a connection whose driver cannot
            // read panel reports — and it was being called outside this block,
            // so that refusal arrived as a 500 instead of as the reason it is.
            $result = $this->service($config)->refresh(
                $config,
                $validated['from'],
                $validated['to'],
                $validated['vendor'] ?? null,
            );
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'error' => class_basename($e).': '.$e->getMessage(),
                'message' => $e->getMessage(),
            ], 422);
        }

        // Not an error status: a failed fetch is a reported outcome, and the
        // screen needs the reason more than it needs a 500.
        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    /**
     * What the report's header row says, without storing anything.
     *
     * The column mapping was written without ever seeing this page. This is how
     * it gets corrected against the real thing instead of guessed at twice.
     */
    public function probe(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'vendor' => ['nullable', 'string', 'max:100'],
        ]);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json(['message' => 'No DMS connection is configured.'], 422);
        }

        try {
            return response()->json($this->service($config)->probe(
                $config,
                $validated['from'],
                $validated['to'],
                $validated['vendor'] ?? null,
            ));
        } catch (\Throwable $e) {
            // Throwable: a probe that 500s tells somebody nothing, and the
            // whole point of it is to say what the panel served.
            return response()->json([
                'message' => class_basename($e).': '.$e->getMessage(),
            ], 422);
        }
    }

    /** The filtered report as a real .xlsx. */
    public function export(Request $request, string $companyId): StreamedResponse|JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'vendor' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $rows = $this->scoped($companyId, $validated)
            ->orderByDesc('date')
            ->orderBy('package_no')
            ->get();

        return $this->spreadsheet(
            'dms-cod-report.xlsx',
            ['Date', 'Package No', 'Vendor', 'Branch', 'Customer', 'Status', 'COD Amount', 'Charge', 'Net'],
            $rows->map(fn (DmsCodReportRow $r) => [
                optional($r->date)->toDateString(),
                // Text, not a number: a long package id is exactly what a
                // spreadsheet turns into scientific notation.
                (string) $r->package_no,
                $r->vendor_name,
                $r->branch,
                $r->customer,
                $r->status,
                $r->cod_amount === null ? null : (float) $r->cod_amount,
                $r->charge === null ? null : (float) $r->charge,
                $r->net_amount === null ? null : (float) $r->net_amount,
            ])->all(),
            [6, 7, 8],
        );
    }

    private function service(DmsSyncConfig $config): DmsCodReportService
    {
        $client = app(DmsClientFactory::class)->for($config);

        if (! $client instanceof DmsVendorClient) {
            throw new RuntimeException('This DMS connection cannot read panel reports.');
        }

        return new DmsCodReportService($client);
    }

    private function scoped(string $companyId, array $filters)
    {
        return DmsCodReportRow::where('company_id', $companyId)
            ->when(
                ! empty($filters['from']),
                fn ($q) => $q->whereDateFrom('date', $filters['from']),
            )
            ->when(
                ! empty($filters['to']),
                // Inclusive of the day named: see App\Support\SargableDateFilters.
                fn ($q) => $q->whereDateUpTo('date', $filters['to']),
            )
            ->when(
                ! empty($filters['vendor']),
                fn ($q) => $q->where(fn ($w) => $w
                    ->where('vendor_ref', $filters['vendor'])
                    ->orWhere('vendor_name', 'like', "%{$filters['vendor']}%")),
            )
            ->when(
                ! empty($filters['status']),
                fn ($q) => $q->where('status', $filters['status']),
            )
            ->when(
                ! empty($filters['search']),
                fn ($q) => $q->where(fn ($w) => $w
                    ->where('package_no', 'like', "%{$filters['search']}%")
                    ->orWhere('customer', 'like', "%{$filters['search']}%")),
            );
    }

    private function spreadsheet(string $filename, array $headings, array $rows, array $moneyColumns): StreamedResponse
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($headings, null, 'A1');
        if ($rows !== []) {
            $sheet->fromArray($rows, null, 'A2');
        }

        $lastColumn = chr(ord('A') + max(0, count($headings) - 1));
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
        foreach (range(0, count($headings) - 1) as $i) {
            $sheet->getColumnDimension(chr(ord('A') + $i))->setAutoSize(true);
        }
        foreach ($moneyColumns as $i) {
            $letter = chr(ord('A') + $i);
            $sheet->getStyle("{$letter}2:{$letter}".(count($rows) + 1))
                ->getNumberFormat()->setFormatCode('#,##0.00');
        }

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
