<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\NcmCodTransfer;
use App\Models\NcmConfig;
use App\Services\Ncm\NcmTransferBooks;
use Carbon\CarbonImmutable;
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
    public function __construct(private readonly NcmTransferBooks $books) {}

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
            // Where each one stands in the books. Asked for by the NCM page.
            'with_books' => ['nullable', 'boolean'],
        ]);

        $query = $this->scoped($companyId, $validated);

        // Totals over the whole filtered set, not the page: a settlements
        // screen is read to answer "how much did NCM pay us in this period",
        // and a total covering only the visible twenty answers a different
        // question while looking like it answered that one.
        $totals = (clone $query)
            ->selectRaw('COUNT(*) as transfers, COALESCE(SUM(amount), 0) as amount, COALESCE(SUM(orders_count), 0) as orders')
            ->first();

        $page = $query->orderByDesc('transfer_date')
            ->orderByDesc('cod_id')
            ->paginate($validated['per_page'] ?? 25);

        $rows = $page->toArray();

        if (($validated['with_books'] ?? false)
            && $page->isNotEmpty()
            && $request->user()->hasFeatureAccess($companyId, 'expenses', 'view')) {
            $dates = $page->getCollection()->map(fn (NcmCodTransfer $t) => $t->transfer_date->toDateString());
            $states = $this->books->state($companyId, $dates->min(), $dates->max());

            foreach ($rows['data'] as &$row) {
                $row['books'] = $this->presentState($states[$row['id']] ?? null);
            }
            unset($row);
        }

        return response()->json(
            $rows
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

    /** NCM's figures beside the books, month by month. */
    public function books(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $range = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $config = NcmConfig::where('company_id', $companyId)->first();

        return response()->json($this->books->compare($companyId, $range['from'], $range['to']) + [
            'period' => $range,
            'automatic' => [
                'on' => (bool) $config?->enter_transfers,
                'from' => $config?->enter_from?->toDateString(),
            ],
            'pull' => [
                // Still set means the scheduler has not picked it up, or is on it.
                'waiting' => $config?->transfers_requested_from !== null,
                'requested_at' => $config?->transfers_requested_at,
                'finished_at' => $config?->transfers_pulled_at,
                'error' => $config?->cod_last_error,
            ],
        ]);
    }

    /**
     * Ask for every transfer in a range, with the statement behind each.
     *
     * Noted on the config for the scheduler to pick up within the minute. A
     * month is dozens of statements, and a web request that long is cut off
     * half way with nothing to show for it.
     */
    public function pull(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $range = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $config = NcmConfig::where('company_id', $companyId)->first();

        if (! $config || ! $config->portal_email || ! filled($config->getRawOriginal('portal_password'))) {
            return response()->json([
                'message' => 'Save the NCM portal email and password first. The transfers are only on the portal.',
            ], 422);
        }

        if (! config('services.ncm.live_sync')) {
            return response()->json([
                'message' => 'Reading from NCM is switched off on the server (NCM_LIVE_SYNC_ENABLED). Nothing was asked for.',
            ], 422);
        }

        if (CarbonImmutable::parse($range['from'])->diffInDays(CarbonImmutable::parse($range['to'])) > 186) {
            return response()->json(['message' => 'Pick six months or less at a time.'], 422);
        }

        $config->forceFill([
            'transfers_requested_from' => $range['from'],
            'transfers_requested_to' => $range['to'],
            'transfers_requested_at' => now(),
        ])->save();

        return response()->json([
            'queued' => true,
            'message' => 'Asked NCM for these dates. A month takes about two minutes.',
        ], 202);
    }

    /**
     * Enter transfers in the books, as pending entries.
     *
     * A range enters what is ready and leaves the doubtful ones. Naming
     * transfers with `anyway` enters those too: that is a person who has read
     * the note and decided.
     */
    public function enter(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'ids' => ['nullable', 'array', 'min:1', 'max:200'],
            'ids.*' => ['string'],
            'anyway' => ['nullable', 'boolean'],
        ]);

        $anyway = (bool) ($validated['anyway'] ?? false);

        if ($anyway && empty($validated['ids'])) {
            return response()->json(['message' => 'Name the transfers to enter anyway, one by one.'], 422);
        }

        $config = NcmConfig::where('company_id', $companyId)->first();
        if (! $config) {
            return response()->json(['message' => 'NCM is not configured for this company.'], 422);
        }

        try {
            $done = $this->books->enter(
                $config, $validated['from'], $validated['to'], $request->user()->id,
                $validated['ids'] ?? null, $anyway,
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($done);
    }

    /** Switch the automatic entry of new transfers on or off. */
    public function automatic(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'on' => ['required', 'boolean'],
            'from' => ['required_if:on,true', 'nullable', 'date_format:Y-m-d'],
        ]);

        $config = NcmConfig::where('company_id', $companyId)->first();
        if (! $config) {
            return response()->json(['message' => 'NCM is not configured for this company.'], 422);
        }

        if ($validated['on']) {
            $missing = $this->books->setup($companyId)['missing'];
            if ($missing !== null) {
                return response()->json(['message' => $missing], 422);
            }
        }

        $config->forceFill([
            'enter_transfers' => $validated['on'],
            'enter_from' => $validated['from'] ?? $config->enter_from,
            'enter_set_by' => $request->user()->id,
        ])->save();

        return response()->json([
            'on' => (bool) $config->enter_transfers,
            'from' => $config->enter_from?->toDateString(),
        ]);
    }

    /** Typed by hand as well: drop the automatic entry and keep the typed one. */
    public function keepTyped(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $transfer = NcmCodTransfer::where('company_id', $companyId)->findOrFail($id);
        $removed = $this->books->keepTyped($transfer, 'Typed by hand as well; the typed entry was kept.');

        if ($removed === 0) {
            return response()->json([
                'message' => 'Nothing to remove: the automatic entry is approved already, or there is no typed one beside it.',
            ], 422);
        }

        return response()->json(['removed' => $removed]);
    }

    /** @param  array<string, mixed>|null  $state */
    private function presentState(?array $state): ?array
    {
        if ($state === null) {
            return null;
        }

        return [
            'status' => $state['status'],
            'note' => $state['note'],
            'can_force' => $state['can_force'],
            'can_keep_typed' => $state['can_keep_typed'],
            'parts' => array_map(fn ($p) => [
                'name' => $p['name'],
                'amount' => $p['amount'],
                'by' => $p['by'],
                'entry_status' => $p['entry_status'],
                'entry_amount' => $p['entry_amount'],
            ], array_values($state['parts'])),
        ];
    }

    /** @param array<string, mixed> $filters */
    private function scoped(string $companyId, array $filters)
    {
        return NcmCodTransfer::where('company_id', $companyId)
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDateFrom('transfer_date', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDateUpTo('transfer_date', $v))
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
