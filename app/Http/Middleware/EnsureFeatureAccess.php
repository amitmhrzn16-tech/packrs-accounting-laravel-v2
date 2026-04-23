<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Gate a route by a per-user CompanyFeature grant.
 *
 *   Route::delete(...)->middleware('feature:staff:delete');
 *   Route::post(...)->middleware('feature:vendors:add');
 *   Route::get(...)->middleware('feature:reports:view');
 *
 * Must run AFTER `company.access` so the current user and companyId are known.
 * super_admin always bypasses. If no explicit action is supplied, it is inferred
 * from the HTTP method: GET→view, POST→add, PUT/PATCH→edit, DELETE→delete.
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

        $action ??= self::inferAction($request->getMethod());

        if (! $user->hasFeatureAccess($companyId, $moduleKey, $action)) {
            throw new AccessDeniedHttpException(
                "You do not have permission to {$action} in the {$moduleKey} module."
            );
        }

        return $next($request);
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
