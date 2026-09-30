<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\NcmCodTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * NCM's COD settlements — the remittances it has actually paid — and the
 * statement of orders behind each one.
 *
 * These were being fetched and stored with nowhere to read them: no route, no
 * screen, and the per-order breakdown discarded on arrival. This serves them,
 * and serves the one thing a settlement is really for — checking that what
 * arrived matches what it was supposed to be for.
 */
class NcmCodTransferController extends Controller
{
    public function index(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $query = $this->scoped($companyId, $validated);

        // Totals over the whole filtered set, not the page: a settlements
        // screen is read to answer "how much did NCM pay us in this period",
        // and a total covering only the visible twenty answers a different
        // question while looking like it answered that one.
        $totals = (clone $query)
            ->selectRaw('COUNT(*) as transfers, COALESCE(SUM(amount), 0) as amount, COALESCE(SUM(orders_count), 0) as orders')
            ->first();

        return response()->json(
            $query->orderByDesc('transfer_date')
                ->orderByDesc('cod_id')
                ->paginate($validated['per_page'] ?? 25)
                ->toArray()
            + ['totals' => [
                'transfers' => (int) ($totals->transfers ?? 0),
                'amount' => round((float) ($totals->amount ?? 0), 2),
                'orders' => (int) ($totals->orders ?? 0),
            ]]
        );
    }

    /** One settlement with its statement — the invoice. */
    public function show(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $transfer = NcmCodTransfer::where('company_id', $companyId)
            ->with(['lines' => fn ($q) => $q->orderBy('ncm_order_id')])
            ->findOrFail($id);

        return response()->json([
            'data' => $transfer,
            'company_name' => Company::find($companyId)?->name,
            // What the lines come to, beside what NCM said the batch was worth.
            // Kept as two figures rather than one: when a statement does not
            // add up to its own total, that is the finding, and averaging it
            // away would hide the only thing worth looking at.
            'line_totals' => [
                'cod' => round((float) $transfer->lines->sum('cod'), 2),
                'charge' => round((float) $transfer->lines->sum('charge'), 2),
                'net' => round((float) $transfer->lines->sum('net'), 2),
                'count' => $transfer->lines->count(),
            ],
        ]);
    }

    /**
     * The settlements as a spreadsheet — the list, or one statement in full.
     *
     * Written as a real .xlsx rather than a CSV because these are money
     * columns: a CSV hands Excel a text file to guess at, and a long NCM order
     * id is exactly the kind of thing it guesses into scientific notation.
     */
    public function export(Request $request, string $companyId): StreamedResponse|JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'],
            'transfer' => ['nullable', 'string'],
        ]);

        if (! empty($validated['transfer'])) {
            $transfer = NcmCodTransfer::where('company_id', $companyId)
                ->with(['lines' => fn ($q) => $q->orderBy('ncm_order_id')])
                ->findOrFail($validated['transfer']);

            return $this->spreadsheet(
                "NCM-{$transfer->cod_id}.xlsx",
                ['Order ID', 'Reference', 'Customer', 'COD', 'Charge', 'Net'],
                $transfer->lines->map(fn ($l) => [
                    $l->ncm_order_id,
                    $l->reference,
                    $l->customer_name,
                    (float) $l->cod,
                    (float) $l->charge,
                    (float) $l->net,
                ])->all(),
                [3, 4, 5],
            );
        }

        $rows = $this->scoped($companyId, $validated)
            ->orderByDesc('transfer_date')
            ->get()
            ->map(fn (NcmCodTransfer $t) => [
                $t->cod_id,
                $t->transfer_date?->toDateString(),
                (int) $t->orders_count,
                (float) $t->amount,
                $t->details_synced_at ? 'yes' : 'no',
            ])->all();

        return $this->spreadsheet(
            'NCM-cod-settlements.xlsx',
            ['COD ID', 'Transfer date', 'Orders', 'Amount', 'Statement pulled'],
            $rows,
            [3],
        );
    }

    /** @param array<string, mixed> $filters */
    private function scoped(string $companyId, array $filters)
    {
        return NcmCodTransfer::where('company_id', $companyId)
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('transfer_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('transfer_date', '<=', $v))
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where('cod_id', 'like', "%{$v}%"));
    }

    /**
     * @param  array<int, string>  $headings
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, int>  $moneyColumns  zero-based, formatted with two decimals
     */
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
