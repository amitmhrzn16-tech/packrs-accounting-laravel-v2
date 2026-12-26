<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksAllowedIps;
use App\Models\Company;
use App\Models\DmsSyncConfig;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For the vendors' figures only, which are read and never written.
 *
 * The two sites share a secret already: this one sends its cash-outs to
 * marketing with MARKETING_SYNC_SECRET. Marketing may ask for the figures with
 * the same one, so nobody has to set a second key. MARKETING_API_TOKEN works
 * as before. The secret opens the courier's own company and no other.
 */
class MarketingFiguresMiddleware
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
        $company = $this->courier();
        abort_if($company === null, 400, 'No single courier company is connected to the DMS.');
        app()->instance('currentCompany', $company);

        return $next($request);
    }

    /** The company set for marketing, or the only one whose DMS connection is the courier's own. */
    private function courier(): ?Company
    {
        if ($set = config('app.marketing_api_default_company_id')) {
            return Company::find($set);
        }
        $couriers = DmsSyncConfig::query()->get()->filter(fn (DmsSyncConfig $c) => CashoutsFromInvoices::courierConfig($c->company_id) !== null);
        $on = $couriers->where('sync_enabled', true);
        $one = $on->count() === 1 ? $on->first() : ($couriers->count() === 1 ? $couriers->first() : null);

        return $one ? Company::find($one->company_id) : null;
    }
}
