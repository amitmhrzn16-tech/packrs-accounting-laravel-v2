<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\ExchangeOrder;
use App\Models\Vendor;
use App\Services\ExchangeOrders\ExchangePhotoCleanup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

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
        // vendor_name is still required: a rider may be collecting for a vendor
        // the system doesn't have on file yet, and three of the five companies
        // currently have no vendor records at all — a picker-only field would
        // stop them logging anything.
        'vendor_name' => ['required', 'string', 'max:255'],
        'notes' => ['nullable', 'string', 'max:2000'],
    ];

    /**
     * Vendors the rider can pick from, for their own company.
     *
     * Riders authenticate on the staff guard, so they can't use the company
     * /vendors endpoint. Only id and name — this is a picker, not a directory,
     * and one company has nearly 700 of them.
     */
    public function riderVendors(): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $vendors = Vendor::where('company_id', $staff->company_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json(['data' => $vendors]);
    }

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

        $data = $request->validate(self::RULES + [
            // Scoped to the rider's company so an id from elsewhere can't be
            // attached; null when they typed a name instead of picking.
            'vendor_id' => [
                'nullable', 'string',
                Rule::exists('vendors', 'id')->where('company_id', $staff->company_id),
            ],
        ]);

        // When a vendor was picked, its current name wins over whatever the
        // field held — the two can't be allowed to disagree.
        if (! empty($data['vendor_id'])) {
            $data['vendor_name'] = Vendor::where('id', $data['vendor_id'])->value('name') ?? $data['vendor_name'];
        }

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
            'staff_id' => ['nullable', 'string'],
            // By name, not id: an entry whose vendor wasn't on file has a name
            // and no link, and those still need to be filterable.
            'vendor' => ['nullable', 'string', 'max:255'],
        ]);

        $orders = ExchangeOrder::where('company_id', $companyId)
            ->with('staff:id,name', 'verifier:id,name', 'vendor:id,name,phone,contact_person')
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($validated['from'] ?? null, fn ($q, $v) => $q->whereDateFrom('created_at', $v))
            ->when($validated['to'] ?? null, fn ($q, $v) => $q->whereDateUpTo('created_at', $v))
            ->when($validated['staff_id'] ?? null, fn ($q, $v) => $q->where('staff_id', $v))
            ->when($validated['vendor'] ?? null, fn ($q, $v) => $q->where('vendor_name', $v))
            ->when($validated['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('code', 'like', "%{$v}%")
                ->orWhere('customer_name', 'like', "%{$v}%")
                ->orWhere('customer_phone', 'like', "%{$v}%")
                ->orWhere('vendor_name', 'like', "%{$v}%")))
            ->orderByDesc('created_at')
            ->paginate((int) $request->query('per_page', 25));

        return response()->json($this->withAttachments($orders));
    }

    /**
     * The vendors and riders that actually appear in this company's entries.
     *
     * Derived from the entries rather than read from the vendor and staff
     * endpoints: those sit behind their own modules, which several companies
     * have switched off, and a filter listing 686 vendors when only four have
     * ever been used is worse than one listing the four.
     */
    public function filterOptions(string $companyId): JsonResponse
    {
        Company::findOrFail($companyId);

        $vendors = ExchangeOrder::where('company_id', $companyId)
            ->whereNotNull('vendor_name')
            ->distinct()
            ->orderBy('vendor_name')
            ->pluck('vendor_name')
            ->values();

        $riders = ExchangeOrder::where('company_id', $companyId)
            ->whereNotNull('staff_id')
            ->with('staff:id,name')
            ->get(['staff_id'])
            ->pluck('staff')
            ->filter()
            ->unique('id')
            ->sortBy('name')
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])
            ->values();

        $reviewers = ExchangeOrder::where('company_id', $companyId)
            ->whereNotNull('verified_by')
            ->with('verifier:id,name')
            ->get(['verified_by'])
            ->pluck('verifier')
            ->filter()
            ->unique('id')
            ->sortBy('name')
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])
            ->values();

        return response()->json([
            'vendors' => $vendors,
            'riders' => $riders,
            'reviewers' => $reviewers,
        ]);
    }

    /**
     * How many photos the seven-day clean-up would delete, for the admin who
     * decides whether to switch it on. Shown only while it is off.
     *
     * The clean-up covers every company, so a super admin is also told how many
     * photos are elsewhere. A company's own admin sees their own company only.
     */
    public function photoCount(Request $request, string $companyId, ExchangePhotoCleanup $cleanup): JsonResponse
    {
        Company::findOrFail($companyId);

        $user = $request->user();
        abort_unless(
            $user->isSuperAdmin() || $user->companyRole($companyId) === 'company_admin',
            403, 'Only a company admin can see the photo count.',
        );

        $count = $cleanup->lastCount();
        $mine = $count['companies'][$companyId] ?? [];
        $none = ['entries' => 0, 'photos' => 0, 'bytes' => 0];
        $photos = (int) collect($mine)->sum('photos');

        return response()->json([
            'auto_delete' => (bool) config('services.exchange_photos.auto_delete'),
            'days' => ExchangePhotoCleanup::DAYS,
            'counted_at' => $count['counted_at'] ?? null,
            'statuses' => [
                'verified' => $mine['verified'] ?? $none,
                'pending' => $mine['pending'] ?? $none,
                'rejected' => $mine['rejected'] ?? $none,
            ],
            'photos' => $photos,
            'bytes' => (int) collect($mine)->sum('bytes'),
            'other_companies_photos' => $user->isSuperAdmin() ? ($count['photos'] ?? 0) - $photos : null,
            'can_delete' => ($count['locked_folders'] ?? []) === [],
        ]);
    }

    /**
     * Who verified or rejected what, and when.
     *
     * Read off the entries themselves rather than the entry log: a decision is
     * final here (review() refuses to re-review a decided entry), so each
     * decided entry carries exactly one decision and the table is already the
     * complete record. Going through entry_logs would mean unpacking a JSON
     * `field_changes` blob per row to recover the same three columns.
     *
     * Pending entries are excluded on purpose — nothing has been decided about
     * them yet, and they are already the default view on the entries tab.
     */
    public function decisionLog(Request $request, string $companyId): JsonResponse
    {
        Company::findOrFail($companyId);

        $validated = $request->validate([
            'decision' => ['nullable', 'in:verified,rejected'],
            'verified_by' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $log = ExchangeOrder::where('company_id', $companyId)
            ->whereIn('status', [ExchangeOrder::STATUS_VERIFIED, ExchangeOrder::STATUS_REJECTED])
            ->with('staff:id,name', 'verifier:id,name')
            ->when($validated['decision'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($validated['verified_by'] ?? null, fn ($q, $v) => $q->where('verified_by', $v))
            // Dated by when the decision was taken, not when the rider logged
            // the entry — this view is about the office's actions.
            ->when($validated['from'] ?? null, fn ($q, $v) => $q->whereDateFrom('verified_at', $v))
            ->when($validated['to'] ?? null, fn ($q, $v) => $q->whereDateUpTo('verified_at', $v))
            ->when($validated['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('code', 'like', "%{$v}%")
                ->orWhere('customer_name', 'like', "%{$v}%")
                ->orWhere('customer_phone', 'like', "%{$v}%")
                ->orWhere('vendor_name', 'like', "%{$v}%")))
            ->orderByDesc('verified_at')
            ->paginate((int) $request->query('per_page', 25));

        // Counts span the whole company, not the filtered page, so the header
        // still reads as a total when someone narrows to one reviewer.
        $totals = ExchangeOrder::where('company_id', $companyId)
            ->whereIn('status', [ExchangeOrder::STATUS_VERIFIED, ExchangeOrder::STATUS_REJECTED])
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        return response()->json([
            'data' => $log->items(),
            'meta' => [
                'current_page' => $log->currentPage(),
                'last_page' => $log->lastPage(),
                'per_page' => $log->perPage(),
                'total' => $log->total(),
            ],
            'totals' => [
                'verified' => (int) ($totals[ExchangeOrder::STATUS_VERIFIED] ?? 0),
                'rejected' => (int) ($totals[ExchangeOrder::STATUS_REJECTED] ?? 0),
            ],
        ]);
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
