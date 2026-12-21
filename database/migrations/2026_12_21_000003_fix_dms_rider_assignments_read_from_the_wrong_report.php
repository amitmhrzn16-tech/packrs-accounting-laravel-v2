<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two things, both about the rider sync.
 *
 * 1. Undo what it stored from the wrong report. The first rider fetch read the
 *    DMS Deliveries report, whose rows have no rider cell, so the status in its
 *    place ("Ready to Dispatch", "Ready to Deliver", "In Transit" and the like)
 *    was stored as a rider. Those rows, the settlements built from them, and
 *    the status words it wrote into dms_packages.rider_name are removed here.
 *    Only rows that name a panel status as their rider are touched, and only a
 *    settlement that has no journal entry; posting was off, so none has one.
 *
 * 2. Let a person ask for a day without holding a web request open. Reading
 *    every rider's parcels for a day takes the panel minutes, so "Fetch from
 *    DMS" now records the day here and the scheduler picks it up within a
 *    minute.
 */
return new class extends Migration
{
    private const STATUS_WORDS = [
        'ready to pick', 'pick up', 'picked', 'receive', 'warehouse', 'ready to dispatch',
        'ready to deliver', 'in transit', 'delivered', 'call not received', 'postponed',
        'cancelled', 'canceled', 'return', 'returned', 'delivery return receive',
        'return receive', 'verified', 'invoiced', 'hold', 'on hold',
    ];

    public function up(): void
    {
        $words = self::STATUS_WORDS;

        DB::table('dms_rider_settlements')
            ->whereIn('rider_key', $words)
            ->whereNull('journal_entry_id')
            ->delete();

        DB::table('dms_rider_assignments')->whereIn('rider_key', $words)->delete();

        foreach (array_chunk($words, 50) as $chunk) {
            DB::table('dms_packages')
                ->whereIn(DB::raw('LOWER(TRIM(rider_name))'), $chunk)
                ->update(['rider_name' => null]);
        }

        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->date('riders_requested_from')->nullable();
            $table->date('riders_requested_to')->nullable();
            $table->timestamp('riders_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn(['riders_requested_from', 'riders_requested_to', 'riders_requested_at']);
        });
    }
};
