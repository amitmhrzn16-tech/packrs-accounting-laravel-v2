<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Soft-gates routes by per-company module subscription. Apply via:
 *   ->middleware('module:ar')
 *
 * Must run AFTER `company.access` so that `currentCompany` is bound.
 */
class EnsureModuleEnabled
{
    public function handle(Request $request, Closure $next, string $moduleKey)
    {
        if (! app()->bound('currentCompany')) {
            throw new NotFoundHttpException('Company context missing.');
        }

        /** @var Company $company */
        $company = app('currentCompany');

        if (! $company->hasModule($moduleKey)) {
            throw new NotFoundHttpException("The '{$moduleKey}' module is not enabled for this company.");
        }

        return $next($request);
    }
}
