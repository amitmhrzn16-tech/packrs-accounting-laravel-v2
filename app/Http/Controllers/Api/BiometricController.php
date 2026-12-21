<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Models\BiometricPunch;
use App\Models\BiometricUser;
use App\Models\Staff;
use App\Services\Hr\FingerprintAttendance;
use App\Services\Hr\InactiveStaffAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * HR > Fingerprint Punches: devices and their tokens, linking fingerprint
 * users to staff, and the punch list with its photo and clip.
 */
class BiometricController extends Controller
{
    public function devices(string $companyId): JsonResponse
    {
        $devices = BiometricDevice::where('company_id', $companyId)
            ->whereNull('revoked_at')
            ->withCount(['users', 'punches'])
            ->orderBy('created_at')
            ->get();

        return response()->json(['data' => $devices]);
    }

    /** The plain token is returned here once and never stored. */
    public function storeDevice(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $token = 'bio_'.Str::random(48);

        $device = BiometricDevice::create([
            'company_id' => $companyId,
            'name' => $data['name'],
            'token_hash' => BiometricDevice::hashToken($token),
            'created_by' => $request->user()?->getKey(),
        ]);

        return response()->json(['data' => $device, 'token' => $token], 201);
    }

    public function revokeDevice(string $companyId, string $id): JsonResponse
    {
        $device = BiometricDevice::where('company_id', $companyId)->findOrFail($id);
        $device->forceFill(['revoked_at' => now()])->save();

        return response()->json(['ok' => true]);
    }

    public function users(string $companyId): JsonResponse
    {
        $counts = BiometricPunch::where('company_id', $companyId)
            ->select('device_id', 'device_user_id', DB::raw('count(*) as punches'), DB::raw('max(punched_at) as last_punch'))
            ->groupBy('device_id', 'device_user_id')
            ->get()
            ->keyBy(fn ($r) => $r->device_id.'|'.$r->device_user_id);

        $users = BiometricUser::with(['staff:id,name,position', 'device:id,name'])
            ->where('company_id', $companyId)
            ->whereHas('device', fn ($q) => $q->whereNull('revoked_at'))
            ->get()
            ->map(function (BiometricUser $u) use ($counts) {
                $c = $counts[$u->device_id.'|'.$u->device_user_id] ?? null;

                return $u->toArray() + [
                    'punches' => (int) ($c->punches ?? 0),
                    'last_punch' => $c->last_punch ?? null,
                ];
            })
            ->sortBy(fn ($u) => [$u['staff_id'] ? 1 : 0, (int) $u['device_user_id']])
            ->values();

        return response()->json(['data' => $users]);
    }

    /** Link (or unlink) a fingerprint user, and fill in attendance from punches already received. */
    public function linkUser(Request $request, string $companyId, string $id): JsonResponse
    {
        $data = $request->validate(['staff_id' => ['nullable', 'string']]);
        $user = BiometricUser::where('company_id', $companyId)->findOrFail($id);

        $staffId = $data['staff_id'] ?? null;
        if ($staffId && ! Staff::where('company_id', $companyId)->whereKey($staffId)->exists()) {
            return response()->json(['message' => 'That staff member is not in this company.'], 422);
        }

        $punches = BiometricPunch::where('device_id', $user->device_id)
            ->where('device_user_id', $user->device_user_id);
        $affected = (clone $punches)->get(['staff_id', 'punched_at'])
            ->flatMap(fn ($p) => [
                [$p->staff_id, $p->punched_at->toDateString()],
                [$staffId, $p->punched_at->toDateString()],
            ]);

        DB::transaction(function () use ($user, $staffId, $punches) {
            $user->update(['staff_id' => $staffId]);
            $punches->update(['staff_id' => $staffId]);
        });

        FingerprintAttendance::rebuildMany($affected);

        return response()->json(['data' => $user->fresh(['staff:id,name,position', 'device:id,name'])]);
    }

    public function punches(Request $request, string $companyId): JsonResponse
    {
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'staff_id' => ['nullable', 'string'],
            'unlinked' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
            'include_inactive' => ['nullable', 'boolean'],
        ]);

        $q = BiometricPunch::with(['staff:id,name', 'device:id,name'])->where('company_id', $companyId);
        // With the company setting on, punches of inactive staff and riders
        // drop out of the list. They are still stored, and asking for one
        // named person still shows them.
        if (empty($v['staff_id']) && empty($v['include_inactive'])
            && InactiveStaffAttendance::enabledFor($companyId)) {
            InactiveStaffAttendance::onlyActiveStaff($q, $companyId);
        }
        if (! empty($v['from'])) {
            $q->whereDateFrom('punched_at', $v['from']);
        }
        if (! empty($v['to'])) {
            $q->whereDateUpTo('punched_at', $v['to']);
        }
        if (! empty($v['staff_id'])) {
            $q->where('staff_id', $v['staff_id']);
        }
        if (! empty($v['unlinked'])) {
            $q->whereNull('staff_id');
        }

        $page = $q->orderByDesc('punched_at')->paginate((int) ($v['per_page'] ?? 50));

        $names = BiometricUser::where('company_id', $companyId)
            ->get(['device_id', 'device_user_id', 'name'])
            ->keyBy(fn ($u) => $u->device_id.'|'.$u->device_user_id);
        $page->getCollection()->transform(function (BiometricPunch $p) use ($names) {
            $p->setAttribute('device_user_name', $names[$p->device_id.'|'.$p->device_user_id]->name ?? null);

            return $p;
        });

        return response()->json($page);
    }

    public function photo(string $companyId, string $id): StreamedResponse
    {
        return $this->file($companyId, $id, 'photo_path', 'image/jpeg');
    }

    public function clip(string $companyId, string $id): StreamedResponse
    {
        return $this->file($companyId, $id, 'clip_path', 'video/mp4');
    }

    private function file(string $companyId, string $id, string $column, string $type): StreamedResponse
    {
        $punch = BiometricPunch::where('company_id', $companyId)->findOrFail($id);
        $disk = Storage::disk(config('biometric.disk', 'local'));
        abort_unless($punch->{$column} && $disk->exists($punch->{$column}), 404);

        return $disk->response($punch->{$column}, null, [
            'Content-Type' => $type,
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
