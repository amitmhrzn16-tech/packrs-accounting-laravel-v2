<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\RiderLocationPing;
use App\Services\Hr\OfficeAttendanceRules;
use App\Support\RiderMotion;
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

        // The same local day the rider apps file their rows under. Read off
        // UTC these two disagree for the 5 hours 45 minutes either side of
        // midnight in Kathmandu, and the map goes empty for riders who are
        // plainly out working.
        $today = OfficeAttendanceRules::for(Company::findOrFail($companyId))->now()->toDateString();

        $rows = Attendance::with(['staff:id,name,position,phone'])
            ->where('company_id', $companyId)
            ->whereDateOn('date', $today)
            ->whereNotNull('last_lat')
            ->whereNotNull('last_lng')
            ->get();

        $now = Carbon::now();

        $locations = $rows->map(function (Attendance $a) use ($now) {
            $seenAt = $a->last_location_at ? Carbon::parse($a->last_location_at) : null;
            $ageMin = $seenAt ? $seenAt->diffInMinutes($now) : null;
            $motion = RiderMotion::read($this->recentFixes($a), $now);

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
                // moving | stopped, from the last few minutes of fixes.
                'motion' => $motion['motion'],
                'stopped_since' => $motion['stopped_since'],
                // background (app 1.5+) | app_open (older app: stops when closed).
                'tracker' => $motion['tracker'],
            ];
        })->values();

        return response()->json([
            'server_time' => $now->toIso8601String(),
            'live_window_minutes' => self::LIVE_WINDOW_MIN,
            'data' => $locations,
        ]);
    }

    /**
     * Full location detail for one rider/staff today: their profile, the day's
     * distance, and the ordered GPS trail so the admin view can draw the route
     * and show a details panel.
     */
    public function trail(Request $request, string $companyId, string $staffId): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // The same local day the rider apps file their rows under. Read off
        // UTC these two disagree for the 5 hours 45 minutes either side of
        // midnight in Kathmandu, and the map goes empty for riders who are
        // plainly out working.
        $today = OfficeAttendanceRules::for(Company::findOrFail($companyId))->now()->toDateString();

        $att = Attendance::with(['staff:id,name,position,phone'])
            ->where('company_id', $companyId)
            ->where('staff_id', $staffId)
            ->whereDateOn('date', $today)
            ->first();

        if (! $att) {
            return response()->json(['message' => 'No location tracked for this person today.'], 404);
        }

        $pings = RiderLocationPing::where('attendance_id', $att->id)
            ->orderBy('recorded_at')
            ->get(['lat', 'lng', 'accuracy', 'segment_km', 'recorded_at']);

        $now = Carbon::now();
        $seenAt = $att->last_location_at ? Carbon::parse($att->last_location_at) : null;

        return response()->json([
            'staff' => [
                'id' => $att->staff_id,
                'name' => $att->staff?->name,
                'position' => $att->staff?->position,
                'phone' => $att->staff?->phone,
            ],
            'status' => $att->status,
            'distance_km' => (float) $att->distance_km,
            'check_in' => $att->check_in,
            'first_seen' => optional($pings->first())->recorded_at?->toIso8601String(),
            'last_seen' => optional($seenAt)->toIso8601String(),
            'age_minutes' => $seenAt ? $seenAt->diffInMinutes($now) : null,
            'is_live' => $seenAt !== null && $seenAt->diffInMinutes($now) <= self::LIVE_WINDOW_MIN,
            'last_lat' => $att->last_lat !== null ? (float) $att->last_lat : null,
            'last_lng' => $att->last_lng !== null ? (float) $att->last_lng : null,
            'points' => $pings->map(fn (RiderLocationPing $p) => [
                'lat' => (float) $p->lat,
                'lng' => (float) $p->lng,
                'accuracy' => $p->accuracy !== null ? (float) $p->accuracy : null,
                'segment_km' => (float) $p->segment_km,
                'recorded_at' => optional($p->recorded_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * The rider's latest fixes, newest first: enough to tell a stop from a
     * drive and how often the phone reports.
     *
     * @return array<int, array{lat: float, lng: float, recorded_at: Carbon}>
     */
    private function recentFixes(Attendance $a): array
    {
        return RiderLocationPing::where('attendance_id', $a->id)
            ->orderByDesc('recorded_at')
            ->limit(400)
            ->get(['lat', 'lng', 'recorded_at'])
            ->filter(fn (RiderLocationPing $p) => $p->recorded_at !== null)
            ->map(fn (RiderLocationPing $p) => [
                'lat' => (float) $p->lat,
                'lng' => (float) $p->lng,
                'recorded_at' => Carbon::parse($p->recorded_at),
            ])
            ->values()
            ->all();
    }
}
