<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The DMS path defaults still described a JSON API the DMS has never had.
 *
 * `2026_07_28_000001_point_dms_paths_at_the_admin_panel` repointed every row
 * that existed then, but it left the COLUMN defaults alone — `/api/login` and
 * `/api/transactions`, guesses made before anyone had looked at the panel. The
 * columns are NOT NULL, so those defaults were not dormant: every config
 * created after that migration was born holding them again, including every
 * vendor portal provisioned since.
 *
 * The failure it produces is a 404 on the login page — the scraper fetching
 * `{base}/api/login` looking for a form — which reads as a wrong base URL and
 * sends people editing the one field that was right.
 *
 * So:
 *
 *  1. The columns become nullable and default to null. The model already
 *     carries the real defaults (DmsSyncConfig::loginPath/fetchPath), and one
 *     place deciding them means the next time the panel moves it is an edit
 *     there, not a schema change plus a data migration.
 *
 *  2. Rows still holding the guessed paths are emptied so that default applies.
 *     A path somebody deliberately customised is left alone, same rule the July
 *     migration used.
 *
 *  3. Base URLs that carry the panel prefix themselves are trimmed. With the
 *     paths corrected, `https://host/dmsadmin` + `/dmsadmin/login` resolves to
 *     `/dmsadmin/dmsadmin/login` — the same 404, one directory deeper. Only
 *     trimmed where the row's effective login path supplies the prefix, so a
 *     config genuinely rooted inside the panel is untouched.
 *
 * Verified against the live panel while writing this: `/dmsadmin/login` serves
 * the form with its `csrf_test_name`, `/dmsadmin/api/login` is a 404.
 */
return new class extends Migration
{
    /** Paths that were guesses at an API, never routes anybody observed. */
    private const GUESSED_LOGIN = ['/api/login', 'api/login'];

    private const GUESSED_FETCH = [
        '/api/deliveries', 'api/deliveries',
        '/api/transactions', 'api/transactions',
    ];

    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('dms_login_path')->nullable()->default(null)->change();
            $table->string('dms_fetch_path')->nullable()->default(null)->change();
        });

        DB::table('dms_sync_configs')
            ->whereIn('dms_login_path', self::GUESSED_LOGIN)
            ->update(['dms_login_path' => null]);

        DB::table('dms_sync_configs')
            ->whereIn('dms_fetch_path', self::GUESSED_FETCH)
            ->update(['dms_fetch_path' => null]);

        // The doubled prefix. Read back rather than done in SQL because the
        // decision needs both columns of the row, and there are tens of these,
        // not millions.
        foreach (DB::table('dms_sync_configs')->get(['id', 'dms_base_url', 'dms_login_path']) as $row) {
            $base = rtrim((string) $row->dms_base_url, '/');

            if ($base === '' || ! str_ends_with(strtolower($base), '/dmsadmin')) {
                continue;
            }

            // Null means the model's default, which starts with /dmsadmin.
            $login = strtolower('/'.ltrim((string) ($row->dms_login_path ?: '/dmsadmin/login'), '/'));

            if (! str_starts_with($login, '/dmsadmin')) {
                continue;
            }

            DB::table('dms_sync_configs')
                ->where('id', $row->id)
                ->update(['dms_base_url' => substr($base, 0, -strlen('/dmsadmin'))]);
        }
    }

    public function down(): void
    {
        // The base URLs are not put back: re-appending a prefix to a URL
        // somebody may since have corrected by hand would break a working
        // connection to undo a fix.
        DB::table('dms_sync_configs')->whereNull('dms_login_path')->update(['dms_login_path' => '/api/login']);
        DB::table('dms_sync_configs')->whereNull('dms_fetch_path')->update(['dms_fetch_path' => '/api/transactions']);

        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('dms_login_path')->nullable(false)->default('/api/login')->change();
            $table->string('dms_fetch_path')->nullable(false)->default('/api/transactions')->change();
        });
    }
};
