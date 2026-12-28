<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksAllowedIps;
use App\Support\MarketingCompany;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For two things the marketing site asks: the vendors' figures, which are only
 * read, and new vendors, which are made only while a company admin has that on.
 *
 * The two sites share a secret already: this one sends its cash-outs to
 * marketing with MARKETING_SYNC_SECRET. Marketing may use the same one here, so
 * nobody has to set a second key. MARKETING_API_TOKEN works as before. The
 * secret opens the courier's own company and no other.
 */
class MarketingSiteMiddleware
{
    use ChecksAllowedIps;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = trim((string) config('app.marketing_sync_secret'));
        $got = (string) ($request->bearerToken() ?? '');
        if ($secret === '' || $got === '' || ! hash_equals($secret, $got)) {
            return app(MarketingApiTokenMiddleware::class)->handle($request, $next);
        }

        $this->enforceIpAllowlist($request, config('app.marketing_api_allowed_ips'), 'Marketing API');
        $company = MarketingCompany::find();
        abort_if($company === null, 400, 'No single courier company is connected to the DMS.');
        app()->instance('currentCompany', $company);

        return $next($request);
    }
}
