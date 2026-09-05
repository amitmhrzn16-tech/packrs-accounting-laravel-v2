<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The packages path is pointing at the Deliveries report again.
 *
 * 2026_09_04_000001 cleared it when the package fetch moved to All Packages.
 * The settings form shows the stored value and writes back what it is showing,
 * so saving the connection afterwards put the old path straight back.
 *
 * The two reports are not interchangeable. Everything the fetch sends —
 * `payment_status`, `package_status[]`, `match_with`, `vendor` — belongs to All
 * Packages' search form, and Deliveries neither offers those filters nor lays
 * its columns out the same way.
 *
 * Aimed at Deliveries the query still returns rows, which is what made this so
 * hard to see. The filters are ignored, the header row does not carry the names
 * the column resolver looks for, and it falls back to fixed positions belonging
 * to a different table — so 48 packages came back with their "vendor" read out
 * of the customer address column:
 *
 *     ganesh mandir, dhapakhel, lalitpur, selah house tahachal,
 *     british embassy, chabahil, dhulikhel chowk, pokhara lekhnath …
 *
 * matched against a shop name, matching nothing, and reported as an empty
 * report. ScrapingDmsClient now declines this path as well, so a future save
 * cannot reintroduce it; this clears what is stored today.
 */
return new class extends Migration
{
    private const DELIVERIES_PATHS = [
        '/dmsadmin/package/deliveries',
        'dmsadmin/package/deliveries',
        '/dmsadmin/package/deliveries/',
    ];

    public function up(): void
    {
        DB::table('dms_sync_configs')
            ->whereIn('dms_packages_path', self::DELIVERIES_PATHS)
            ->update(['dms_packages_path' => null]);
    }

    public function down(): void
    {
        // Not put back. Restoring a path that reads the wrong report and
        // silently mislabels its columns would undo the fix.
    }
};
