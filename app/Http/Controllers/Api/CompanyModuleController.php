<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CompanyModule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CompanyModuleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || (! $user->isAdmin() && ! $user->can('settings.module.view'))) {
            abort(403);
        }

        $company = app('currentCompany');

        $existing = CompanyModule::query()
            ->where('company_id', $company->id)
            ->get()
            ->keyBy('module_key');

        // ->get() rather than [$key]: sidebar features have no row until someone
        // toggles them, and Collection's offsetGet raises on a missing key.
        $modules = collect(CompanyModule::allKeys())->map(function (string $key) use ($existing) {
            $row = $existing->get($key);

            return [
                'key' => $key,
                'is_core' => in_array($key, CompanyModule::CORE_MODULES, true),
                // Mirrors Company::hasModule(): core always on, sidebar features
                // on unless explicitly disabled, accounting modules off by default.
                'enabled' => match (true) {
                    in_array($key, CompanyModule::CORE_MODULES, true) => true,
                    in_array($key, CompanyModule::OPT_OUT_MODULES, true) => $row?->enabled ?? true,
                    default => $row?->enabled ?? false,
                },
                'enabled_at' => $row?->enabled_at,
                'settings' => $row?->settings,
            ];
        });

        return response()->json([
            'data' => $modules->values(),
        ]);
    }

    public function update(Request $request, string $companyId, string $moduleKey): JsonResponse
    {
        $user = $request->user();
        if (! $user || (! $user->isAdmin() && ! $user->can('settings.module.toggle'))) {
            abort(403);
        }

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'settings' => ['nullable', 'array'],
        ]);

        if (! in_array($moduleKey, CompanyModule::allKeys(), true)) {
            return response()->json(['error' => "Unknown module '{$moduleKey}'."], 422);
        }

        if (in_array($moduleKey, CompanyModule::CORE_MODULES, true) && ! $data['enabled']) {
            return response()->json(['error' => "Core module '{$moduleKey}' cannot be disabled."], 422);
        }

        $company = app('currentCompany');

        $module = CompanyModule::updateOrCreate(
            ['company_id' => $company->id, 'module_key' => $moduleKey],
            [
                'enabled' => $data['enabled'],
                'enabled_at' => $data['enabled'] ? now() : null,
                'enabled_by' => $data['enabled'] ? $request->user()?->id : null,
                'settings' => $data['settings'] ?? null,
            ],
        );

        return response()->json($module);
    }
}
