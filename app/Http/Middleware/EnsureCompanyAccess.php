<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EnsureCompanyAccess
{
    public function handle(Request $request, Closure $next, ?string $paramName = 'companyId')
    {
        $companyId = $request->route($paramName);

        if (! $companyId) {
            throw new NotFoundHttpException('Company not specified.');
        }

        $company = Company::query()->whereKey($companyId)->first();

        if (! $company) {
            throw new NotFoundHttpException('Company not found.');
        }

        $user = $request->user();

        if (! $user) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        $isSuperAdmin = $user->role === 'super_admin';

        if (! $isSuperAdmin && ! $user->hasCompanyAccess($company->id)) {
            throw new AccessDeniedHttpException('You do not have access to this company.');
        }

        app()->instance('currentCompany', $company);
        config(['app.current_company_id' => $company->id]);

        setPermissionsTeamId($company->id);

        return $next($request);
    }
}
