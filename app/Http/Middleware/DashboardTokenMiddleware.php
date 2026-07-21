<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksAllowedIps;
use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates Master Dashboard snapshot requests using a static shared secret
 * AND binds the current company so global BelongsToCompany scopes apply.
 *
 * The dashboard either:
 *  - sends ?company_id=… in the URL, OR
 *  - the default company is taken from DASHBOARD_DEFAULT_COMPANY_ID env.
 */
class DashboardTokenMiddleware
{
    use ChecksAllowedIps;

    public function handle(Request $request, Closure $next): Response
    {
        $this->enforceIpAllowlist($request, config('app.dashboard_allowed_ips'), 'Dashboard');

        $expected = (string) config('app.dashboard_token');
        $got = (string) ($request->bearerToken() ?? '');

        if ($expected === '' || $got === '' || ! hash_equals($expected, $got)) {
            abort(401, 'Unauthorized');
        }

        $companyId = $request->query('company_id')
            ?: config('app.dashboard_default_company_id')
            ?: env('DASHBOARD_DEFAULT_COMPANY_ID');

        if (! $companyId) {
            abort(400, 'company_id required (pass ?company_id=... or set DASHBOARD_DEFAULT_COMPANY_ID)');
        }

        $company = Company::find($companyId);
        if (! $company) {
            abort(404, "Company {$companyId} not found");
        }

        app()->instance('currentCompany', $company);

        return $next($request);
    }
}
