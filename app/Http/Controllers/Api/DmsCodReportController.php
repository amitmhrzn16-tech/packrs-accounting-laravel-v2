<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DmsCodReportVendor;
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
            'search' => ['nullable', 'string', 'max:100'],
            'zero_cod' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'between:1,500'],
        ]);

        $query = $this->scoped($companyId, $validated);

        // Totals over the whole filtered set, summed in the database. Aliases
        // avoid reserved words; see the note in git history about `lines`.
        $totalsQuery = (clone $query)->selectRaw('COUNT(*) as vendor_count');
        foreach (array_merge(DmsCodReportVendor::countColumns(), DmsCodReportVendor::amountColumns()) as $column) {
            $totalsQuery->selectRaw("SUM({$column}) as sum_{$column}");
        }
        $sums = $totalsQuery->first();

        $totals = ['vendors' => (int) ($sums->vendor_count ?? 0)];
        foreach (DmsCodReportVendor::countColumns() as $column) {
            $totals[$column] = (int) ($sums->{"sum_{$column}"} ?? 0);
        }
        foreach (DmsCodReportVendor::amountColumns() as $column) {
            $totals[$column] = round((float) ($sums->{"sum_{$column}"} ?? 0), 2);
        }

        $rows = $query
            ->orderByDesc('total_actual_payment_to_be_collected')
            ->orderBy('vendor_name')
            ->paginate($validated['per_page'] ?? 300);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        // The ranges already pulled, so an empty range can say which dates do
        // have a report rather than reading as "nothing was ever fetched".
        $ranges = DmsCodReportVendor::where('company_id', $companyId)
            ->selectRaw('from_date, to_date, COUNT(*) as vendor_count, MAX(fetched_at) as fetched_at')
            ->groupBy('from_date', 'to_date')
            ->orderByDesc('fetched_at')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'from' => substr((string) $r->from_date, 0, 10),
                'to' => substr((string) $r->to_date, 0, 10),
                'vendors' => (int) $r->vendor_count,
                'fetched_at' => $r->fetched_at,
            ])
            ->values();

        return response()->json([
            'data' => $rows->items(),
            'current_page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
            'per_page' => $rows->perPage(),
            'total' => $rows->total(),
            'totals' => $totals,
            // Counted whichever way the list is filtered, for the button that filters it.
            'zero_cod' => $this->scoped($companyId, ['zero_cod' => true] + $validated)->count(),
            'held' => DmsCodReportVendor::where('company_id', $companyId)->count(),
            'ranges' => $ranges,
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
            'search' => ['nullable', 'string', 'max:100'],
            'zero_cod' => ['nullable', 'boolean'],
        ]);

        $rows = $this->scoped($companyId, $validated)
            ->orderByDesc('total_actual_payment_to_be_collected')
            ->orderBy('vendor_name')
            ->get();

        $headings = ['Vendor', 'From', 'To', 'Last Package Created', 'Total Packages', 'Cancelled',
            'Ongoing', 'Left for Invoice', 'Invoiced Packages', 'Released COD', 'Ongoing COD',
            'Ready to be Billed', 'Invoiced Amount', 'Delivery Charges Earned',
            'Pending Delivery Charges', 'Actual Payment to be Collected'];

        return $this->spreadsheet(
            'dms-cod-report.xlsx',
            $headings,
            $rows->map(fn (DmsCodReportVendor $r) => array_merge(
                [
                    $r->vendor_name,
                    optional($r->from_date)->toDateString(),
                    optional($r->to_date)->toDateString(),
                    optional($r->last_package_created_date)->toDateString(),
                ],
                array_map(fn ($c) => $r->{$c}, DmsCodReportVendor::countColumns()),
                array_map(fn ($c) => $r->{$c}, DmsCodReportVendor::amountColumns()),
            ))->all(),
            range(9, 15),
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
        return DmsCodReportVendor::where('company_id', $companyId)
            ->when(! empty($filters['from']), fn ($q) => $q->whereDateOn('from_date', $filters['from']))
            ->when(! empty($filters['to']), fn ($q) => $q->whereDateOn('to_date', $filters['to']))
            ->when(! empty($filters['zero_cod']), fn ($q) => $q->zeroCodToBill())
            ->when(
                ! empty($filters['vendor']) || ! empty($filters['search']),
                fn ($q) => $q->where('vendor_name', 'like', '%'.($filters['vendor'] ?? $filters['search']).'%'),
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
