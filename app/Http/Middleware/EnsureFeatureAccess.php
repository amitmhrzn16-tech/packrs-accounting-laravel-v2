<?php

namespace App\Http\Middleware;

use App\Models\CompanyModule;
use App\Support\CompanyFeature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gate a route by a per-user CompanyFeature grant.
 *
 *   Route::delete(...)->middleware('feature:staff:delete');
 *   Route::post(...)->middleware('feature:vendors:add');
 *   Route::get(...)->middleware('feature:reports:view');
 *
 * Must run AFTER `company.access` so the current user and companyId are known.
 * If no explicit action is supplied, it is inferred from the HTTP method:
 * GET→view, POST→add, PUT/PATCH→edit, DELETE→delete.
 *
 * A route two pages share names both, `feature:staff|delivery_areas,view`, and
 * opens to somebody holding either one that is switched on.
 *
 * Two independent gates, checked in this order:
 *
 *  1. Company-level — is the module switched on for this company at all
 *     (Settings → Modules)? Nobody bypasses this, super_admin included: a
 *     module the company has turned off doesn't exist for anyone. Answers 404
 *     to match the `module:` middleware, so a disabled module is indistinct
 *     from one that was never built.
 *  2. Per-user — does this user hold the grant? super_admin bypasses.
 */
class EnsureFeatureAccess
{
    public function handle(Request $request, Closure $next, string $moduleKey, ?string $action = null)
    {
        $user = $request->user();
        if (! $user) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        $companyId = $request->route('companyId');
        if (! $companyId) {
            throw new AccessDeniedHttpException('Company context missing.');
        }

        $on = array_filter(explode('|', $moduleKey), self::moduleEnabledForCompany(...));
        if ($on === []) {
            throw new NotFoundHttpException("The '{$moduleKey}' module is not enabled for this company.");
        }

        $action ??= self::inferAction($request->getMethod());

        foreach ($on as $module) {
            if ($user->hasFeatureAccess($companyId, $module, $action)) {
                return $next($request);
            }
        }

        throw new AccessDeniedHttpException(
            "You do not have permission to {$action} in the {$moduleKey} module."
        );
    }

    /**
     * Features with no company-level toggle (dashboard, settings, and anything
     * not in the module registry) are always considered on — only keys that
     * appear in Settings → Modules can be switched off. A page that lives under
     * another module (CompanyFeature::PAGES) follows that module's switch.
     *
     * Public because the MCP connector asks the same question outside the HTTP
     * middleware stack, and a second copy of this rule would drift from it the
     * first time a module was added — in the direction of showing too much.
     */
    public static function moduleEnabledForCompany(string $moduleKey): bool
    {
        $moduleKey = CompanyFeature::switchFor($moduleKey);

        if (! in_array($moduleKey, CompanyModule::OPT_OUT_MODULES, true)) {
            return true;
        }

        if (! app()->bound('currentCompany')) {
            return true;
        }

        return app('currentCompany')->hasModule($moduleKey);
    }

    private static function inferAction(string $method): string
    {
        return match (strtoupper($method)) {
            'GET', 'HEAD', 'OPTIONS' => 'view',
            'POST' => 'add',
            'PUT', 'PATCH' => 'edit',
            'DELETE' => 'delete',
            default => 'view',
        };
    }
}
