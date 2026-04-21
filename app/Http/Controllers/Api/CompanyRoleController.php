<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CompanyRole;
use App\Models\CompanyUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CompanyRoleController extends Controller
{
    private function ensureSuperAdmin(Request $request): void
    {
        if ($request->user()?->role !== 'super_admin') {
            abort(403, 'Only super admins can manage roles.');
        }
    }

    public function index(Request $request, string $companyId): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $roles = CompanyRole::where('company_id', $companyId)
            ->orderBy('is_system', 'desc')
            ->orderBy('label')
            ->get();

        return response()->json(['data' => $roles]);
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $data = $request->validate([
            'label' => ['required', 'string', 'max:100'],
        ]);

        $base = Str::slug($data['label'], '_');
        if ($base === '') {
            return response()->json(['message' => 'Invalid label'], 422);
        }

        $key = $base;
        $suffix = 1;
        while (CompanyRole::where('company_id', $companyId)->where('key', $key)->exists()) {
            $key = $base . '_' . (++$suffix);
        }

        $role = CompanyRole::create([
            'company_id' => $companyId,
            'key' => $key,
            'label' => $data['label'],
            'is_system' => false,
        ]);

        return response()->json($role, 201);
    }

    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $role = CompanyRole::where('company_id', $companyId)->findOrFail($id);

        if ($role->is_system) {
            return response()->json(['message' => 'System roles cannot be renamed.'], 422);
        }

        $data = $request->validate([
            'label' => ['required', 'string', 'max:100'],
        ]);

        $role->update(['label' => $data['label']]);

        return response()->json($role);
    }

    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $role = CompanyRole::where('company_id', $companyId)->findOrFail($id);

        if ($role->is_system) {
            return response()->json(['message' => 'System roles cannot be deleted.'], 422);
        }

        $inUse = CompanyUser::where('company_id', $companyId)
            ->where('role', $role->key)
            ->exists();

        if ($inUse) {
            return response()->json(['message' => 'Role is assigned to users — reassign them first.'], 422);
        }

        $role->delete();
        return response()->json(['message' => 'Deleted']);
    }
}
