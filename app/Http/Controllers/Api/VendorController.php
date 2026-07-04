<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Services\SpreadsheetImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VendorController extends Controller
{
    /**
     * List vendors with filters.
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'vendor_type' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = Vendor::where('company_id', $companyId)
            ->with(['createdByUser', 'activeSchedule']);

        if (!empty($validated['vendor_type'])) {
            $query->where('vendor_type', $validated['vendor_type']);
        }

        if (isset($validated['is_active'])) {
            $query->where('is_active', $validated['is_active']);
        }

        if (!empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('contact_person', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $perPage = $validated['per_page'] ?? 20;
        $vendors = $query->orderBy('name', 'asc')
            ->paginate($perPage);

        return response()->json($vendors);
    }

    /**
     * Create a new vendor.
     */
    public function store(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate(self::vendorRules(true));

        $validated = self::normalizePaymentDays($validated);
        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;

        $vendor = Vendor::create($validated);
        $vendor->load('createdByUser');

        return response()->json($vendor, 201);
    }

    /**
     * Build validation rules shared by store() and update(). When $required is
     * true, core fields are required; otherwise everything uses `sometimes`.
     */
    private static function vendorRules(bool $required): array
    {
        $core = $required ? 'required' : 'sometimes|required';
        $opt = $required ? 'nullable' : 'sometimes|nullable';
        return [
            'name' => "{$core}|string|max:255",
            'contact_person' => "{$opt}|string|max:255",
            'phone' => "{$opt}|string|max:20",
            'email' => "{$opt}|email|max:255",
            'address' => "{$opt}|string|max:500",
            'pan_vat' => "{$opt}|string|max:100",
            'vendor_type' => "{$opt}|string|max:100",
            'notes' => "{$opt}|string|max:1000",
            'is_active' => ($required ? 'required' : 'sometimes|required') . '|boolean',
            'payment_days' => "{$opt}|array|max:7",
            'payment_days.*' => 'in:Sunday,Monday,Tuesday,Wednesday,Thursday,Friday,Saturday',
            'bank_name' => "{$opt}|string|max:100",
            'bank_account_name' => "{$opt}|string|max:100",
            'bank_account_number' => "{$opt}|string|max:50",
            'bank_branch' => "{$opt}|string|max:100",
            'khalti_name' => "{$opt}|string|max:100",
            'khalti_number' => "{$opt}|string|max:50",
            'citizenship_number' => "{$opt}|string|max:100",
            'citizenship_issued_place' => "{$opt}|string|max:255",
            'citizenship_issued_date' => "{$opt}|date_format:Y-m-d",
        ];
    }

    /**
     * Normalize the incoming payment_days array into a deduped, Sunday-first
     * CSV string ready for the `payment_days` column.
     */
    private static function normalizePaymentDays(array $validated): array
    {
        if (! array_key_exists('payment_days', $validated)) {
            return $validated;
        }
        $in = $validated['payment_days'];
        if (!is_array($in)) {
            $validated['payment_days'] = null;
            return $validated;
        }
        $order = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $days = array_values(array_intersect($order, array_unique($in)));
        $validated['payment_days'] = $days ? implode(',', $days) : null;
        return $validated;
    }

    /**
     * Get a specific vendor.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = Vendor::where('company_id', $companyId)
            ->with('createdByUser')
            ->findOrFail($id);

        return response()->json($vendor);
    }

    /**
     * Update a vendor.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = Vendor::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate(self::vendorRules(false));
        $validated = self::normalizePaymentDays($validated);

        $vendor->update($validated);
        $vendor->load('createdByUser');

        return response()->json($vendor);
    }

    /**
     * Delete a vendor.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = Vendor::where('company_id', $companyId)
            ->findOrFail($id);

        $vendor->deletionReason = $request->input('reason');
        $vendor->delete();

        return response()->json(['message' => 'Vendor deleted successfully']);
    }

    /**
     * Settlement statement for one vendor — every COD cashout line in the
     * range (matched by vendor name, since cashouts store names rather
     * than FKs), with charge totals and the bills/payables position.
     */
    public function statement(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);
        $start = $validated['start_date'] ?? null;
        $end = $validated['end_date'] ?? null;

        $vendor = Vendor::where('company_id', $companyId)->findOrFail($id);

        $lines = \App\Models\CodCashout::where('company_id', $companyId)
            ->where('vendor_name', $vendor->name)
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->when($start, fn ($q) => $q->whereDate('date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('date', '<=', $end))
            ->with('staff:id,name')
            ->orderBy('date')
            ->orderBy('created_at')
            ->get()
            ->map(function ($c) {
                $charges = (float) ($c->commission ?? 0)
                    + (float) ($c->inside_valley_charges ?? 0)
                    + (float) ($c->outside_valley_charges ?? 0)
                    + (float) ($c->banking_charges ?? 0)
                    + (float) ($c->cancellation_charges ?? 0)
                    + (float) ($c->additional_charges ?? 0);
                return [
                    'id' => $c->id,
                    'date' => $c->date?->format('Y-m-d'),
                    'reference_no' => $c->reference_no,
                    'staff_name' => $c->staff?->name,
                    'total_cod_payment' => (float) $c->total_cod_payment,
                    'commission' => (float) ($c->commission ?? 0),
                    'inside_valley_charges' => (float) ($c->inside_valley_charges ?? 0),
                    'outside_valley_charges' => (float) ($c->outside_valley_charges ?? 0),
                    'banking_charges' => (float) ($c->banking_charges ?? 0),
                    'cancellation_charges' => (float) ($c->cancellation_charges ?? 0),
                    'additional_charges' => (float) ($c->additional_charges ?? 0),
                    'total_charges' => round($charges, 2),
                    'net_cashout' => (float) $c->cashout_amount,
                    'payment_method' => $c->payment_method,
                    'status' => $c->status,
                ];
            });

        // Payables context: open bills for this vendor (when AP is in use).
        $billsSummary = \App\Models\Bill::where('company_id', $companyId)
            ->where('vendor_id', $vendor->id)
            ->when($start, fn ($q) => $q->whereDate('bill_date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('bill_date', '<=', $end))
            ->selectRaw('COUNT(*) as bills, COALESCE(SUM(total), 0) as billed,
                COALESCE(SUM(paid_total), 0) as paid, COALESCE(SUM(balance), 0) as balance')
            ->first();

        return response()->json([
            'vendor' => [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'contact_person' => $vendor->contact_person,
                'phone' => $vendor->phone,
                'pan_vat' => $vendor->pan_vat,
            ],
            'period' => ['start' => $start, 'end' => $end],
            'lines' => $lines,
            'totals' => [
                'entries' => $lines->count(),
                'total_cod_payment' => round((float) $lines->sum('total_cod_payment'), 2),
                'total_charges' => round((float) $lines->sum('total_charges'), 2),
                'net_cashout' => round((float) $lines->sum('net_cashout'), 2),
                'completed_cashout' => round((float) $lines->where('status', 'completed')->sum('net_cashout'), 2),
                'pending_cashout' => round((float) $lines->where('status', 'pending')->sum('net_cashout'), 2),
            ],
            'bills_summary' => [
                'bills' => (int) ($billsSummary->bills ?? 0),
                'billed' => (float) ($billsSummary->billed ?? 0),
                'paid' => (float) ($billsSummary->paid ?? 0),
                'balance' => (float) ($billsSummary->balance ?? 0),
            ],
        ]);
    }

    /**
     * Find vendor groups that share the same (name, phone) within this
     * company and delete all but the oldest in each group. Reports how many
     * duplicate rows were removed. Used by the "Remove duplicates" button on
     * the vendors page to clean up legacy data created before import dedup
     * was added.
     */
    public function removeDuplicates(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendors = Vendor::where('company_id', $companyId)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get(['id', 'name', 'phone']);

        $seen = [];
        $duplicateIds = [];
        foreach ($vendors as $v) {
            $key = strtolower(trim((string) $v->name)) . '|' . strtolower(trim((string) $v->phone));
            if (isset($seen[$key])) {
                $duplicateIds[] = $v->id;
            } else {
                $seen[$key] = true;
            }
        }

        $removed = 0;
        if (!empty($duplicateIds)) {
            $removed = Vendor::where('company_id', $companyId)
                ->whereIn('id', $duplicateIds)
                ->delete();
        }

        return response()->json([
            'message' => "Removed {$removed} duplicate vendors.",
            'removed' => $removed,
        ]);
    }

    /**
     * Download a CSV template for bulk import.
     */
    public function importTemplate(Request $request, $companyId): StreamedResponse
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            abort(403, 'Unauthorized');
        }

        $headers = ['name', 'vendor_type', 'contact_person', 'phone', 'email', 'address', 'pan_vat', 'notes'];
        $example = ['ACME Supplies Pvt Ltd', 'vendor', 'John Doe', '9801234567', 'accounts@acme.example', 'Kathmandu', '601234567', 'Preferred supplier'];

        return response()->streamDownload(function () use ($headers, $example) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            fputcsv($out, $example);
            fclose($out);
        }, 'vendors_import_template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Bulk-import vendors from an uploaded xlsx/xls/csv file.
     * Expected headers (case-insensitive, underscores/spaces ok): name, vendor_type,
     * contact_person, phone, email, address, pan_vat, notes.
     */
    public function import(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:5120',
        ]);

        try {
            $parsed = SpreadsheetImporter::parse($request->file('file'));
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Failed to read spreadsheet: ' . $e->getMessage()], 422);
        }

        if (empty($parsed['rows'])) {
            return response()->json(['message' => 'Spreadsheet is empty or missing a header row.'], 422);
        }

        if (!in_array('name', $parsed['headers'], true)) {
            return response()->json([
                'message' => 'Missing required "name" column. Headers found: ' . implode(', ', $parsed['headers']),
            ], 422);
        }

        $created = 0;
        $skipped = 0;
        $duplicates = 0;
        $errors = [];

        // Dedup keys: lowercased "name|phone" of existing vendors in this company.
        // Re-importing the same file (or a file containing rows that already exist)
        // is the single biggest source of duplicate clutter in production.
        $existingKeys = Vendor::where('company_id', $companyId)
            ->get(['name', 'phone'])
            ->map(fn ($v) => strtolower(trim((string) $v->name)) . '|' . strtolower(trim((string) $v->phone)))
            ->flip();
        $seenInThisFile = [];

        foreach ($parsed['rows'] as $idx => $row) {
            $lineNo = $idx + 2;
            $payload = [
                'name' => (string) ($row['name'] ?? ''),
                'vendor_type' => (string) ($row['vendor_type'] ?? 'vendor'),
                'contact_person' => $row['contact_person'] ?? null,
                'phone' => (string) ($row['phone'] ?? ''),
                'email' => $row['email'] ?? null,
                'address' => $row['address'] ?? null,
                'pan_vat' => $row['pan_vat'] ?? null,
                'notes' => $row['notes'] ?? null,
            ];

            $validator = Validator::make($payload, [
                'name' => 'required|string|max:255',
                'vendor_type' => 'nullable|string|max:100',
                'contact_person' => 'nullable|string|max:255',
                'phone' => 'nullable|string|max:50',
                'email' => 'nullable|email|max:255',
                'address' => 'nullable|string|max:500',
                'pan_vat' => 'nullable|string|max:50',
                'notes' => 'nullable|string|max:1000',
            ]);

            if ($validator->fails()) {
                $errors[] = "Row {$lineNo}: " . $validator->errors()->first();
                $skipped++;
                continue;
            }

            $key = strtolower(trim($payload['name'])) . '|' . strtolower(trim($payload['phone']));
            if ($existingKeys->has($key) || isset($seenInThisFile[$key])) {
                $duplicates++;
                continue;
            }
            $seenInThisFile[$key] = true;

            Vendor::create(array_merge($payload, [
                'company_id' => $companyId,
                'is_active' => true,
                'created_by' => $request->user()->id,
            ]));
            $created++;
        }

        return response()->json([
            'message' => "Imported {$created} vendors, skipped {$duplicates} duplicates (" . count($errors) . ' errors).',
            'created' => $created,
            'skipped' => $skipped,
            'duplicates' => $duplicates,
            'errors' => array_slice($errors, 0, 50),
        ]);
    }
}
