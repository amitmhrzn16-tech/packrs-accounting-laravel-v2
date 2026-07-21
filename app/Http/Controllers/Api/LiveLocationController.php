<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Admin realtime view: the latest known position of every active rider/staff
 * for today, built from the attendance rows the rider apps stream into.
 */
class LiveLocationController extends Controller
{
    /** A staff member counts as "live" if we heard from them within this window (minutes). */
    private const LIVE_WINDOW_MIN = 15;

    public function index(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $today = Carbon::today()->toDateString();

        $rows = Attendance::with(['staff:id,name,position,phone'])
            ->where('company_id', $companyId)
            ->whereDate('date', $today)
            ->whereNotNull('last_lat')
            ->whereNotNull('last_lng')
            ->get();

        $now = Carbon::now();

        $locations = $rows->map(function (Attendance $a) use ($now) {
            $seenAt = $a->last_location_at ? Carbon::parse($a->last_location_at) : null;
            $ageMin = $seenAt ? $seenAt->diffInMinutes($now) : null;

            return [
                'staff_id' => $a->staff_id,
                'name' => $a->staff?->name,
                'position' => $a->staff?->position,
                'phone' => $a->staff?->phone,
                'lat' => (float) $a->last_lat,
                'lng' => (float) $a->last_lng,
                'distance_km' => (float) $a->distance_km,
                'last_location_at' => optional($seenAt)->toIso8601String(),
                'age_minutes' => $ageMin,
                'is_live' => $ageMin !== null && $ageMin <= self::LIVE_WINDOW_MIN,
                'check_in' => $a->check_in,
            ];
        })->values();

        return response()->json([
            'server_time' => $now->toIso8601String(),
            'live_window_minutes' => self::LIVE_WINDOW_MIN,
            'data' => $locations,
        ]);
    }
}
