<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DMS sync went from placeholder to a real HTTP client, which needs two things
 * the config table never had:
 *
 *  - the login and fetch paths, so a company can point the sync at its own DMS
 *    without a code change (there's no shared API contract between DMS
 *    installs, so hardcoding paths would only ever fit one of them);
 *  - a password that isn't sitting in the database in plain text.
 *
 * The password column is re-encrypted in place. Rows that already hold a
 * ciphertext (re-run, or a restored dump) are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('dms_login_path')->default('/api/login')->after('dms_base_url');
            $table->string('dms_fetch_path')->default('/api/deliveries')->after('dms_login_path');
        });

        foreach (DB::table('dms_sync_configs')->get(['id', 'dms_password']) as $row) {
            if ($row->dms_password === null || $row->dms_password === '') {
                continue;
            }
            if (self::alreadyEncrypted($row->dms_password)) {
                continue;
            }
            DB::table('dms_sync_configs')
                ->where('id', $row->id)
                ->update(['dms_password' => Crypt::encryptString($row->dms_password)]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('dms_sync_configs')->get(['id', 'dms_password']) as $row) {
            if ($row->dms_password === null || $row->dms_password === '') {
                continue;
            }
            if (! self::alreadyEncrypted($row->dms_password)) {
                continue;
            }
            DB::table('dms_sync_configs')
                ->where('id', $row->id)
                ->update(['dms_password' => Crypt::decryptString($row->dms_password)]);
        }

        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn(['dms_login_path', 'dms_fetch_path']);
        });
    }

    private static function alreadyEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
};
