<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `/dmsadmin/vendor/lists` is not a route. It never was.
 *
 * The same mistake as the `/api/login` default 2026_09_01_000003 removed, one
 * field over: a path written down as a plausible guess and then treated as
 * fact. Vendor discovery asked the panel for it and got
 *
 *     DMS vendor list failed: HTTP 404 from GET
 *     https://dms.packrscourier.com.np/dmsadmin/vendor/lists
 *
 * whose closing advice — "Check the vendors path" — sends the operator to
 * correct a field that has no correct value.
 *
 * Probed against the live panel: `/dmsadmin/vendor/lists`, `/dmsadmin/vendor`,
 * `/dmsadmin/vendors`, `/dmsadmin/merchant/lists` and `/dmsadmin/report/vendor`
 * are hard 404s, while `/dmsadmin/dashboard` and `/dmsadmin/package/deliveries`
 * answer 302 to the login form. The panel publishes no vendor list at all, so
 * the model no longer supplies one and ScrapingDmsClient keeps deriving vendors
 * from the packages it can see.
 *
 * Two repairs, because the 404 needed both halves to happen:
 *
 *  1. Rows literally holding the dead route are emptied. Nothing typed it on
 *     purpose — it was the default made concrete, and VendorPortalService
 *     copies the courier's paths into every portal it provisions, so one bad
 *     row seeded the rest.
 *
 *  2. Rows pointed at the panel but marked `driver = api` are set to `scrape`.
 *     The JSON client cannot read an HTML login form, so that pairing only ever
 *     produced 404s — and it is how a connection reached the vendor endpoint at
 *     all: the scraper never requests one. DmsClientFactory now refuses the
 *     pairing at read time as well; this makes the stored row say the same
 *     thing, so the connection screen stops reporting a transport it isn't
 *     using.
 */
return new class extends Migration
{
    /** The guessed vendor routes, in the spellings that reached the database. */
    private const DEAD_VENDOR_PATHS = [
        '/dmsadmin/vendor/lists', 'dmsadmin/vendor/lists',
        '/dmsadmin/vendor/list', 'dmsadmin/vendor/list',
        '/dmsadmin/vendors', 'dmsadmin/vendors',
    ];

    public function up(): void
    {
        DB::table('dms_sync_configs')
            ->whereIn('dms_vendors_path', self::DEAD_VENDOR_PATHS)
            ->update(['dms_vendors_path' => null]);

        // Read back rather than done in SQL: the panel prefix may sit in either
        // the base URL or the login path, and deciding needs both columns of
        // the row. There are tens of these, not millions.
        foreach (DB::table('dms_sync_configs')->get(['id', 'dms_base_url', 'dms_login_path', 'driver']) as $row) {
            if ($row->driver !== 'api') {
                continue;
            }

            // Null means the model's default, which is the panel's login form.
            $login = '/'.ltrim((string) ($row->dms_login_path ?: '/dmsadmin/login'), '/');
            $url = strtolower(rtrim((string) $row->dms_base_url, '/').$login);

            if (! str_contains($url, '/dmsadmin/')) {
                continue;
            }

            DB::table('dms_sync_configs')->where('id', $row->id)->update(['driver' => 'scrape']);
        }
    }

    public function down(): void
    {
        // Neither half is put back. Restoring a 404 to undo a fix would break
        // working connections, and the driver a row now holds is the one that
        // can actually read it.
    }
};
