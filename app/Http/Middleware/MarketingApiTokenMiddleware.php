<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksAllowedIps;
use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates external Marketing-site API requests using a dedicated shared
 * secret AND binds the current company.
 *
 * Kept separate from DashboardTokenMiddleware so the marketing site has its own
 * revocable credential (MARKETING_API_TOKEN) independent of the Master
 * Dashboard. The caller either:
 *  - sends ?company_id=… in the URL, OR
 *  - the default company is taken from MARKETING_API_DEFAULT_COMPANY_ID env.
 */
class MarketingApiTokenMiddleware
{
    use ChecksAllowedIps;

    public function handle(Request $request, Closure $next): Response
    {
        $this->enforceIpAllowlist($request, config('app.marketing_api_allowed_ips'), 'Marketing API');

        $expected = (string) config('app.marketing_api_token');
        $got = (string) ($request->bearerToken() ?? '');

        if ($expected === '' || $got === '' || ! hash_equals($expected, $got)) {
            abort(401, 'Unauthorized');
        }

        $companyId = $request->query('company_id')
            ?: config('app.marketing_api_default_company_id')
            ?: env('MARKETING_API_DEFAULT_COMPANY_ID');

        if (! $companyId) {
            abort(400, 'company_id required (pass ?company_id=... or set MARKETING_API_DEFAULT_COMPANY_ID)');
        }

        $company = Company::find($companyId);
        if (! $company) {
            abort(404, "Company {$companyId} not found");
        }

        app()->instance('currentCompany', $company);

        return $next($request);
    }
}
