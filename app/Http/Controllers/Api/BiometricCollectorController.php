<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Models\BiometricPunch;
use App\Models\BiometricUser;
use App\Services\Hr\FingerprintAttendance;
use App\Services\Hr\OfficeAttendanceRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * What the office punch collector talks to. Authenticated by device token
 * (BiometricDeviceToken), never by a user session.
 *
 *   POST /api/biometric/sync               users + punches in, punch ids out
 *   POST /api/biometric/punches/{id}/media photo + clip, or why there are none
 */
class BiometricCollectorController extends Controller
{
    public function sync(Request $request): JsonResponse
    {
        /** @var BiometricDevice $device */
        $device = $request->attributes->get('biometricDevice');

        $data = $request->validate([
            'clock_drift_seconds' => ['nullable', 'integer'],
            'users' => ['nullable', 'array', 'max:5000'],
            'users.*.user_id' => ['required', 'string', 'max:32'],
            'users.*.name' => ['nullable', 'string', 'max:100'],
            'punches' => ['nullable', 'array', 'max:500'],
            'punches.*.user_id' => ['required', 'string', 'max:32'],
            'punches.*.time' => ['required', 'date_format:Y-m-d H:i:s'],
        ]);

        $device->forceFill([
            'last_seen_at' => now(),
            'clock_drift_seconds' => $data['clock_drift_seconds'] ?? $device->clock_drift_seconds,
        ])->save();

        $answer = [];
        $touched = [];

        DB::transaction(function () use ($device, $data, &$answer, &$touched) {
            foreach ($data['users'] ?? [] as $u) {
                BiometricUser::updateOrCreate(
                    ['device_id' => $device->id, 'device_user_id' => $u['user_id']],
                    ['company_id' => $device->company_id, 'name' => trim((string) ($u['name'] ?? '')) ?: null],
                );
            }

            $punches = $data['punches'] ?? [];
            if (! $punches) {
                return;
            }

            $linked = BiometricUser::where('device_id', $device->id)
                ->whereIn('device_user_id', array_unique(array_column($punches, 'user_id')))
                ->pluck('staff_id', 'device_user_id');

            $now = OfficeAttendanceRules::for($device->company)->now();
            $oldest = $now->copy()->subDays((int) config('biometric.max_age_days', 35))->format('Y-m-d H:i:s');
            $newest = $now->copy()->addDay()->format('Y-m-d H:i:s');

            foreach ($punches as $p) {
                $id = null;
                if ($p['time'] >= $oldest && $p['time'] <= $newest) {
                    $punch = BiometricPunch::firstOrCreate(
                        ['device_id' => $device->id, 'device_user_id' => $p['user_id'], 'punched_at' => $p['time']],
                        ['company_id' => $device->company_id, 'staff_id' => $linked[$p['user_id']] ?? null],
                    );
                    $id = $punch->id;
                    if ($punch->staff_id) {
                        $touched[] = [$punch->staff_id, substr($p['time'], 0, 10)];
                    }
                }
                // A null id tells the collector the punch was refused (too old
                // or dated in the future) and it should stop sending it.
                $answer[] = ['id' => $id, 'user_id' => $p['user_id'], 'time' => $p['time']];
            }
        });

        FingerprintAttendance::rebuildMany($touched);

        return response()->json(['punches' => $answer]);
    }

    public function media(Request $request, string $id): JsonResponse
    {
        /** @var BiometricDevice $device */
        $device = $request->attributes->get('biometricDevice');
        $punch = BiometricPunch::where('device_id', $device->id)->findOrFail($id);

        $data = $request->validate([
            'missing_reason' => ['nullable', 'string', 'max:255', 'required_without:photo'],
            'photo' => ['nullable', 'file', 'mimetypes:image/jpeg,image/png', 'max:5120'],
            'clip' => ['nullable', 'file', 'mimetypes:video/mp4', 'max:51200'],
        ]);

        $disk = Storage::disk(config('biometric.disk', 'local'));
        $dir = 'biometric/'.$punch->company_id.'/'.Carbon::parse($punch->punched_at)->format('Y-m');

        foreach (['photo' => 'jpg', 'clip' => 'mp4'] as $field => $ext) {
            if ($file = $request->file($field)) {
                $old = $punch->{$field.'_path'};
                $punch->{$field.'_path'} = $disk->putFileAs($dir, $file, $punch->id.'.'.$ext);
                if ($old && $old !== $punch->{$field.'_path'}) {
                    $disk->delete($old);
                }
            }
        }

        $punch->media_missing_reason = $request->file('photo') ? null : ($data['missing_reason'] ?? null);
        $punch->media_received_at = now();
        $punch->save();

        return response()->json(['ok' => true]);
    }
}
