<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Packrs office pin, so the geofence is live without anybody having to
 * copy coordinates out of Google Maps.
 *
 * Narrow on purpose. This install carries vendor-portal companies alongside
 * the courier's own books, and a Kathmandu office pin on a vendor's company
 * would geofence their people to an office they have never been to. So it
 * touches only companies that
 *
 *   - have no pin of their own yet, so nothing anybody set is overwritten;
 *   - are not a vendor portal, matching Company::isVendorPortal(); and
 *   - actually have office staff, since a pin means nothing without them.
 *
 * Reversible, and only for the rows it set: down() clears the pin where it
 * still matches these coordinates exactly, and leaves a moved office alone.
 */
return new class extends Migration
{
    private const LAT = 27.718339;

    private const LNG = 85.337424;

    public function up(): void
    {
        $companies = $this->targets();

        if ($companies->isEmpty()) {
            return;
        }

        DB::table('companies')
            ->whereIn('id', $companies)
            ->update([
                'office_lat' => self::LAT,
                'office_lng' => self::LNG,
            ]);
    }

    public function down(): void
    {
        DB::table('companies')
            ->where('office_lat', self::LAT)
            ->where('office_lng', self::LNG)
            ->update(['office_lat' => null, 'office_lng' => null]);
    }

    /** Companies this pin plausibly belongs to. */
    private function targets()
    {
        $vendorPortals = DB::table('vendors')
            ->whereNotNull('portal_company_id')
            ->distinct()
            ->pluck('portal_company_id');

        $withOfficeStaff = DB::table('staff')
            ->where('requires_office_checkin', true)
            ->distinct()
            ->pluck('company_id');

        return DB::table('companies')
            ->whereNull('office_lat')
            ->whereIn('id', $withOfficeStaff)
            ->whereNotIn('id', $vendorPortals->isEmpty() ? [''] : $vendorPortals)
            ->pluck('id');
    }
};
