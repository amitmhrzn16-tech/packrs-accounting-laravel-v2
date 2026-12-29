<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyRole;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\User;
use App\Support\CompanyFeature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CompanyUserController extends Controller
{
    private function availableRoleKeys(string $companyId): array
    {
        return CompanyRole::where('company_id', $companyId)
            ->orderBy('label')
            ->pluck('key')
            ->all();
    }

    private function ensureSuperAdmin(Request $request): void
    {
        if ($request->user()?->role !== 'super_admin') {
            abort(403, 'Only super admins can manage company permissions.');
        }
    }

    public function index(Request $request, string $companyId): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $rows = CompanyUser::query()
            ->where('company_id', $companyId)
            ->with(['user:id,name,email,role'])
            ->get();

        $grants = CompanyUserModule::query()
            ->where('company_id', $companyId)
            ->get()
            ->groupBy('user_id');

        $data = $rows->map(function (CompanyUser $cu) use ($grants) {
            return [
                'user_id' => $cu->user_id,
                'name' => $cu->user?->name,
                'email' => $cu->user?->email,
                'global_role' => $cu->user?->role,
                'role' => $cu->role,
                'modules' => $this->collapseGrants($grants->get($cu->user_id, collect())),
            ];
        })->values();

        $roles = CompanyRole::where('company_id', $companyId)
            ->orderBy('is_system', 'desc')
            ->orderBy('label')
            ->get(['key', 'label', 'is_system']);

        return response()->json([
            'data' => $data,
            'available_roles' => $roles->pluck('key'),
            'role_details' => $roles,
            'available_modules' => CompanyFeature::GRANTABLE,
            'core_modules' => CompanyFeature::ALWAYS_ON,
            'module_labels' => CompanyFeature::LABELS,
            'available_actions' => CompanyFeature::ACTIONS,
            // Actions that exist on one module only, so the screen can offer
            // Verify against Expense Vouchers and nowhere else.
            'module_extra_actions' => CompanyFeature::MODULE_EXTRA_ACTIONS,
            // Pages listed under the module they belong to, with fewer actions.
            'module_pages' => CompanyFeature::PAGES,
            'role_actions' => CompanyFeature::ROLE_ACTIONS,
        ]);
    }

    public function myFeatures(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            abort(401);
        }

        if ($user->role === 'super_admin') {
            $all = [];
            foreach (CompanyFeature::all() as $m) {
                $all[$m] = CompanyFeature::actionsFor($m);
            }
            foreach (CompanyModule::ADMIN_MODULES as $m) {
                $all[$m] = CompanyFeature::actionsFor($m);
            }

            return response()->json([
                'modules' => $this->stripDisabledModules($all, $companyId),
                'is_super_admin' => true,
                'company_role' => 'company_admin',
            ]);
        }

        $grants = CompanyUserModule::where('company_id', $companyId)
            ->where('user_id', $user->id)
            ->get();

        $modules = $this->collapseGrants($grants);

        // Clamp to the role's allowed actions. A historic seed migration granted
        // all 6 actions to every existing member, so without this clamp a viewer
        // would still see edit/delete in their effective permissions.
        $cu = CompanyUser::where('company_id', $companyId)
            ->where('user_id', $user->id)
            ->first();
        if ($cu) {
            foreach ($modules as $key => $actions) {
                $allowed = CompanyFeature::actionsForRoleOnModule($cu->role, $key);
                $modules[$key] = array_values(array_intersect($actions, $allowed));
                if (empty($modules[$key])) {
                    unset($modules[$key]);
                }
            }
        }

        // Complaints / audit log / deleted entries are grantable per user like
        // anything else, but a company_admin also gets them unconditionally.
        // That's what makes adding them to GRANTABLE safe: an admin with no
        // explicit grant row keeps them instead of silently losing the pages
        // the moment they became grant-driven. Added here so the company
        // toggle below can still take them away.
        if ($cu && $cu->role === 'company_admin') {
            foreach (CompanyModule::ADMIN_MODULES as $m) {
                $modules[$m] = CompanyFeature::actionsFor($m);
            }
        }

        $modules = $this->stripDisabledModules($modules, $companyId);

        foreach (CompanyFeature::ALWAYS_ON as $m) {
            $modules[$m] = CompanyFeature::ACTIONS;
        }

        return response()->json([
            'modules' => $modules,
            'is_super_admin' => false,
            // The role *in this company*, which is what decides whether they may
            // approve here. The client had only the global `users.role`, and a
            // vendor's portal login is deliberately `viewer` there — so it
            // disabled the approve button for the admin of those books, and the
            // backend fix alone could not be reached.
            'company_role' => $cu?->role,
        ]);
    }

    /**
     * Drop features the company has switched off in Settings → Modules. The
     * sidebar renders straight off this payload, so a disabled module vanishes
     * for everyone — super admins included, matching EnsureFeatureAccess.
     *
     * Defers to Company::hasModule() so both defaults are honoured: sidebar
     * features are opt-out, accounting modules (fixed_assets is both a module
     * and a sidebar link) are opt-in. Without the latter, a company with
     * fixed_assets off would still show an Assets link that 404s.
     *
     * Applied before the ALWAYS_ON keys are added back, so dashboard/settings
     * survive regardless and nobody can lock themselves out of the tab that
     * turns modules back on.
     */
    private function stripDisabledModules(array $modules, string $companyId): array
    {
        $toggleable = array_filter(
            array_keys($modules),
            fn (string $key) => in_array(CompanyFeature::switchFor($key), CompanyModule::OPTIONAL_MODULES, true),
        );
        if (empty($toggleable)) {
            return $modules;
        }

        $company = app()->bound('currentCompany')
            ? app('currentCompany')
            : Company::find($companyId);

        if (! $company) {
            return $modules;
        }

        foreach ($toggleable as $key) {
            if (! $company->hasModule(CompanyFeature::switchFor($key))) {
                unset($modules[$key]);
            }
        }

        return $modules;
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $roles = $this->availableRoleKeys($companyId);
        $data = $request->validate([
            'user_id' => ['required', 'string', 'exists:users,id'],
            'role' => ['required', 'string', 'in:'.implode(',', $roles)],
            'modules' => ['array'],
        ]);

        if (CompanyUser::where('company_id', $companyId)->where('user_id', $data['user_id'])->exists()) {
            return response()->json(['message' => 'User already belongs to this company.'], 422);
        }

        $modules = $this->sanitizeGrants($data['modules'] ?? [], $data['role']);

        DB::transaction(function () use ($companyId, $data, $modules, $request) {
            CompanyUser::create([
                'company_id' => $companyId,
                'user_id' => $data['user_id'],
                'role' => $data['role'],
            ]);

            $this->writeGrants($companyId, $data['user_id'], $modules, $request->user()?->id);
        });

        return response()->json(['message' => 'User added to company.'], 201);
    }

    public function update(Request $request, string $companyId, string $userId): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $roles = $this->availableRoleKeys($companyId);
        $data = $request->validate([
            'role' => ['required', 'string', 'in:'.implode(',', $roles)],
            'modules' => ['array'],
        ]);

        $cu = CompanyUser::where('company_id', $companyId)
            ->where('user_id', $userId)
            ->firstOrFail();

        $modules = $this->sanitizeGrants($data['modules'] ?? [], $data['role']);

        DB::transaction(function () use ($companyId, $userId, $data, $modules, $cu, $request) {
            $cu->update(['role' => $data['role']]);

            CompanyUserModule::where('company_id', $companyId)
                ->where('user_id', $userId)
                ->delete();

            $this->writeGrants($companyId, $userId, $modules, $request->user()?->id);
        });

        return response()->json(['message' => 'Permissions updated.']);
    }

    public function destroy(Request $request, string $companyId, string $userId): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        DB::transaction(function () use ($companyId, $userId) {
            CompanyUserModule::where('company_id', $companyId)
                ->where('user_id', $userId)
                ->delete();

            CompanyUser::where('company_id', $companyId)
                ->where('user_id', $userId)
                ->delete();
        });

        return response()->json(['message' => 'User removed from company.']);
    }

    /**
     * Grant the role's default module bundle to an existing company user.
     * Additive — existing grants on other modules are preserved. For each
     * default module, every action the role is allowed to hold is granted.
     */
    public function applyRoleDefaults(Request $request, string $companyId, string $userId): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $cu = CompanyUser::where('company_id', $companyId)
            ->where('user_id', $userId)
            ->firstOrFail();

        $defaults = CompanyFeature::ROLE_DEFAULT_MODULES[$cu->role] ?? null;
        if (! $defaults) {
            return response()->json([
                'message' => "No default module bundle is configured for role '{$cu->role}'.",
            ], 422);
        }

        $modules = [];
        foreach ($defaults as $key) {
            if (! in_array($key, CompanyFeature::GRANTABLE, true)) {
                continue;
            }
            $modules[$key] = CompanyFeature::actionsForRoleOnModule($cu->role, $key);
        }

        $granted = 0;
        DB::transaction(function () use ($companyId, $userId, $modules, $request, &$granted) {
            $now = now();
            foreach ($modules as $key => $actions) {
                foreach ($actions as $action) {
                    $existed = CompanyUserModule::where('company_id', $companyId)
                        ->where('user_id', $userId)
                        ->where('module_key', $key)
                        ->where('action', $action)
                        ->exists();
                    if ($existed) {
                        continue;
                    }

                    CompanyUserModule::create([
                        'company_id' => $companyId,
                        'user_id' => $userId,
                        'module_key' => $key,
                        'action' => $action,
                        'granted_by' => $request->user()?->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $granted++;
                }
            }
        });

        return response()->json([
            'message' => "Granted {$granted} new permission(s) from the {$cu->role} default bundle.",
            'granted' => $granted,
            'modules' => array_keys($modules),
        ]);
    }

    public function candidates(Request $request, string $companyId): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $existing = CompanyUser::where('company_id', $companyId)->pluck('user_id');

        $users = User::query()
            ->whereNotIn('id', $existing)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role']);

        return response()->json(['data' => $users]);
    }

    /** @param Collection<CompanyUserModule> $grants */
    private function collapseGrants($grants): array
    {
        $out = [];
        foreach ($grants as $g) {
            $out[$g->module_key] ??= [];
            if (! in_array($g->action, $out[$g->module_key], true)) {
                $out[$g->module_key][] = $g->action;
            }
        }

        return $out;
    }

    /**
     * Returns [moduleKey => [action, ...]] filtered to known keys/actions and
     * clamped to the actions the role is allowed to hold. Anything outside the
     * role's permitted set is dropped silently — the contract is "the role
     * caps the grants", not "the request fails on overreach".
     */
    private function sanitizeGrants(array $requested, string $role): array
    {
        $allowedForRole = CompanyFeature::actionsForRole($role);

        $out = [];
        foreach ($requested as $module => $actions) {
            if (! is_string($module) || ! in_array($module, CompanyFeature::GRANTABLE, true)) {
                continue;
            }
            if (! is_array($actions)) {
                continue;
            }

            // Checked against this module's own action list, so `verify` is
            // accepted on expense vouchers and silently dropped everywhere else
            // rather than becoming a grant row nothing ever reads.
            $allowedHere = CompanyFeature::actionsFor($module);

            $clean = array_values(array_unique(array_filter(
                $actions,
                fn ($a) => is_string($a)
                    && in_array($a, $allowedHere, true)
                    && in_array($a, $allowedForRole, true)
            )));

            if (! empty($clean)) {
                $out[$module] = $clean;
            }
        }

        return $out;
    }

    private function writeGrants(string $companyId, string $userId, array $modules, ?string $grantedBy): void
    {
        $rows = [];
        $now = now();
        foreach ($modules as $module => $actions) {
            foreach ($actions as $action) {
                $rows[] = [
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'module_key' => $module,
                    'action' => $action,
                    'granted_by' => $grantedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        if (! empty($rows)) {
            CompanyUserModule::insert($rows);
        }
    }
}
