<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Rider assignments from the DMS and each rider's day.
 *
 * Reads come from stored rows and never touch the DMS. `run` fetches, for a
 * person who wants today's figures without waiting for the hourly job.
 */
class DmsRiderController extends Controller
{
    /** Each rider's day: delivered COD, handed in, the difference, the entry. */
    public function settlements(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'rider' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in([
                DmsRiderSettlement::STATUS_MATCHED,
                DmsRiderSettlement::STATUS_SHORT,
                DmsRiderSettlement::STATUS_OVER,
                DmsRiderSettlement::STATUS_NOT_HANDED_IN,
                DmsRiderSettlement::STATUS_UNKNOWN_RIDER,
            ])],
            'posting_status' => ['nullable', 'string', 'max:30'],
        ]);

        $to = $filters['to'] ?? now()->toDateString();
        $from = $filters['from'] ?? $to;

        $rows = DmsRiderSettlement::where('company_id', $companyId)
            ->whereDateFrom('date', $from)
            ->whereDateUpTo('date', $to)
            ->when($filters['rider'] ?? null, fn ($q, $r) => $q->where('rider_name', 'like', '%'.$r.'%'))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['posting_status'] ?? null, fn ($q, $s) => $q->where('posting_status', $s))
            ->orderBy('date', 'desc')
            ->orderBy('rider_name')
            ->get();

        return response()->json([
            'from' => $from,
            'to' => $to,
            'totals' => [
                'riders' => $rows->count(),
                'delivered_count' => (int) $rows->sum('delivered_count'),
                'delivered_cod' => round((float) $rows->sum('delivered_cod'), 2),
                'handed_total' => round((float) $rows->sum('handed_total'), 2),
                'difference' => round((float) $rows->sum('difference'), 2),
                'short' => $rows->where('status', DmsRiderSettlement::STATUS_SHORT)->count(),
                'not_handed_in' => $rows->where('status', DmsRiderSettlement::STATUS_NOT_HANDED_IN)->count(),
                'unknown_rider' => $rows->where('status', DmsRiderSettlement::STATUS_UNKNOWN_RIDER)->count(),
                'drafts_waiting' => $rows->where('posting_status', DmsRiderSettlement::POSTING_DRAFT)->count(),
                'needs_review' => $rows->where('posting_status', DmsRiderSettlement::POSTING_NEEDS_REVIEW)->count(),
            ],
            'data' => $rows,
        ]);
    }

    /** The parcels behind a rider's day, or every assignment for a day. */
    public function assignments(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'rider' => ['nullable', 'string', 'max:255'],
            // The settlement's own key, so a rider the DMS spells two ways is
            // still one list.
            'rider_key' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = DmsRiderAssignment::where('company_id', $companyId)
            ->when($filters['date'] ?? null, fn ($q, $d) => $q->whereDateOn('assigned_date', $d))
            ->when($filters['rider'] ?? null, fn ($q, $r) => $q->where('rider_name', $r))
            ->when($filters['rider_key'] ?? null, fn ($q, $k) => $q->where('rider_key', $k))
            ->orderBy('assigned_date', 'desc')
            ->orderBy('rider_name')
            ->orderBy('package_number');

        return response()->json($query->paginate($filters['per_page'] ?? 50));
    }

    /**
     * Ask for a day, or up to a week, to be read from the DMS.
     *
     * Reading a day means one search per rider, a few seconds each, which is
     * minutes in all: longer than a web request may run. So this records the
     * range and the scheduler's every-minute `dms:sync-riders --requested`
     * reads it. The page is told it is under way, not that it is done.
     */
    public function run(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json(['message' => 'DMS sync is not configured for this company.'], 422);
        }

        if (! config('services.dms.live_sync')) {
            return response()->json([
                'message' => 'DMS live sync is switched off (DMS_LIVE_SYNC_ENABLED). Nothing was fetched.',
            ], 422);
        }

        if ($config->isVendorSide()) {
            return response()->json(['message' => 'A vendor shop connection has no riders to settle.'], 422);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $to = CarbonImmutable::parse($validated['to'] ?? now()->toDateString());
        $from = CarbonImmutable::parse($validated['from'] ?? $to->toDateString());

        if ($from->gt($to) || $from->diffInDays($to) > 6) {
            return response()->json([
                'message' => 'Pick a range of up to 7 days, with the start on or before the end. '
                    .'For more, run `php artisan dms:sync-riders --days=N` on the server.',
            ], 422);
        }

        $config->forceFill([
            'riders_requested_from' => $from->toDateString(),
            'riders_requested_to' => $to->toDateString(),
            'riders_requested_at' => now(),
        ])->save();

        return response()->json([
            'queued' => true,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'message' => 'Asked the DMS for these days. It takes a few minutes; refresh the page then.',
        ], 202);
    }
}
