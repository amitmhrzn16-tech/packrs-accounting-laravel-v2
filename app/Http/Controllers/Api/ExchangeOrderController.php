<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\ExchangeOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Exchange orders: logged by a rider in the field, verified by the office.
 *
 * Rider endpoints authenticate on the staff guard and are scoped to the
 * rider's own submissions; company endpoints run on the user guard behind the
 * exchange_orders feature.
 */
class ExchangeOrderController extends Controller
{
    private const RULES = [
        'customer_name' => ['required', 'string', 'max:255'],
        'customer_phone' => ['required', 'string', 'max:40'],
        'customer_address' => ['required', 'string', 'max:2000'],
        'vendor_name' => ['required', 'string', 'max:255'],
        'notes' => ['nullable', 'string', 'max:2000'],
    ];

    // ------------------------------------------------------------ rider side

    public function riderIndex(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $orders = ExchangeOrder::where('company_id', $staff->company_id)
            ->where('staff_id', $staff->id)
            ->orderByDesc('created_at')
            ->paginate((int) $request->query('per_page', 25));

        return response()->json($this->withAttachments($orders));
    }

    public function riderStore(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validate(self::RULES);

        $order = ExchangeOrder::create($data + [
            'company_id' => $staff->company_id,
            'staff_id' => $staff->id,
            // Generated here so the rider can read it back to the customer
            // before leaving; nothing downstream has to wait for verification.
            'code' => ExchangeOrder::generateCode($staff->company_id),
            'status' => ExchangeOrder::STATUS_PENDING,
        ]);

        return response()->json($order, 201);
    }

    // ---------------------------------------------------------- company side

    public function index(Request $request, string $companyId): JsonResponse
    {
        Company::findOrFail($companyId);

        $validated = $request->validate([
            'status' => ['nullable', 'in:pending,verified,rejected'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $orders = ExchangeOrder::where('company_id', $companyId)
            ->with('staff:id,name', 'verifier:id,name')
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($validated['from'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($validated['to'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->when($validated['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('code', 'like', "%{$v}%")
                ->orWhere('customer_name', 'like', "%{$v}%")
                ->orWhere('customer_phone', 'like', "%{$v}%")
                ->orWhere('vendor_name', 'like', "%{$v}%")))
            ->orderByDesc('created_at')
            ->paginate((int) $request->query('per_page', 25));

        return response()->json($this->withAttachments($orders));
    }

    public function verify(Request $request, string $companyId, string $id): JsonResponse
    {
        return $this->review($request, $companyId, $id, ExchangeOrder::STATUS_VERIFIED);
    }

    public function reject(Request $request, string $companyId, string $id): JsonResponse
    {
        return $this->review($request, $companyId, $id, ExchangeOrder::STATUS_REJECTED);
    }

    private function review(Request $request, string $companyId, string $id, string $status): JsonResponse
    {
        Company::findOrFail($companyId);

        $data = $request->validate([
            'review_comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $order = ExchangeOrder::where('company_id', $companyId)->findOrFail($id);

        // Re-verifying would rewrite who checked it and when, losing the record
        // of the original decision.
        if ($order->status !== ExchangeOrder::STATUS_PENDING) {
            return response()->json([
                'message' => "This entry was already {$order->status}.",
            ], 422);
        }

        $order->update([
            'status' => $status,
            'review_comment' => $data['review_comment'] ?? null,
            'verified_by' => $request->user()->id,
            'verified_at' => now(),
        ]);

        return response()->json($order->fresh()->load('staff:id,name', 'verifier:id,name'));
    }

    /**
     * Attach each entry's images in one query rather than per row.
     *
     * The rider's photo is the evidence the office verifies against, so the
     * list is not useful without it — but N+1-ing it across a page of 25 is
     * how a list page becomes slow.
     */
    private function withAttachments($paginator)
    {
        $ids = collect($paginator->items())->pluck('id');

        $byEntity = Attachment::where('entity_type', 'exchange_orders')
            ->whereIn('entity_id', $ids)
            ->get()
            ->groupBy('entity_id');

        $paginator->getCollection()->transform(function (ExchangeOrder $order) use ($byEntity) {
            $order->setAttribute('attachments', $byEntity->get($order->id, collect())->values());

            return $order;
        });

        return $paginator;
    }
}
