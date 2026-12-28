<?php

namespace App\Support;

use App\Models\Company;
use App\Models\DmsSyncConfig;
use App\Services\Dms\Invoices\CashoutsFromInvoices;

/** The one company the marketing site works with. */
final class MarketingCompany
{
    /** The company set for marketing, or the only one whose DMS connection is the courier's own. */
    public static function find(): ?Company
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
