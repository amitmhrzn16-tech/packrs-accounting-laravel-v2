<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\Transaction;
use App\Services\Dms\RiderDay;
use App\Services\Dms\RiderHandIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class DailyCollectionController extends Controller
{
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
            // Parcels the DMS shows on another day, handed in with this one.
            'parcels' => ['sometimes', 'array', 'max:200'],
            'parcels.*' => ['string', 'max:64'],
            'mismatch_reason' => ['nullable', 'string', 'max:500'],
            // Sent from the list of missed days: the DMS fills in the parcels.
            'missed_day' => ['sometimes', 'boolean'],
        ]);
        $missed = (bool) ($data['missed_day'] ?? false);
        $also = $data['parcels'] ?? [];
        // The app already on riders' phones has no box for a reason. What
        // they write in its notes is the reason.
        $reason = trim((string) ($data['mismatch_reason'] ?? ($request->has('parcels') ? '' : $data['notes'] ?? '')));
        unset($data['parcels'], $data['mismatch_reason'], $data['missed_day']);

        $from = RiderDay::matchFrom((string) $staff->company_id);
        $checked = $from !== null && $data['date'] >= $from;
        if (! $checked && ! $missed) {
            return response()->json($this->submit($staff, $data), 201);
        }

        return DB::transaction(function () use ($staff, $data, $also, $reason, $missed, $checked) {
            // One submission at a time for a rider, or two sent together
            // would both hand in the same parcels.
            Staff::whereKey($staff->id)->lockForUpdate()->first();

            if ($missed) {
                $day = (new RiderHandIn($staff))->day($data['date']);
                // Pressed twice, or handed in from another phone meanwhile.
                abort_if($day === null, 422, 'This day is handed in already. Open your submissions to see it.');
                abort_if($day['status'] === RiderHandIn::UNREAD, 422, 'The DMS has not been read for the whole of this day yet, so its amount may be too low. Have it read again first.');
            }

            // Before the check began no parcel is marked as handed in, so one
            // from another day could be money the office already has.
            $dms = (new RiderDay($staff, $data['date']))->collection($checked ? $also : []);
            $paid = round((float) ($data['cash_in'] ?? 0) + (float) ($data['fonepay_in'] ?? 0), 2);
            $matches = abs($paid - $dms['cod_amount']) < 0.01;

            if (! $matches && $reason === '') {
                return response()->json([
                    'message' => sprintf(
                        'Cash and Fonepay come to Rs %s. The DMS shows Rs %s for this date. Correct the amount, or write the reason and send it for an admin to approve.',
                        number_format($paid, 2), number_format($dms['cod_amount'], 2),
                    ),
                    'needs_reason' => true,
                    'dms_amount' => $dms['cod_amount'],
                    'difference' => round($paid - $dms['cod_amount'], 2),
                ], 422);
            }

            $numbers = collect($dms)->only(['total_parcels', 'parcel_amount', 'delivery_count', 'return_count', 'return_amount'])->all();
            $collection = $this->submit($staff, ($dms['total_parcels'] > 0 ? $numbers : []) + [
                'dms_amount' => $dms['cod_amount'],
                'mismatch_reason' => $matches ? null : mb_substr($reason, 0, 500),
            ] + $data);
            DmsRiderAssignment::whereIn('id', $dms['parcels']->pluck('id'))
                ->update(['daily_collection_id' => $collection->id]);

            return response()->json($collection, 201);
        });
    }

    private function submit(Staff $staff, array $data): DailyCollection
    {
        return DailyCollection::create($data + [
            'company_id' => $staff->company_id,
            'staff_id' => $staff->id,
            'status' => 'pending',
        ]);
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
            $query->whereDateFrom('date', $validated['start_date']);
        }
        if (! empty($validated['end_date'])) {
            $query->whereDateUpTo('date', $validated['end_date']);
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
        ]);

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
            // Its parcels were let go when it was rejected.
            if ($collection->status === 'rejected' && $collection->dms_amount !== null) {
                return response()->json(['message' => 'This was rejected. The rider has to send it again.'], 422);
            }
            if ($collection->needsAdmin() && ! $user->administers($companyId)) {
                return response()->json(['message' => 'This does not match the DMS, so an admin has to approve it.'], 403);
            }

            // Resolve the company's actual cash / fonepay method keys.
            // The seeded defaults are 'cash' and 'fonepay', but companies
            // routinely rename "Fonepay" to "Fonepay QR" via the settings
            // UI, which produces key 'fonepay_qr'. Hardcoding 'fonepay'
            // here orphaned every rider's fonepay deposit from the balance
            // formula in PaymentBalanceService.
            $cashKey = $this->resolveMethodKey($companyId, ['cash'], 'cash');
            $fonepayKey = $this->resolveMethodKey(
                $companyId,
                ['fonepay', 'fonepay_qr', 'fonepayqr'],
                'fonepay',
            );

            $lines = [];
            if ((float) $collection->cash_in > 0) {
                $lines[] = [
                    'payment_method' => $cashKey,
                    'category' => 'rider_collection',
                    'description' => 'Cash from rider',
                    'amount' => (float) $collection->cash_in,
                ];
            }
            if ((float) $collection->fonepay_in > 0) {
                $lines[] = [
                    'payment_method' => $fonepayKey,
                    'category' => 'rider_collection',
                    'description' => 'Fonepay from rider',
                    'amount' => (float) $collection->fonepay_in,
                ];
            }

            $total = (float) $collection->cash_in + (float) $collection->fonepay_in;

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
        // Its parcels can be handed in again.
        DmsRiderAssignment::where('daily_collection_id', $collection->id)->update(['daily_collection_id' => null]);
        $collection->writeEntryLog('rejected', [], $data['reason'] ?? $data['review_comment'] ?? null);

        return response()->json($collection->fresh(['staff:id,name', 'reviewer:id,name']));
    }

    /**
     * Find the company's actual payment-method key for a logical channel.
     * Tries each candidate key (case-insensitive) against the active
     * payment methods; returns the first match, or $fallback if none of
     * the candidates exist for this company.
     *
     * Fixes the bug where renaming "Fonepay" → "Fonepay QR" in settings
     * produced key 'fonepay_qr' but DailyCollection still wrote 'fonepay'
     * onto every rider deposit line, leaving those amounts uncounted in
     * the per-method balance.
     */
    private function resolveMethodKey(string $companyId, array $candidates, string $fallback): string
    {
        $keys = PaymentMethod::where('company_id', $companyId)
            ->where('is_active', true)
            ->pluck('key')
            ->map(fn ($k) => strtolower((string) $k))
            ->all();

        foreach ($candidates as $candidate) {
            $needle = strtolower($candidate);
            if (in_array($needle, $keys, true)) {
                return $needle;
            }
        }

        return $fallback;
    }
}
