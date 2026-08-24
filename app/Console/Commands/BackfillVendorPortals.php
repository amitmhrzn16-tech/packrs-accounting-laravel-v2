<?php

namespace App\Console\Commands;

use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use App\Services\Vendors\ExchangeOrderMirror;
use App\Services\Vendors\VendorPortalService;
use Illuminate\Console\Command;

/**
 * Replays courier history into vendor portals.
 *
 * The mirrors are observer-driven, so they only ever see a record being saved.
 * Anything that happened before a portal existed — or before the mirrors were
 * built — never reached the vendor's side. This walks the history and puts it
 * there.
 *
 * Safe to re-run: every mirror is an updateOrCreate keyed on the courier's own
 * document, so a second pass rewrites rather than duplicates.
 *
 *   php artisan vendors:backfill-portals
 *   php artisan vendors:backfill-portals --vendor=<uuid>
 */
class BackfillVendorPortals extends Command
{
    protected $signature = 'vendors:backfill-portals
        {--vendor= : Restrict to one vendor id}
        {--tidy-modules : Also switch off every courier-only module and rename the suppliers list}';

    protected $description = 'Copy existing COD cashouts and verified exchange orders into vendor portals, and hide courier-only modules';

    public function handle(
        CashoutMirror $cashouts,
        ExchangeOrderMirror $exchanges,
        VendorPortalService $portals,
    ): int {
        $vendors = Vendor::withoutGlobalScopes()
            ->whereNotNull('portal_company_id')
            ->when($this->option('vendor'), fn ($q, $id) => $q->where('id', $id))
            ->get();

        if ($vendors->isEmpty()) {
            $this->warn('No vendors with a portal.');

            return self::SUCCESS;
        }

        foreach ($vendors as $vendor) {
            $cashoutCount = $cashouts->backfillFor($vendor);
            $exchangeCount = $exchanges->backfillFor($vendor);

            $company = $vendor->portalCompany()->first();

            // Portals attached (rather than provisioned), and any provisioned
            // before a module joined the courier-only list, still carry it.
            $hidden = $company ? $portals->hideCourierOnlyModules($company) : [];

            // Opt-in, because it cannot tell a portal this app provisioned from
            // a company somebody already runs and later attached. Switching off
            // HR on the second kind would take away something a real business
            // is using — so the operator asks for it rather than a scheduled
            // backfill deciding.
            if ($company && $this->option('tidy-modules')) {
                $hidden = array_merge($hidden, $portals->tidyPortalForVendorUse($company));
            }

            $this->line(sprintf(
                '[%s] %d cashout(s), %d verified exchange(s)%s',
                $vendor->name,
                $cashoutCount,
                $exchangeCount,
                $hidden ? ', hid '.implode(', ', $hidden) : '',
            ));
        }

        return self::SUCCESS;
    }
}
