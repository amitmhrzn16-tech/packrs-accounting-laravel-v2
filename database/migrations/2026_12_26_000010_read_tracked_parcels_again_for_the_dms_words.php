<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The website now shows each status in the DMS's own words. The steps kept so
 * far have only ours, so the parcels' own pages are read once more, open
 * parcels first, starting with the next minute's reading.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tracked_parcels')->whereNotNull('dms_id')->whereNotNull('log_read_on')->update(['log_due' => true]);
        DB::table('parcel_tracking_links')->whereNotNull('read_at')
            ->update(['read_at' => null, 'read_back_to' => null, 'problem' => null]);
    }

    public function down(): void {}
};
