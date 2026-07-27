<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The DMS turned out to have no JSON API — it's a CodeIgniter admin panel — so
 * the sync now drives its login form and reads the Deliveries table.
 *
 * The path columns were introduced defaulting to `/api/login` and
 * `/api/deliveries`, which were guesses at an API that doesn't exist. Repoint
 * both to the routes observed on the live panel, and move any row still holding
 * the old placeholders. A row someone has deliberately customised is left alone.
 */
return new class extends Migration
{
    private const OLD_LOGIN = ['/api/login', 'api/login'];
    private const OLD_FETCH = ['/api/deliveries', 'api/deliveries', '/api/transactions', 'api/transactions'];

    private const NEW_LOGIN = '/dmsadmin/login';
    private const NEW_FETCH = '/dmsadmin/package/deliveries';

    public function up(): void
    {
        DB::table('dms_sync_configs')
            ->where(fn ($q) => $q->whereIn('dms_login_path', self::OLD_LOGIN)->orWhereNull('dms_login_path'))
            ->update(['dms_login_path' => self::NEW_LOGIN]);

        DB::table('dms_sync_configs')
            ->where(fn ($q) => $q->whereIn('dms_fetch_path', self::OLD_FETCH)->orWhereNull('dms_fetch_path'))
            ->update(['dms_fetch_path' => self::NEW_FETCH]);
    }

    public function down(): void
    {
        DB::table('dms_sync_configs')
            ->where('dms_login_path', self::NEW_LOGIN)
            ->update(['dms_login_path' => '/api/login']);

        DB::table('dms_sync_configs')
            ->where('dms_fetch_path', self::NEW_FETCH)
            ->update(['dms_fetch_path' => '/api/deliveries']);
    }
};
