<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Attachments library — every file uploaded across the company's modules in one
 * place. Identical images (same SHA-256) are collapsed into a single entry that
 * lists all the records they're linked to and the total amount across them.
 */
class AttachmentLibraryController extends Controller
{
    /**
     * entity_type (as stored on the attachment) → how to resolve its record:
     * a human module label, the backing table, and which columns hold the
     * money amount and the date. `amount`/`date` may be null for non-financial
     * modules (staff, vendors, leave). The entity_type string is NOT always the
     * table name (e.g. daily_cash → daily_cash_payments).
     */
    private const ENTITY_MAP = [
        'transactions' => ['label' => 'Transaction', 'table' => 'transactions', 'amount' => 'amount', 'date' => 'date'],
        'daily_cash' => ['label' => 'Daily cash', 'table' => 'daily_cash_payments', 'amount' => 'amount', 'date' => 'date'],
        'cod_cashouts' => ['label' => 'COD cashout', 'table' => 'cod_cashouts', 'amount' => 'total_cod_payment', 'date' => 'date'],
        'salary_payments' => ['label' => 'Salary', 'table' => 'salary_payments', 'amount' => 'net_amount', 'date' => 'paid_date'],
        'advance_payments' => ['label' => 'Advance', 'table' => 'advance_payments', 'amount' => 'amount', 'date' => 'date'],
        'creditor_entries' => ['label' => 'Creditor', 'table' => 'creditor_entries', 'amount' => 'total_cod_amount', 'date' => 'date'],
        'scheduled_payments' => ['label' => 'Scheduled payment', 'table' => 'scheduled_payments', 'amount' => 'amount', 'date' => 'next_run_date'],
        'daily_collections' => ['label' => 'Daily collection', 'table' => 'daily_collections', 'amount' => null, 'date' => 'date'],
        'liability_entries' => ['label' => 'Loan / payable', 'table' => 'liability_entries', 'amount' => 'amount', 'date' => 'date'],
        'bills' => ['label' => 'Bill', 'table' => 'bills', 'amount' => 'total', 'date' => 'created_at'],
        'staff' => ['label' => 'Staff', 'table' => 'staff', 'amount' => null, 'date' => null],
        'vendors' => ['label' => 'Vendor', 'table' => 'vendors', 'amount' => null, 'date' => null],
        'leave_requests' => ['label' => 'Leave request', 'table' => 'leave_requests', 'amount' => null, 'date' => null],
    ];

    public function index(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user() || ! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);

        $attachments = Attachment::where('company_id', $companyId)
            ->when(! empty($validated['start_date']), fn ($q) => $q->whereDate('created_at', '>=', $validated['start_date']))
            ->when(! empty($validated['end_date']), fn ($q) => $q->whereDate('created_at', '<=', $validated['end_date']))
            ->orderByDesc('created_at')
            ->get();

        // Resolve each linked record's amount + date, batched per entity_type so
        // we hit each table once.
        $meta = $this->resolveEntityMeta($attachments);

        // Collapse by content hash (a file with no hash stands alone).
        $groups = [];
        foreach ($attachments as $a) {
            $key = $a->content_hash ?: 'id:' . $a->id;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'representative' => $a,
                    'links' => [],
                    'seen' => [],   // (entity_type|entity_id) already counted
                ];
            }

            $linkKey = ($a->entity_type ?? '') . '|' . ($a->entity_id ?? $a->id);
            if (isset($groups[$key]['seen'][$linkKey])) {
                continue; // same file already linked to this exact record
            }
            $groups[$key]['seen'][$linkKey] = true;

            $map = self::ENTITY_MAP[$a->entity_type] ?? null;
            $info = $meta[$a->entity_type][$a->entity_id] ?? null;
            $groups[$key]['links'][] = [
                'entity_type' => $a->entity_type,
                'module' => $map['label'] ?? $this->humanise($a->entity_type),
                'entity_id' => $a->entity_id,
                'amount' => $info['amount'] ?? null,
                'date' => $info['date'] ?? null,
            ];
        }

        $data = [];
        $grandAmount = 0.0;
        $totalFiles = 0;
        foreach ($groups as $g) {
            $rep = $g['representative'];
            $total = 0.0;
            $hasAmount = false;
            foreach ($g['links'] as $l) {
                if ($l['amount'] !== null) {
                    $total += (float) $l['amount'];
                    $hasAmount = true;
                }
            }
            $type = (string) $rep->file_type;
            $data[] = [
                'attachment_id' => $rep->id,
                'url' => $rep->resolveDownloadUrl(),
                'file_name' => $rep->file_name,
                'file_type' => $rep->file_type,
                'file_size' => (int) $rep->file_size,
                'is_image' => str_starts_with($type, 'image/'),
                'links' => $g['links'],
                'link_count' => count($g['links']),
                'total_amount' => $hasAmount ? round($total, 2) : null,
                'uploaded_at' => optional($rep->created_at)->toIso8601String(),
            ];
            $grandAmount += $total;
            $totalFiles += count($g['links']);
        }

        return response()->json([
            'data' => $data,
            'totals' => [
                'unique_files' => count($data),
                'linked_entries' => $totalFiles,
                'total_amount' => round($grandAmount, 2),
            ],
        ]);
    }

    /**
     * Batch-resolve [entity_type][entity_id] => ['amount' => , 'date' => ] for
     * every attachment, one query per entity_type present.
     */
    private function resolveEntityMeta($attachments): array
    {
        $idsByType = [];
        foreach ($attachments as $a) {
            if ($a->entity_type && $a->entity_id) {
                $idsByType[$a->entity_type][$a->entity_id] = true;
            }
        }

        $out = [];
        foreach ($idsByType as $type => $ids) {
            $map = self::ENTITY_MAP[$type] ?? null;
            if (! $map || ! Schema::hasTable($map['table'])) {
                continue;
            }
            $cols = ['id'];
            if ($map['amount'] && Schema::hasColumn($map['table'], $map['amount'])) {
                $cols[] = $map['amount'] . ' as amount';
            }
            if ($map['date'] && Schema::hasColumn($map['table'], $map['date'])) {
                $cols[] = $map['date'] . ' as date';
            }

            $rows = DB::table($map['table'])
                ->whereIn('id', array_keys($ids))
                ->get($cols);

            foreach ($rows as $row) {
                $out[$type][$row->id] = [
                    'amount' => property_exists($row, 'amount') ? $row->amount : null,
                    'date' => property_exists($row, 'date') ? ($row->date ? substr((string) $row->date, 0, 10) : null) : null,
                ];
            }
        }

        return $out;
    }

    private function humanise(?string $type): string
    {
        if (! $type) {
            return 'Unlinked';
        }

        return ucfirst(str_replace('_', ' ', $type));
    }
}
