<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The package fetch reads All Packages now, not the Deliveries report.
 *
 * Deliveries lists what has already arrived. A parcel still in transit carries
 * COD that has not been collected yet, and on that report it does not exist —
 * so the sync could see money owed to a vendor only after it had been settled,
 * and never the money still in flight.
 *
 * All Packages is the same rows plus the ones still moving, and it is the only
 * one of the two that filters by vendor, which a vendor-side connection needs
 * in order to see its own parcels rather than the whole courier's.
 *
 * Its search form, read off the live panel rather than guessed:
 *
 *     vendor           numeric id from the panel's own list
 *     payment_status   1 Already Paid, 2 Cash On Delivery
 *     package_status[] multi-select; 101 Delivered, 8 In Transit, …
 *     match_with       which date the range means: created, delivery_date_time
 *     from_date/to_date, page, limit
 *
 * A row still holding the deliveries path in `dms_packages_path` is emptied so
 * the model's default applies. A path somebody typed themselves is left alone —
 * the same rule the earlier path migrations used.
 */
return new class extends Migration
{
    private const DELIVERIES_PATHS = [
        '/dmsadmin/package/deliveries',
        'dmsadmin/package/deliveries',
    ];

    public function up(): void
    {
        DB::table('dms_sync_configs')
            ->whereIn('dms_packages_path', self::DELIVERIES_PATHS)
            ->update(['dms_packages_path' => null]);
    }

    public function down(): void
    {
        // Not put back. Restoring a path that cannot see a parcel until after
        // it has been delivered would undo the fix, and the column's null
        // simply means "the model decides", which it already did.
    }
};
