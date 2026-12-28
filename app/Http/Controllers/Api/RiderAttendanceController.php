<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\RiderLocationPing;
use App\Services\Hr\OfficeAttendanceRules;
use App\Services\Riders\RiderAlerts;
use App\Support\GeoDistance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Rider live location tracking. A rider's day opens when they open the app
 * (today()), or on their first fix, or on Check In; the app streams GPS fixes
 * while the day is open and stops on Check Out. Distance accumulates onto the
 * shared attendance row so it shows up in HR unchanged.
 */
class RiderAttendanceController extends Controller
{
    /** Drop a fix (no distance credit) when its reported accuracy is worse than this (metres). */
    private const MAX_ACCURACY_M = 100.0;

    /** Ignore a single hop longer than this (km) — almost always a GPS teleport glitch. */
    private const MAX_SEGMENT_KM = 5.0;

    private function staffOrFail(): mixed
    {
        return Auth::guard('staff')->user();
    }

    /**
     * Somebody past their last working day does not mark attendance.
     *
     * The admin sheet refuses it and so must this: a leaver whose login has not
     * been turned off yet would otherwise keep opening days on their own, and a
     * day nobody can see on the sheet is a day nobody will ever correct. Said in
     * the second person, because the person reading it is the one it is about.
     */
    private function hasLeft(mixed $staff, string $date): ?JsonResponse
    {
        if (! $staff->hadLeftBy($date)) {
            return null;
        }

        return response()->json([
            'message' => 'Your last working day was '.$staff->left_on->toDateString()
                .', so attendance can no longer be recorded. Speak to the office if that is wrong.',
            'has_left' => true,
        ], 422);
    }

    /**
     * Ingest one fix or a batch (the background tracker buffers and flushes).
     * Auto-opens today's attendance on the first fix and accumulates distance.
     */
    public function ping(Request $request): JsonResponse
    {
        $staff = $this->staffOrFail();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // A fix opens today's attendance by itself, so this is the same door.
        if ($refusal = $this->hasLeft(
            $staff, OfficeAttendanceRules::for($staff->company)->now()->toDateString()
        )) {
            return $refusal;
        }

        $data = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_without:pings'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_without:pings'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
            'recorded_at' => ['nullable', 'date'],
            'pings' => ['nullable', 'array', 'max:500'],
            'pings.*.lat' => ['required_with:pings', 'numeric', 'between:-90,90'],
            'pings.*.lng' => ['required_with:pings', 'numeric', 'between:-180,180'],
            'pings.*.accuracy' => ['nullable', 'numeric', 'min:0'],
            'pings.*.recorded_at' => ['nullable', 'date'],
            // The phone app from 1.5.3 on: it can show alerts, and these it has shown.
            'alerts' => ['nullable', 'boolean'],
            'alerts_shown' => ['nullable', 'array', 'max:50'],
            'alerts_shown.*' => ['uuid'],
        ]);

        $att = $this->ensureTodayAttendance($staff);

        // Shift already closed for the day — ignore any late/stray fixes so a
        // checked-out rider's marker and distance don't keep moving.
        if ($att->checked_out_at !== null) {
            return response()->json($this->summary($att) + ['accepted' => 0]);
        }

        $points = ! empty($data['pings'])
            ? $data['pings']
            : [[
                'lat' => $data['lat'],
                'lng' => $data['lng'],
                'accuracy' => $data['accuracy'] ?? null,
                'recorded_at' => $data['recorded_at'] ?? now(),
            ]];

        $accepted = $this->applyPings($staff, $att, $points);
        $att->save();

        $alerts = ($data['alerts'] ?? false)
            ? ['alerts' => app(RiderAlerts::class)->forPhone($staff, $data['alerts_shown'] ?? [])]
            : [];

        return response()->json($this->summary($att) + ['accepted' => $accepted] + $alerts);
    }

    /** Today's tracking state — drives the rider portal's passive status line. */
    public function today(Request $request): JsonResponse
    {
        $staff = $this->staffOrFail();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rules = OfficeAttendanceRules::for($staff->company);
        $today = $rules->now()->toDateString();
        $att = Attendance::where('staff_id', $staff->id)->whereDateOn('date', $today)->first();

        // A rider's shift starts when they open the app. Since July tracking
        // waited for a Check In tap that riders, out on the road, never made:
        // they used the app every day and nobody appeared on the live map. The
        // app asks this on every open and starts streaming when the answer is
        // "checked in", so opening the day here is what turns tracking on, for
        // the APKs already on riders' phones as much as the web portal.
        //
        // Only a day nobody has touched: a row that exists (an admin-marked
        // leave, a closed shift) is left as it stands, and office staff still
        // check in at the office, where the pin decides.
        if (! $att && $this->opensOwnDay($staff, $rules, $today)) {
            $att = $this->ensureTodayAttendance($staff);
            if (! $att->check_in) {
                $att->check_in = $rules->local(Carbon::parse($att->checked_in_at))->format('H:i');
                $att->paid_factor = AttendanceController::paidFactorFor('present');
                $att->save();
            }
        }

        return response()->json($this->summary($att));
    }

    /** Riders who are working and not held to the office pin open their own day. */
    private function opensOwnDay(mixed $staff, OfficeAttendanceRules $rules, string $today): bool
    {
        return $staff->is_active !== false
            && ! $rules->appliesTo($staff)
            && ! $staff->hadLeftBy($today);
    }

    /**
     * Start the shift: open (or re-open) today's attendance and stamp the
     * check-in time/location. The app then begins streaming fixes. Idempotent —
     * a second call while already checked in just refreshes the location.
     */
    public function checkIn(Request $request): JsonResponse
    {
        $staff = $this->staffOrFail();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
        ]);

        $rules = OfficeAttendanceRules::for($staff->company);

        if ($refusal = $this->hasLeft($staff, $rules->now()->toDateString())) {
            return $refusal;
        }

        $officeBound = $rules->appliesTo($staff);
        $lat = isset($data['lat']) ? (float) $data['lat'] : null;
        $lng = isset($data['lng']) ? (float) $data['lng'] : null;
        $accuracy = isset($data['accuracy']) ? (float) $data['accuracy'] : null;

        // Office staff check in at the office or not at all. Riders are exempt:
        // they start the day wherever the parcels are, and may still check in
        // at the pin without being held to it.
        if ($officeBound && $rules->officePin()) {
            if ($lat === null || $lng === null) {
                return response()->json([
                    'message' => 'Turn on location to check in — your check-in has to be at the office.',
                    'requires_location' => true,
                ], 422);
            }
            if (! $rules->isAtOffice($lat, $lng, $accuracy)) {
                $away = $rules->metresFromOffice($lat, $lng);

                return response()->json([
                    'message' => sprintf(
                        'You are about %s from the office, so this check-in was not accepted. Check in when you arrive.',
                        $away >= 1000
                            ? number_format($away / 1000, 1).' km'
                            : number_format($away).' m',
                    ),
                    'metres_from_office' => round($away),
                    'allowed_radius_m' => $rules->officePin()['radius_m'],
                    // What the phone claimed about its own precision, and how
                    // much of that was allowed. Without these a refusal at 300m
                    // with a 900m-wide fix reads as a lie to the person holding
                    // the phone, and there is no way to tell from the outside
                    // whether the geofence or the handset was at fault.
                    'accuracy_m' => $accuracy === null ? null : round($accuracy),
                    'accuracy_allowance_m' => round($rules->accuracySlack($accuracy)),
                ], 422);
            }
        }

        $att = $this->ensureTodayAttendance($staff);
        $now = now();
        if (! $att->checked_in_at) {
            $att->checked_in_at = $now;
        }
        // checked_in_at is an instant and stays UTC; check_in is the clock on
        // the wall, so it is stamped in the company's own zone. Stamped in UTC
        // it read 04:15 for somebody who walked in at ten in the morning.
        if (! $att->check_in) {
            $att->check_in = $rules->local($now)->format('H:i');
        }
        if ($lat !== null && $lng !== null) {
            $att->check_in_lat = $lat;
            $att->check_in_lng = $lng;
        }
        // Re-opening a shift the staff member had checked out of earlier today.
        $att->checked_out_at = null;
        $att->check_out = null;
        $att->status = 'present';
        $att->paid_factor = AttendanceController::paidFactorFor('present');

        // Late past the grace period costs half the day. Measured from the
        // first check-in of the day, so re-opening a shift in the afternoon
        // cannot quietly turn a late morning into a punctual one.
        $lateBy = $officeBound
            ? $rules->minutesLate($staff, Carbon::parse($att->checked_in_at))
            : 0;
        if ($lateBy > 0) {
            $this->recordBrokenHours($att, $rules, sprintf(
                'Checked in %d minute%s late (due %s, %d-minute grace).',
                $lateBy,
                $lateBy === 1 ? '' : 's',
                $rules->dueAt($staff, 'in', $now)->format('H:i'),
                $rules->graceMinutes(),
            ));
        }

        $att->save();

        return response()->json($this->summary($att) + ['late_minutes' => $lateBy]);
    }

    /**
     * End the shift: stamp check-out and compute hours. The app stops streaming
     * fixes; any that still trickle in are ignored until the next check-in.
     */
    public function checkOut(Request $request): JsonResponse
    {
        $staff = $this->staffOrFail();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $today = OfficeAttendanceRules::for($staff->company)->now()->toDateString();
        $att = Attendance::where('staff_id', $staff->id)->whereDateOn('date', $today)->first();
        if (! $att) {
            return response()->json(['message' => 'You have not checked in today.'], 422);
        }

        $data = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $rules = OfficeAttendanceRules::for($staff->company);
        $now = now();
        $att->checked_out_at = $now;
        $att->check_out = $rules->local($now)->format('H:i');
        if (isset($data['lat'], $data['lng'])) {
            $att->check_out_lat = $data['lat'];
            $att->check_out_lng = $data['lng'];
        }
        if ($att->checked_in_at) {
            $att->hours = round(Carbon::parse($att->checked_in_at)->diffInMinutes($now) / 60, 2);
        }

        // Leaving early costs the same half day as arriving late, and costs it
        // only once: a day that is already half is not halved again.
        $earlyBy = $rules->appliesTo($staff) ? $rules->minutesEarly($staff, $now) : 0;
        if ($earlyBy > 0) {
            $this->recordBrokenHours($att, $rules, sprintf(
                'Checked out %d minute%s early (due %s, %d-minute grace).',
                $earlyBy,
                $earlyBy === 1 ? '' : 's',
                $rules->dueAt($staff, 'out', $now)->format('H:i'),
                $rules->graceMinutes(),
            ));
        }

        $att->save();

        return response()->json($this->summary($att) + ['early_minutes' => $earlyBy]);
    }

    /**
     * Halve the day, unless the company only records lateness, and say why.
     *
     * Once, however many rules were broken: somebody who arrived late and left
     * early has lost half a day, not the whole of it. The reason is appended
     * rather than replacing what is there, so both halves of that story survive
     * for whoever reviews it.
     */
    private function recordBrokenHours(Attendance $att, OfficeAttendanceRules $rules, string $reason): void
    {
        if ($rules->lateHalvesTheDay()) {
            $att->status = 'half_day';
            $att->paid_factor = AttendanceController::paidFactorFor('half_day');
            $att->half_day_period = $att->half_day_period ?: 'first_half';
        }

        $existing = trim((string) $att->notes);
        if (! str_contains($existing, $reason)) {
            $att->notes = trim($existing === '' ? $reason : $existing.' '.$reason);
        }
    }

    /**
     * Find or open today's attendance row for this rider. whereDate matches
     * regardless of the stored time component and dodges a duplicate-insert
     * race with the unique (staff_id, date) index.
     */
    private function ensureTodayAttendance(mixed $staff): Attendance
    {
        $today = OfficeAttendanceRules::for($staff->company)->now()->toDateString();
        $att = Attendance::where('staff_id', $staff->id)->whereDateOn('date', $today)->first();

        if (! $att) {
            $att = new Attendance(['staff_id' => $staff->id, 'date' => $today]);
            $att->company_id = $staff->company_id;
            $att->status = 'present';
            $att->checked_in_at = now();
            $att->distance_km = 0;
            $att->save();
        }

        return $att;
    }

    /**
     * Append fixes to the trail, crediting plausible legs to distance_km and
     * advancing the last-known position. Returns how many were stored.
     */
    private function applyPings(mixed $staff, Attendance $att, array $points): int
    {
        // Process in capture order so segment distances chain correctly.
        usort($points, function ($a, $b) {
            return strcmp((string) ($a['recorded_at'] ?? ''), (string) ($b['recorded_at'] ?? ''));
        });

        $lastLat = $att->last_lat !== null ? (float) $att->last_lat : null;
        $lastLng = $att->last_lng !== null ? (float) $att->last_lng : null;
        $total = (float) $att->distance_km;
        $rows = [];
        $now = now();
        $lastRecordedAt = $att->last_location_at;

        // The phone keeps fixes through a dead zone and sends them later, so a
        // batch can arrive after midnight carrying the previous day's route.
        // Those belong to that day, not to the one this row is for; and a fix
        // stamped far in the future is a phone with the wrong clock.
        $rules = OfficeAttendanceRules::for($staff->company);
        $day = Carbon::parse($att->date)->toDateString();
        $latest = $now->copy()->addMinutes(10);

        foreach ($points as $p) {
            $lat = (float) $p['lat'];
            $lng = (float) $p['lng'];
            $accuracy = isset($p['accuracy']) ? (float) $p['accuracy'] : null;

            // Drop low-accuracy fixes entirely. A 500m+ fix (wifi/cell, indoors)
            // would jump the live marker and the trail to a wrong location —
            // it was already excluded from the odometer, but not from the
            // displayed position/route, which read raw fixes. Null accuracy
            // (some native fixes report none) is trusted.
            if ($accuracy !== null && $accuracy > self::MAX_ACCURACY_M) {
                continue;
            }

            $recordedAt = ! empty($p['recorded_at']) ? Carbon::parse($p['recorded_at']) : $now;
            if ($recordedAt->greaterThan($latest)) {
                $recordedAt = $now;
            }
            if ($rules->local($recordedAt)->toDateString() !== $day) {
                continue;
            }

            $seg = 0.0;
            if ($lastLat !== null && $lastLng !== null) {
                $hop = GeoDistance::haversineKm($lastLat, $lastLng, $lat, $lng);
                // Ignore an implausible teleport in the odometer (but still let
                // position advance so tracking recovers after a real gap).
                if ($hop <= self::MAX_SEGMENT_KM) {
                    $seg = $hop;
                }
            }

            $total += $seg;
            $rows[] = [
                'id' => (string) Str::uuid(),
                'company_id' => $staff->company_id,
                'staff_id' => $staff->id,
                'attendance_id' => $att->id,
                'lat' => $lat,
                'lng' => $lng,
                'accuracy' => $accuracy,
                'segment_km' => round($seg, 3),
                'recorded_at' => $recordedAt,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $lastLat = $lat;
            $lastLng = $lng;
            $lastRecordedAt = $recordedAt;
        }

        if (! empty($rows)) {
            RiderLocationPing::insert($rows);
            $att->distance_km = round($total, 3);
            $att->last_lat = $lastLat;
            $att->last_lng = $lastLng;
            $att->last_location_at = $lastRecordedAt;
            if (! $att->check_in) {
                $att->check_in = optional($att->checked_in_at ?? $now)->format('H:i');
            }
        }

        return count($rows);
    }

    private function summary(?Attendance $att): array
    {
        if (! $att) {
            return [
                'tracking' => false,
                'checked_in' => false,
                'checked_out' => false,
                'check_in' => null,
                'check_out' => null,
                'distance_km' => 0,
                'last_lat' => null,
                'last_lng' => null,
                'last_location_at' => null,
                'status' => null,
            ];
        }

        $checkedIn = $att->checked_in_at !== null;
        $checkedOut = $att->checked_out_at !== null;

        return [
            'attendance_id' => $att->id,
            // Actively streaming only while checked in and not yet checked out.
            'tracking' => $checkedIn && ! $checkedOut,
            'checked_in' => $checkedIn,
            'checked_out' => $checkedOut,
            'check_in' => $att->check_in,
            'check_out' => $att->check_out,
            'distance_km' => (float) $att->distance_km,
            'last_lat' => $att->last_lat !== null ? (float) $att->last_lat : null,
            'last_lng' => $att->last_lng !== null ? (float) $att->last_lng : null,
            'last_location_at' => optional($att->last_location_at)->toIso8601String(),
            'status' => $att->status,
        ];
    }
}
