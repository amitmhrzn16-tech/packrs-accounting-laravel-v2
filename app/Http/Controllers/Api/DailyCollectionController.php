<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class DailyCollectionController extends Controller
{
    /**
     * Rider — list active payment methods for the rider's company so the
     * submission form can render one input per configured method instead
     * of hardcoded cash/fonepay fields. Mirrors the admin endpoint at
     * /companies/{id}/payment-methods but auths via the staff guard.
     */
    public function riderPaymentMethods(): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $methods = PaymentMethod::where('company_id', $staff->company_id)
            ->where('is_active', true)
            ->orderBy('label')
            ->get(['id', 'key', 'label', 'is_active']);

        return response()->json(['data' => $methods]);
    }

    /**
     * Rider — list own collections with status.
     */
    public function riderIndex(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rows = DailyCollection::where('staff_id', $staff->id)
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($rows);
    }

    /**
     * Rider — submit a new daily collection (status defaults to pending).
     */
    public function riderStore(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'total_parcels' => ['nullable', 'integer', 'min:0'],
            'parcel_amount' => ['nullable', 'numeric', 'min:0'],
            'delivery_count' => ['nullable', 'integer', 'min:0'],
            'return_count' => ['nullable', 'integer', 'min:0'],
            'cash_in' => ['nullable', 'numeric', 'min:0'],
            'fonepay_in' => ['nullable', 'numeric', 'min:0'],
            'return_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'collection_lines' => ['nullable', 'array'],
            'collection_lines.*.payment_method' => ['required_with:collection_lines', 'string', 'max:100'],
            'collection_lines.*.amount' => ['required_with:collection_lines', 'numeric', 'min:0'],
        ]);

        $data = $this->normalizeLineTotals($data);

        $collection = DailyCollection::create(array_merge($data, [
            'company_id' => $staff->company_id,
            'staff_id' => $staff->id,
            'status' => 'pending',
        ]));

        return response()->json($collection, 201);
    }

    /**
     * Admin — list all collections for a company.
     */
    public function index(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', 'in:pending,approved,rejected'],
            'staff_id' => ['nullable', 'string'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = DailyCollection::with(['staff:id,name', 'reviewer:id,name'])
            ->where('company_id', $companyId);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['staff_id'])) {
            $query->where('staff_id', $validated['staff_id']);
        }
        if (! empty($validated['start_date'])) {
            $query->whereDate('date', '>=', $validated['start_date']);
        }
        if (! empty($validated['end_date'])) {
            $query->whereDate('date', '<=', $validated['end_date']);
        }

        $rows = $query->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json($rows);
    }

    /**
     * Admin — edit a collection (only while still pending).
     */
    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $collection = DailyCollection::where('company_id', $companyId)->findOrFail($id);
        if ($collection->status === 'approved') {
            return response()->json(['message' => 'Cannot edit an approved collection.'], 422);
        }

        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'total_parcels' => ['nullable', 'integer', 'min:0'],
            'parcel_amount' => ['nullable', 'numeric', 'min:0'],
            'delivery_count' => ['nullable', 'integer', 'min:0'],
            'return_count' => ['nullable', 'integer', 'min:0'],
            'cash_in' => ['nullable', 'numeric', 'min:0'],
            'fonepay_in' => ['nullable', 'numeric', 'min:0'],
            'return_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'review_comment' => ['nullable', 'string', 'max:2000'],
            'collection_lines' => ['nullable', 'array'],
            'collection_lines.*.payment_method' => ['required_with:collection_lines', 'string', 'max:100'],
            'collection_lines.*.amount' => ['required_with:collection_lines', 'numeric', 'min:0'],
        ]);

        $data = $this->normalizeLineTotals($data);

        $collection->update($data);

        return response()->json($collection->fresh(['staff:id,name', 'reviewer:id,name']));
    }

    /**
     * Admin — approve a collection. Auto-creates a daily_cash_payments row
     * representing the rider's cash + fonepay total and locks the collection.
     */
    public function approve(Request $request, string $companyId, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'review_comment' => ['nullable', 'string', 'max:2000'],
        ]);

        return DB::transaction(function () use ($companyId, $id, $user, $data) {
            $collection = DailyCollection::where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($collection->status === 'approved') {
                return response()->json(['message' => 'Already approved.'], 422);
            }

            $lines = [];
            $sourceLines = is_array($collection->collection_lines) ? $collection->collection_lines : [];
            if (! empty($sourceLines)) {
                foreach ($sourceLines as $l) {
                    $amount = (float) ($l['amount'] ?? 0);
                    $method = (string) ($l['payment_method'] ?? '');
                    if ($amount <= 0 || $method === '') continue;
                    $lines[] = [
                        'payment_method' => $method,
                        'category' => 'rider_collection',
                        'description' => 'Rider collection — ' . $method,
                        'amount' => $amount,
                    ];
                }
            } else {
                if ((float) $collection->cash_in > 0) {
                    $lines[] = [
                        'payment_method' => 'cash',
                        'category' => 'rider_collection',
                        'description' => 'Cash from rider',
                        'amount' => (float) $collection->cash_in,
                    ];
                }
                if ((float) $collection->fonepay_in > 0) {
                    $lines[] = [
                        'payment_method' => 'fonepay',
                        'category' => 'rider_collection',
                        'description' => 'Fonepay from rider',
                        'amount' => (float) $collection->fonepay_in,
                    ];
                }
            }

            $total = array_sum(array_map(fn ($l) => (float) $l['amount'], $lines));

            $description = $collection->notes ?: sprintf(
                'Rider collection — %d parcels, %d delivered, %d returned',
                (int) $collection->total_parcels,
                (int) $collection->delivery_count,
                (int) $collection->return_count,
            );

            $payment = DailyCashPayment::create([
                'company_id' => $companyId,
                'staff_id' => $collection->staff_id,
                'date' => $collection->date,
                'amount' => $total,
                'category' => 'rider_collection',
                'description' => $description,
                'payment_method' => count($lines) === 1 ? $lines[0]['payment_method'] : 'mixed',
                'status' => 'approved',
                'lines' => $lines ?: null,
                'created_by' => $user->id,
                'daily_collection_id' => $collection->id,
            ]);

            // Daily cash entries are COD collection (held cash settled
            // later via COD cashout) — not income or expense. Skip
            // Transaction creation; pages query daily_cash_payments
            // directly for visibility.

            $collection->update([
                'status' => 'approved',
                'review_comment' => $data['review_comment'] ?? $collection->review_comment,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'daily_cash_payment_id' => $payment->id,
            ]);

            return response()->json($collection->fresh(['staff:id,name', 'reviewer:id,name', 'dailyCashPayment']));
        });
    }

    /**
     * If the request carries `collection_lines`, derive `cash_in` and
     * `fonepay_in` from lines whose method matches those legacy keys so
     * older readers (admin banner, staff report, rider dashboard) keep
     * showing correct totals without being aware of `collection_lines`.
     */
    private function normalizeLineTotals(array $data): array
    {
        if (! array_key_exists('collection_lines', $data) || ! is_array($data['collection_lines'])) {
            return $data;
        }

        $cash = 0.0;
        $fonepay = 0.0;
        $clean = [];
        foreach ($data['collection_lines'] as $line) {
            $method = (string) ($line['payment_method'] ?? '');
            $amount = (float) ($line['amount'] ?? 0);
            if ($method === '' || $amount <= 0) continue;
            $clean[] = ['payment_method' => $method, 'amount' => $amount];
            if ($method === 'cash') $cash += $amount;
            if ($method === 'fonepay') $fonepay += $amount;
        }

        $data['collection_lines'] = $clean;
        $data['cash_in'] = $cash;
        $data['fonepay_in'] = $fonepay;
        return $data;
    }

    /**
     * Admin — reject a collection.
     */
    public function reject(Request $request, string $companyId, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'review_comment' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $collection = DailyCollection::where('company_id', $companyId)->findOrFail($id);
        $collection->update([
            'status' => 'rejected',
            'review_comment' => $data['review_comment'] ?? null,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);
        $collection->writeEntryLog('rejected', [], $data['reason'] ?? $data['review_comment'] ?? null);

        return response()->json($collection->fresh(['staff:id,name', 'reviewer:id,name']));
    }
}
